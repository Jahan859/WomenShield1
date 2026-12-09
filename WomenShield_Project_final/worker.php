<?php
// Run by Windows Task Scheduler (optional). Missed check-ins are also checked on every page load.
if (PHP_SAPI !== 'cli') exit;
require 'common.php';

process_overdue();

// Delete old data after the retention period
$days = (int)q('SELECT value FROM settings WHERE name="retention_days"')->fetchColumn();
$cut = date('Y-m-d H:i:s', time() - max(30, $days) * 86400);
q('DELETE FROM incidents WHERE occurred<?', [$cut]);
q('DELETE FROM logs WHERE created<?', [$cut]);
q('DELETE FROM journeys WHERE deadline<?', [$cut]);
