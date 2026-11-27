<?php
// Copy this file to config.php and adjust credentials.
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'digilib_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('APP_NAME', 'DIGILIB');
define('APP_URL', getenv('APP_URL') ?: 'http://localhost/digilib');
define('STORAGE_PATH', __DIR__ . '/storage/books');
define('UPLOAD_MAX_BYTES', 20 * 1024 * 1024);

// Email OTP. Configure SMTP before enabling real email delivery.
// Install PHPMailer with: composer require phpmailer/phpmailer
define('SMTP_HOST', getenv('SMTP_HOST') ?: '');
define('SMTP_PORT', (int)(getenv('SMTP_PORT') ?: 587));
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
define('SMTP_FROM', getenv('SMTP_FROM') ?: '');
define('SMTP_FROM_NAME', 'DIGILIB');

date_default_timezone_set('Asia/Jakarta');
