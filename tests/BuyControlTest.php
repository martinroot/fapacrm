<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/BuyControl.php';
function t(bool $ok, string $m): void { if (!$ok) { fwrite(STDERR, "FAIL $m\n"); exit(1); } }
t(BuyControl::statusLabel(0) === 'Пауза', 'status 0');
t(BuyControl::statusLabel(10) === 'Активна', 'status 10');
t(BuyControl::statusLabel(200) === 'Модерация', 'status 200');
t(str_contains(BuyControl::statusLabel(140), 'модераци'), 'status 140');
t(str_contains(BuyControl::statusLabel(777), '777'), 'unknown keeps code');
t(BuyControl::stateStatus(['id' => 'active']) === 10, 'list state active');
t(BuyControl::stateStatus(['id' => 'paused']) === 0, 'list state paused');
t(BuyControl::stateStatus([]) === -1, 'list state unknown');
t(BuyControl::testModeActive(null) === false, 'no test row');
t(BuyControl::testModeActive(['expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)]) === true, 'future expiry');
t(BuyControl::testModeActive(['expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)]) === false, 'expired');
echo "PASS BuyControl\n";
