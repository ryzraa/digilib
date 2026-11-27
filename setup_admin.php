<?php
require_once __DIR__.'/includes/bootstrap.php';
// Run once from CLI: php setup_admin.php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$email=$argv[1]??'admin@digilib.local';$password=$argv[2]??'admin123!';
$name=$argv[3]??'Administrator';
$q=db()->prepare("INSERT INTO users(name,email,password_hash,role,is_verified) VALUES(?,?,?,'admin',1) ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash),role='admin',is_verified=1");
$q->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
echo "Admin ready: {$email}\nChange the password after first login.\n";
