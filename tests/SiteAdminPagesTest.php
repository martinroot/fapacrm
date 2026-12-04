<?php
declare(strict_types=1);
function st_assert(bool $ok, string $msg): void { if (!$ok) { echo "FAIL {$msg}\n"; exit(1); } }

$clear = file_get_contents(__DIR__ . '/../site-tools/admin-clicks-clear.php');
st_assert(is_string($clear), 'clicks clear page exists');
st_assert(str_contains($clear, 'TRUNCATE TABLE clicks'), 'clicks clear truncates clicks');
st_assert(!str_contains($clear, 'clicks_clear_backup_'), 'clicks clear creates no backups');
st_assert(str_contains($clear, 'CLEAR'), 'clicks clear requires typed confirmation');

$kadam = file_get_contents(__DIR__ . '/../site-tools/admin-kadam-campaigns.php');
st_assert(is_string($kadam), 'kadam campaigns page exists');
st_assert(str_contains($kadam, '/campaigns/pause'), 'kadam page supports stop');
st_assert(str_contains($kadam, '/campaigns/activate'), 'kadam page supports start');
st_assert(str_contains($kadam, 'state'), 'kadam page reads campaign state');
st_assert(str_contains($kadam, 'v_babe_kadam_bearer'), 'kadam page uses the protected bearer view');
st_assert(str_contains($kadam, "const KC_DOMAIN = 'babeporntube.ru'"), 'kadam page targets only the site domain');
st_assert(str_contains($kadam, 'kc_is_own_domain'), 'kadam page filters campaigns by domain');

echo "PASS SiteAdminPages\n";
