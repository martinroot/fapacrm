<?php
declare(strict_types=1);

/** BuyControl — единая точка работы с Kadam v1 и аудитом закупа. Секреты не хранятся. */
final class BuyControl
{
  private int $apiCalls = 0;

  public function __construct(private mysqli $db, private string $token) {}

  public function apiCalls(): int { return $this->apiCalls; }

  public static function statusLabel(int $s): string
  {
    return match ($s) {
      0   => 'Пауза',
      1   => 'Активна',
      10  => 'Активна',
      20  => 'Ожидает оплаты',
      120 => 'Нет средств',
      140 => 'Проблема модерации',
      200 => 'Модерация',
      default => 'Неизвестно(' . $s . ')',
    };
  }

  /** POST /campaigns отдаёт state.id строкой ('active', 'paused', ...). */
  public static function stateStatus($state): int
  {
    $id = strtolower((string)(is_array($state) ? ($state['id'] ?? '') : ''));
    return match ($id) {
      'active' => 10,
      'paused' => 0,
      'moderation' => 200,
      'blocked' => 140,
      'pending' => 20,
      'no_money' => 120,
      default => -1,
    };
  }

  public static function testModeActive(?array $row): bool
  {
    if (!is_array($row) || empty($row['expires_at'])) return false;
    $ts = strtotime((string)$row['expires_at']);
    return $ts !== false && $ts > time();
  }

  public function api(string $method, string $path, ?array $body = null): array
  {
    $this->apiCalls++;
    $ch = curl_init('https://partners.kadam.net/api/v1' . $path);
    $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json', 'User-Agent: curl/8.5.0'];
    $opt = [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 60,
      CURLOPT_CONNECTTIMEOUT => 15,
      CURLOPT_ENCODING => '',
      CURLOPT_CUSTOMREQUEST => $method,
      CURLOPT_HTTPHEADER => $headers,
    ];
    if ($body !== null) {
      $headers[] = 'Content-Type: application/json';
      $opt[CURLOPT_HTTPHEADER] = $headers;
      $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $json = json_decode((string)$raw, true);
    return [
      'http' => $http,
      'ok' => $http >= 200 && $http < 300 && !empty($json['success']),
      'json' => is_array($json) ? $json : [],
      'raw' => (string)$raw,
      'error' => $err,
    ];
  }

  /** POST /campaigns: data.rows[], внутри row.campaign.id. Один запрос на все кампании. */
  public function campaigns(int $perPage = 500): array
  {
    $out = [];
    $page = 1;
    do {
      $r = $this->api('POST', '/campaigns', ['page' => $page, 'perPage' => $perPage, 'filters' => ['archive' => 0]]);
      if (!$r['ok']) break;
      $rows = $r['json']['data']['rows'] ?? [];
      if (!is_array($rows) || !$rows) break;
      foreach ($rows as $row) {
        $c = $row['campaign'] ?? [];
        if (!is_array($c) || empty($c['id'])) continue;
        $out[(int)$c['id']] = [
          'id' => (int)$c['id'],
          'name' => (string)($c['name'] ?? ''),
          'status' => self::stateStatus($c['state'] ?? ($row['state'] ?? [])),
          'status_label' => (string)(($c['state']['label'] ?? ($row['state']['label'] ?? ''))),
          'dayMoneyLimit' => $row['dayMoneyLimit'] ?? null,
          'clicks' => $row['clicks'] ?? null,
          'spend' => $row['moneyOut'] ?? null,
        ];
      }
      $total = (int)($r['json']['data']['totalRows'] ?? count($rows));
      $page++;
    } while (count($out) < $total && $page <= 10);
    return $out;
  }

  public function campaign(int $cid): array
  {
    $r = $this->api('GET', '/campaigns/' . $cid);
    return $r['ok'] ? ($r['json']['data'] ?? []) : [];
  }

  public function setStatus(int $cid, int $toStatus): array
  {
    $path = $toStatus === 0 ? '/campaigns/pause' : '/campaigns/activate';
    $r = $this->api('POST', $path, ['campaignIds' => [$cid]]);
    $rb = $this->campaign($cid);
    $status = (int)($rb['status'] ?? -1);
    $want = $toStatus === 0 ? [0] : [1, 10, 200];
    return [
      'ok' => $r['ok'] && in_array($status, $want, true),
      'status' => $status,
      'error' => $r['ok'] ? null : mb_substr($r['raw'], 0, 220),
    ];
  }

  public function testRow(int $cid): ?array
  {
    $st = $this->db->prepare('SELECT * FROM crm_buy_test_mode WHERE campaign_id=? LIMIT 1');
    if (!$st) return null;
    $st->bind_param('i', $cid);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    return is_array($row) ? $row : null;
  }

  /** Предпросмотр auction forecast; без неподтверждённого поля bid. */
  public function forecast(int $cid, array $regions): array
  {
    return $this->api('POST', '/campaigns/forecast', [
      'cpType' => 0,
      'campaignId' => $cid,
      'regions' => array_values(array_map('intval', $regions)),
    ]);
  }

  public function log(string $action, int $domainId, int $cid, string $target, array $before, array $after, bool $ok, ?string $error = null): void
  {
    $st = $this->db->prepare(
      'INSERT INTO crm_buy_actions (actor,domain_id,campaign_id,action,target,before_json,after_json,result,error)
       VALUES (?,?,?,?,?,?,?,?,?)'
    );
    if (!$st) return;
    $actor = 'crm:' . (string)($_SERVER['REMOTE_USER'] ?? 'basic-auth');
    $result = $ok ? 'ok' : 'fail';
    $b = json_encode($before, JSON_UNESCAPED_UNICODE);
    $a = json_encode($after, JSON_UNESCAPED_UNICODE);
    $st->bind_param('siissssss', $actor, $domainId, $cid, $action, $target, $b, $a, $result, $error);
    $st->execute();
  }

  public function statusCache(int $cid, int $domainId, int $status, ?float $limit, ?string $error): void
  {
    $st = $this->db->prepare(
      'INSERT INTO crm_buy_status_cache (campaign_id,domain_id,status,status_label,day_money_limit,fetched_at,error)
       VALUES (?,?,?,?,?,NOW(),?)
       ON DUPLICATE KEY UPDATE domain_id=VALUES(domain_id),status=VALUES(status),status_label=VALUES(status_label),
         day_money_limit=VALUES(day_money_limit),fetched_at=NOW(),error=VALUES(error)'
    );
    if (!$st) return;
    $label = self::statusLabel($status);
    $st->bind_param('iiisds', $cid, $domainId, $status, $label, $limit, $error);
    $st->execute();
  }
}
