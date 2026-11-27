<?php
define('NO_SESSION', true);
require_once __DIR__.'/includes/bootstrap.php';
header('Content-Type: application/json');

$checks = [];
try { db()->query('SELECT 1'); $checks['database'] = 'connected'; }
catch (Throwable $e) { $checks['database'] = 'disconnected'; }

$checks['book_storage'] = (is_dir(STORAGE_PATH) && is_writable(STORAGE_PATH)) ? 'writable' : 'unavailable';
$checks['cover_storage'] = is_writable(__DIR__.'/assets/uploads/covers') ? 'writable' : 'unavailable';

if (getenv('REDIS_HOST')) {
    try {
        $r = new Redis();
        $r->connect(getenv('REDIS_HOST'), 6379, 2);
        $checks['session_store'] = $r->ping() ? 'connected' : 'disconnected';
    } catch (Throwable $e) { $checks['session_store'] = 'disconnected'; }
}

$bad = array_filter($checks, fn($v) => in_array($v, ['disconnected', 'unavailable'], true));
if ($bad) http_response_code(503);

echo json_encode([
    'status' => $bad ? 'degraded' : 'healthy',
    'node'   => getenv('NODE_ID') ?: 'xampp-local',
    'checks' => $checks,
    'time'   => date(DATE_ATOM),
]);