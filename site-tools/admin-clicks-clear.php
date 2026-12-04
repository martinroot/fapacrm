<?php
declare(strict_types=1);
/** Full click cleanup for the current site DB, with an in-DB rollback copy. */
require_once __DIR__ . '/../config.php';

$msg = '';
$err = '';
$deleted = 0;
$backupTable = '';

try {
  $db = db_connect();

  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (($_POST['confirm'] ?? '') !== 'CLEAR') {
      throw new RuntimeException('Подтверждение не совпало: введите CLEAR');
    }
    $res = $db->query('SELECT COUNT(*) AS n FROM clicks');
    $before = $res ? (int)($res->fetch_assoc()['n'] ?? 0) : 0;
    $backupTable = 'clicks_clear_backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    if (!$db->query('CREATE TABLE `' . $backupTable . '` AS SELECT * FROM clicks')) {
      throw new RuntimeException('Не удалось создать таблицу отката: ' . $db->error);
    }
    if (!$db->query('DELETE FROM clicks')) {
      throw new RuntimeException('Не удалось очистить clicks: ' . $db->error);
    }
    $deleted = $before;
    $msg = 'Удалено строк: ' . $deleted . '. Откат: RENAME TABLE clicks TO clicks_cleared_' . date('Ymd_His')
      . ', `' . $backupTable . '` TO clicks;';
  }

  $res = $db->query('SELECT COUNT(*) AS n FROM clicks');
  $now = $res ? (int)($res->fetch_assoc()['n'] ?? 0) : 0;
  $range = $db->query('SELECT MIN(ts) AS min_ts, MAX(ts) AS max_ts FROM clicks');
  $rr = $range ? $range->fetch_assoc() : [];
  $backups = [];
  $br = $db->query("SHOW TABLES LIKE 'clicks_clear_backup_%'");
  if ($br) while ($b = $br->fetch_row()) $backups[] = $b[0];
} catch (Throwable $e) {
  $err = $e->getMessage();
}
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h3 class="mb-0">🧹 Полная очистка кликов</h3>
  <a class="btn btn-sm btn-outline-secondary" href="menu.php?page=dashboard">← Назад</a>
</div>

<?php if ($msg !== ''): ?>
  <div class="alert alert-success"><?=h($msg)?></div>
<?php endif; ?>
<?php if ($err !== ''): ?>
  <div class="alert alert-danger"><?=h($err)?></div>
<?php endif; ?>

<div class="card mb-3">
  <div class="card-body">
    <div>Строк в <code>clicks</code> сейчас: <b><?=number_format($now ?? 0)?></b></div>
    <div class="small text-muted">Диапазон: <?=h((string)($rr['min_ts'] ?? '—'))?> … <?=h((string)($rr['max_ts'] ?? '—'))?></div>
  </div>
</div>

<div class="card border-danger">
  <div class="card-header text-danger fw-bold">Опасная зона</div>
  <div class="card-body">
    <p class="mb-2">Перед удалением создаётся таблица-копия <code>clicks_clear_backup_…</code> в той же БД.</p>
    <form method="post" onsubmit="return confirm('Удалить ВСЕ клики текущего домена?');">
      <div class="input-group" style="max-width:520px">
        <input class="form-control" name="confirm" placeholder="Введите CLEAR" autocomplete="off" required>
        <button class="btn btn-danger" type="submit">Полная очистка</button>
      </div>
    </form>
  </div>
</div>

<?php if (!empty($backups)): ?>
  <div class="card mt-3">
    <div class="card-header">Копии перед очисткой</div>
    <div class="card-body">
      <?php foreach (array_reverse($backups) as $t): ?>
        <div><code><?=h($t)?></code></div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>
