<?php
declare(strict_types=1);
/** Kadam API writes are allowed only on kadam_api_debug. All other pages are read-only. */
function kadam_api_write_locked(): bool { return true; }
