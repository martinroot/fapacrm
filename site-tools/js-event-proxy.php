<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  echo '{"ok":false,"error":"POST required"}';
  exit;
}
$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) {
  echo '{"ok":false,"error":"bad json"}';
  exit;
}
$payload['domain_id'] = 58;
$out = false; $code = 0; $err = '';
for ($attempt = 0; $attempt < 3; $attempt++) {
  $ch = curl_init('https://pornfluxx.ru/js-event.php');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
    CURLOPT_TIMEOUT => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
  ]);
  $out = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($err === '' && $code < 500) break;
  usleep(200000);
}
if ($err !== '') {
  http_response_code(502);
  echo '{"ok":false,"error":"upstream"}';
  exit;
}
http_response_code($code);
echo $out === false ? '{"ok":false,"error":"upstream"}' : $out;
