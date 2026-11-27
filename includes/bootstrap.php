<?php
require_once __DIR__ . '/../config.php';
if (getenv('REDIS_HOST')) {
    ini_set('session.save_handler', 'redis');
    ini_set('session.save_path', 'tcp://' . getenv('REDIS_HOST') . ':6379');
}
if (!defined('NO_SESSION') && session_status() !== PHP_SESSION_ACTIVE) session_start();

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]);
    }
    return $pdo;
}
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function redirect(string $url): never { header('Location: ' . $url); exit; }
function flash(string $type, string $message): void { $_SESSION['flash'] = [$type, $message]; }
function get_flash(): ?array { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_check(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sent = $_POST['csrf'] ?? '';
        if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
            http_response_code(419); exit('Sesi formulir tidak valid. Muat ulang halaman.');
        }
    }
}
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function require_login(): void { if (!current_user()) { flash('error','Silakan login terlebih dahulu.'); redirect('index.php?page=login'); } }
function require_admin(): void { require_login(); if (current_user()['role'] !== 'admin') { http_response_code(403); exit('Akses ditolak.'); } }
function log_action(?int $uid, string $action, string $description=''): void {
    $s = db()->prepare('INSERT INTO system_logs(user_id,action,description) VALUES(?,?,?)');
    $s->execute([$uid,$action,$description]);
}
function expire_loans(): int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->query("SELECT id,book_id FROM loans WHERE status='ACTIVE' AND expires_at <= NOW() FOR UPDATE");
        $rows = $q->fetchAll();
        foreach ($rows as $row) {
            $pdo->prepare("UPDATE loans SET status='EXPIRED', returned_at=NOW() WHERE id=? AND status='ACTIVE'")->execute([$row['id']]);
            $pdo->prepare("UPDATE books SET borrowed_license=GREATEST(borrowed_license-1,0) WHERE id=?")->execute([$row['book_id']]);
        }
        $pdo->commit();
        return count($rows);
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}
function send_otp_email(string $email, string $otp): bool {
    $subject = 'Kode verifikasi DIGILIB';
    $body = "Kode OTP DIGILIB kamu adalah: {$otp}\nKode berlaku selama 5 menit. Jangan bagikan kode ini kepada siapa pun.";
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (file_exists($autoload) && SMTP_HOST && SMTP_USER && SMTP_PASS) {
        require_once $autoload;
        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP(); $mail->Host=SMTP_HOST; $mail->SMTPAuth=true;
            $mail->Username=SMTP_USER; $mail->Password=SMTP_PASS;
            $mail->SMTPSecure=PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port=SMTP_PORT; $mail->setFrom(SMTP_FROM ?: SMTP_USER, SMTP_FROM_NAME);
            $mail->addAddress($email); $mail->Subject=$subject; $mail->Body=$body;
            return $mail->send();
        } catch (Throwable $e) { error_log('OTP mail error: '.$e->getMessage()); return false; }
    }
    return mail($email, $subject, $body, "From: " . (SMTP_FROM ?: 'noreply@digilib.local'));
}
function page_header(string $title): void {
    $u=current_user(); $flash=get_flash();
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.e($title).' · DIGILIB</title><link rel="stylesheet" href="assets/style.css"><script src="https://unpkg.com/lucide@latest"></script></head><body>';
    echo '<header class="topbar"><a class="brand" href="index.php"><span class="brand-mark">D</span><span>DIGI<span class="brand-light">LIB</span><small>Digital Library</small></span></a><nav>';
    if ($u) {
        if ($u['role']==='admin') echo '<a href="index.php?page=admin">Dashboard</a><a href="index.php?page=books">Katalog</a><a href="index.php?page=manage-books">Kelola Buku</a>';
        else echo '<a href="index.php?page=home">Beranda</a><a href="index.php?page=books">Katalog</a><a href="index.php?page=shelf">Rak Buku</a><a href="index.php?page=history">Riwayat</a>';
        echo '<span class="nav-user">'.e($u['name']).'</span><a class="btn btn-outline btn-sm" href="index.php?action=logout">Keluar</a>';
    } else echo '<a href="index.php?page=books">Katalog</a><a href="index.php?page=login">Masuk</a><a class="btn btn-primary btn-sm" href="index.php?page=register">Daftar</a>';
    echo '</nav></header><main class="container">';
    if ($flash) echo '<div class="alert alert-'.e($flash[0]).'">'.e($flash[1]).'</div>';
}
function page_footer(): void { echo '</main><footer class="footer">© '.date('Y').' DIGILIB · Your Digital Library, Anytime, Anywhere. · Dilayani oleh <strong>'.e(getenv('NODE_ID') ?: 'xampp-local').'</strong></footer><script>if(window.lucide)lucide.createIcons();</script></body></html>'; }
