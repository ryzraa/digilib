<?php
require_once __DIR__.'/includes/bootstrap.php';
require_login();
$loanId=(int)($_GET['loan_id']??0);
$q=db()->prepare("SELECT l.status,l.expires_at,bf.storage_name FROM loans l JOIN books b ON b.id=l.book_id JOIN book_files bf ON bf.book_id=b.id WHERE l.id=? AND l.user_id=?");
$q->execute([$loanId,current_user()['id']]);$r=$q->fetch();
if(!$r || $r['status']!=='ACTIVE' || strtotime($r['expires_at'])<=time()){http_response_code(403);exit('Akses buku tidak berlaku.');}
$path=STORAGE_PATH.'/'.$r['storage_name'];if(!is_file($path)){http_response_code(404);exit('File tidak ditemukan.');}
header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="digilib-reader.pdf"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store, no-cache, must-revalidate');header('Accept-Ranges: none');readfile($path);
