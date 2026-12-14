<?php
// Live health of every website in projects, as JSON, for the status board.
// The checks themselves run at most once a minute (see includes/status.php).

require_once __DIR__ . '/includes/status.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$status = status_current();
$status['now'] = time();
echo json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
