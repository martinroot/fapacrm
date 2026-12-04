<?php
declare(strict_types=1);
/** Kadam API writes: debug console and the single publishers WL button only. */
function kadam_api_write_locked(): bool
{
  $page = (string)($_REQUEST['page'] ?? '');
  $action = (string)($_POST['action'] ?? $_REQUEST['action'] ?? '');
  return !($page === 'publishers' && $action === 'publisher_wl_apply');
}
