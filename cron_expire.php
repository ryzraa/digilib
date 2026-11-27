<?php
// Run from CLI or scheduler: php cron_expire.php
require_once __DIR__.'/includes/bootstrap.php';
if (PHP_SAPI !== 'cli' && php_sapi_name() !== 'cli') { http_response_code(403); exit('CLI only'); }
$count=expire_loans();
echo "Expired loans processed: {$count}\n";
