<?php
require_once __DIR__.'/includes/bootstrap.php';
$page = $_GET['page'] ?? (current_user() ? (current_user()['role']==='admin'?'admin':'home') : 'landing');
$pdo = db();

if (isset($_GET['action']) && $_GET['action']==='logout') { session_destroy(); session_start(); flash('success','Kamu berhasil keluar.'); redirect('index.php'); }

// ====================== AKSI FORM (POST) ======================
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    $action=$_POST['action'] ?? '';
    try {
        if ($action==='register') {
            $name=trim($_POST['name']??''); $email=strtolower(trim($_POST['email']??''));
            $password=$_POST['password']??''; $confirm=$_POST['confirm_password']??'';
            $address=trim($_POST['address']??''); $phone=trim($_POST['phone']??'');
            $gender=$_POST['gender']??'Tidak ingin menyebutkan';
            if (!$name || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<8 || $password!==$confirm) throw new Exception('Periksa kembali data. Password minimal 8 karakter dan harus sama.');
            $q=$pdo->prepare('SELECT id FROM users WHERE email=?'); $q->execute([$email]);
            if ($q->fetch()) throw new Exception('Email sudah terdaftar.');
            $_SESSION['pending_registration']=['name'=>$name,'email'=>$email,'password_hash'=>password_hash($password,PASSWORD_DEFAULT),'address'=>$address,'phone'=>$phone,'gender'=>$gender];
            $otp=(string)random_int(100000,999999);
            $pdo->prepare('DELETE FROM otp_verifications WHERE email=?')->execute([$email]);
            $pdo->prepare('INSERT INTO otp_verifications(email,otp_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 5 MINUTE))')->execute([$email,password_hash($otp,PASSWORD_DEFAULT)]);
            // OTP_MODE=screen (default, demo lokal): OTP tampil di halaman verifikasi.
            // OTP_MODE=email: OTP dikirim lewat SMTP.
            if (getenv('OTP_MODE')==='email') {
                if (!send_otp_email($email,$otp)) throw new Exception('OTP gagal dikirim ke email. Coba lagi nanti.');
                flash('success','Kode OTP telah dikirim ke email kamu.');
            } else {
                $_SESSION['dev_otp']=$otp;
                flash('success','Mode demo: kode OTP ditampilkan di halaman verifikasi.');
            }
            redirect('index.php?page=verify');
        }
        if ($action==='verify') {
            $pending=$_SESSION['pending_registration']??null; if (!$pending) throw new Exception('Sesi registrasi tidak ditemukan.');
            $otp=trim($_POST['otp']??'');
            $q=$pdo->prepare('SELECT * FROM otp_verifications WHERE email=? AND verified_at IS NULL ORDER BY id DESC LIMIT 1');
            $q->execute([$pending['email']]); $row=$q->fetch();
            if (!$row || strtotime($row['expires_at'])<time() || (int)$row['attempts']>=5 || !password_verify($otp,$row['otp_hash'])) {
                if ($row) $pdo->prepare('UPDATE otp_verifications SET attempts=attempts+1 WHERE id=?')->execute([$row['id']]);
                throw new Exception('OTP salah, kedaluwarsa, atau batas percobaan tercapai.');
            }
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO users(name,email,password_hash,address,phone,gender,role,is_verified) VALUES(?,?,?,?,?,?,'member',1)")
                ->execute([$pending['name'],$pending['email'],$pending['password_hash'],$pending['address'],$pending['phone'],$pending['gender']]);
            $pdo->prepare('UPDATE otp_verifications SET verified_at=NOW() WHERE id=?')->execute([$row['id']]);
            $pdo->commit(); unset($_SESSION['pending_registration'],$_SESSION['dev_otp']);
            flash('success','Email berhasil diverifikasi. Silakan login.'); redirect('index.php?page=login');
        }
        if ($action==='login') {
            $email=strtolower(trim($_POST['email']??'')); $password=$_POST['password']??'';
            $q=$pdo->prepare('SELECT * FROM users WHERE email=? LIMIT 1'); $q->execute([$email]); $u=$q->fetch();
            if (!$u || !password_verify($password,$u['password_hash']) || !$u['is_verified']) throw new Exception('Email/password salah atau akun belum diverifikasi.');
            session_regenerate_id(true); $_SESSION['user']=['id'=>$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role']];
            log_action((int)$u['id'],'LOGIN','Login berhasil'); redirect('index.php');
        }
        if ($action==='save_book') {
            require_admin();
            $id=(int)($_POST['id']??0); $title=trim($_POST['title']??''); $author=trim($_POST['author']??'');
            if (!$title || !$author) throw new Exception('Judul dan penulis wajib diisi.');
            $category=(int)($_POST['category_id']??0) ?: null;
            $code=trim($_POST['book_code']??'') ?: ('BK'.date('ymd').random_int(100,999));
            $total=max(1,(int)($_POST['total_license']??1));
            $data=[$code,$title,trim($_POST['isbn']??''),$author,trim($_POST['publisher']??''),(int)($_POST['publication_year']??0) ?: null,$category,trim($_POST['description']??''),$total];
            if ($id) {
                $s=$pdo->prepare('UPDATE books SET book_code=?,title=?,isbn=?,author=?,publisher=?,publication_year=?,category_id=?,description=?,total_license=GREATEST(?,borrowed_license),updated_at=NOW() WHERE id=?');
                $s->execute([...$data,$id]);
            } else {
                $s=$pdo->prepare('INSERT INTO books(book_code,title,isbn,author,publisher,publication_year,category_id,description,total_license) VALUES(?,?,?,?,?,?,?,?,?)'); $s->execute($data); $id=(int)$pdo->lastInsertId();
            }
            if (!empty($_FILES['pdf']['name'])) {
                if ($_FILES['pdf']['error']!==UPLOAD_ERR_OK || $_FILES['pdf']['size']>UPLOAD_MAX_BYTES) throw new Exception('Upload gagal atau ukuran PDF melebihi batas 20 MB.');
                $tmp=$_FILES['pdf']['tmp_name']; $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                $head=file_get_contents($tmp,false,null,0,5);
                if ($mime!=='application/pdf' || $head!=='%PDF-') throw new Exception('File harus berupa PDF valid.');
                if (!is_dir(STORAGE_PATH)) mkdir(STORAGE_PATH,0750,true);
                $stored=bin2hex(random_bytes(16)).'.pdf';
                if (!move_uploaded_file($tmp,STORAGE_PATH.'/'.$stored)) throw new Exception('Gagal menyimpan PDF.');
                $pdo->prepare('INSERT INTO book_files(book_id,storage_name,original_filename,file_size) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE storage_name=VALUES(storage_name),original_filename=VALUES(original_filename),file_size=VALUES(file_size)')
                    ->execute([$id,$stored,basename($_FILES['pdf']['name']),$_FILES['pdf']['size']]);
            }
            // Upload cover buku (JPG, PNG, WEBP; maksimal 3 MB).
            if (!empty($_FILES['cover']['name'])) {
                if ($_FILES['cover']['error'] !== UPLOAD_ERR_OK || $_FILES['cover']['size'] > 3 * 1024 * 1024) {
                    throw new Exception('Upload cover gagal atau ukuran file melebihi 3 MB.');
                }
                $coverTmp = $_FILES['cover']['tmp_name'];
                $coverMime = (new finfo(FILEINFO_MIME_TYPE))->file($coverTmp);
                $coverTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                if (!isset($coverTypes[$coverMime]) || getimagesize($coverTmp) === false) {
                    throw new Exception('Cover harus berupa gambar JPG, PNG, atau WEBP yang valid.');
                }
                $coverDir = __DIR__ . '/assets/uploads/covers';
                if (!is_dir($coverDir) && !mkdir($coverDir, 0755, true) && !is_dir($coverDir)) {
                    throw new Exception('Folder penyimpanan cover tidak dapat dibuat.');
                }
                $coverFilename = bin2hex(random_bytes(16)) . '.' . $coverTypes[$coverMime];
                if (!move_uploaded_file($coverTmp, $coverDir . '/' . $coverFilename)) {
                    throw new Exception('Gagal menyimpan file cover.');
                }
                $coverPath = 'assets/uploads/covers/' . $coverFilename;
                $pdo->prepare('UPDATE books SET cover_image=? WHERE id=?')->execute([$coverPath, $id]);
            }
            log_action((int)current_user()['id'],'SAVE_BOOK','Menyimpan buku '.$title);
            flash('success','Data buku berhasil disimpan.'); redirect('index.php?page=manage-books');
        }
        if ($action==='delete_book') {
            require_admin(); $id=(int)$_POST['id'];
            $q=$pdo->prepare("SELECT COUNT(*) FROM loans WHERE book_id=? AND status='ACTIVE'"); $q->execute([$id]);
            if ((int)$q->fetchColumn()>0) throw new Exception('Buku masih memiliki peminjaman aktif.');
            $pdo->prepare('DELETE FROM books WHERE id=?')->execute([$id]); flash('success','Buku dihapus.'); redirect('index.php?page=manage-books');
        }
        if ($action==='save_category') {
            require_admin();
            $name=trim($_POST['category_name']??'');
            $description=trim($_POST['description']??'');
            $categoryId=(int)($_POST['category_id']??0);
            if (!$name) throw new Exception('Nama kategori wajib diisi.');

            if ($categoryId>0) {
                $q=$pdo->prepare('UPDATE categories SET category_name=?,description=? WHERE id=?');
                $q->execute([$name,$description,$categoryId]);
                flash('success','Kategori berhasil diperbarui.');
            } else {
                $q=$pdo->prepare('INSERT INTO categories(category_name,description) VALUES(?,?)');
                $q->execute([$name,$description]);
                flash('success','Kategori berhasil ditambahkan.');
            }
            redirect('index.php?page=categories');
        }
        if ($action==='delete_category') {
            require_admin();
            $categoryId=(int)($_POST['category_id']??0);
            if ($categoryId<=0) throw new Exception('Kategori tidak valid.');

            $q=$pdo->prepare('SELECT COUNT(*) FROM books WHERE category_id=?');
            $q->execute([$categoryId]);
            if ((int)$q->fetchColumn()>0) {
                throw new Exception('Kategori masih digunakan oleh buku. Ubah kategori buku tersebut terlebih dahulu.');
            }

            $pdo->prepare('DELETE FROM categories WHERE id=?')->execute([$categoryId]);
            flash('success','Kategori berhasil dihapus.');
            redirect('index.php?page=categories');
        }
        if ($action==='borrow') {
            require_login(); if (current_user()['role']!=='member') throw new Exception('Hanya anggota yang dapat meminjam.');
            $bookId=(int)$_POST['book_id']; $uid=(int)current_user()['id'];
            $pdo->beginTransaction();
            $q=$pdo->prepare('SELECT * FROM books WHERE id=? FOR UPDATE'); $q->execute([$bookId]); $book=$q->fetch();
            if (!$book) throw new Exception('Buku tidak ditemukan.');
            $q=$pdo->prepare("SELECT id FROM loans WHERE user_id=? AND book_id=? AND status='ACTIVE'"); $q->execute([$uid,$bookId]);
            if ($q->fetch()) throw new Exception('Kamu masih meminjam buku ini.');
            if ((int)$book['total_license']-(int)$book['borrowed_license']<=0) throw new Exception('Kuota lisensi buku sedang penuh.');
            $pdo->prepare("INSERT INTO loans(user_id,book_id,borrowed_at,expires_at,status) VALUES(?,?,NOW(),DATE_ADD(NOW(),INTERVAL 7 DAY),'ACTIVE')")->execute([$uid,$bookId]);
            $pdo->prepare('UPDATE books SET borrowed_license=borrowed_license+1 WHERE id=?')->execute([$bookId]);
            $pdo->commit(); flash('success','Buku berhasil dipinjam selama 7 hari.'); redirect('index.php?page=shelf');
        }
        if ($action==='return') {
            require_login(); $loanId=(int)$_POST['loan_id']; $uid=(int)current_user()['id'];
            $pdo->beginTransaction();
            $q=$pdo->prepare("SELECT * FROM loans WHERE id=? AND user_id=? AND status='ACTIVE' FOR UPDATE"); $q->execute([$loanId,$uid]); $loan=$q->fetch();
            if (!$loan) throw new Exception('Peminjaman aktif tidak ditemukan.');
            $pdo->prepare("UPDATE loans SET status='RETURNED',returned_at=NOW() WHERE id=?")->execute([$loanId]);
            $pdo->prepare('UPDATE books SET borrowed_license=GREATEST(borrowed_license-1,0) WHERE id=?')->execute([$loan['book_id']]);
            $pdo->commit(); flash('success','Buku berhasil dikembalikan.'); redirect('index.php?page=shelf');
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error',$ex instanceof PDOException ? 'Terjadi kesalahan database. Periksa data yang dimasukkan.' : $ex->getMessage());
        redirect('index.php?page='.$page);
    }
}

// ====================== PROTEKSI HALAMAN ======================
// Enforce protected routes before any HTML is sent.
if (in_array($page, ['home','shelf','history'], true)) require_login();
if (in_array($page, ['admin','manage-books','book-form','categories','admin-loans','monitoring','members'], true)) require_admin();
if (in_array($page, ['shelf','history'], true)) expire_loans();

// ====================== TAMPILAN HALAMAN ======================
page_header('Perpustakaan Digital');
if ($page==='landing') {
    $books=$pdo->query('SELECT b.*,c.category_name FROM books b LEFT JOIN categories c ON c.id=b.category_id ORDER BY b.created_at DESC LIMIT 6')->fetchAll();
    echo '<section class="hero"><div><span class="eyebrow">YOUR DIGITAL LIBRARY</span><h1>Temukan buku.<br><em>Perluas wawasan.</em></h1><p>Jelajahi koleksi buku digital dan nikmati pengalaman membaca kapan saja, di mana saja.</p><a class="btn btn-primary" href="index.php?page=books">Jelajahi koleksi <span>→</span></a></div><div class="hero-art"><div class="book-stack"><div class="book book-one">IDE &<br>GAGASAN</div><div class="book book-two">DUNIA<br>SAINS</div><div class="book book-three">TEKNOLOGI<br>MASA DEPAN</div></div><div class="hero-note">Read · Learn · Grow</div></div></section>';
    echo '<div class="section-head"><div><span class="eyebrow">PILIHAN UNTUKMU</span><h2>Koleksi terbaru</h2></div><a class="text-link" href="index.php?page=books">Lihat semua →</a></div><div class="book-grid">';
    foreach($books as $b) render_book_card($b);
    echo '</div>';
} elseif ($page==='register') {
    echo '<section class="auth-wrap"><div class="auth-card"><span class="eyebrow">MULAI MEMBACA</span><h1>Buat akun DIGILIB</h1><p class="muted">Daftar dan verifikasi email untuk mulai menjelajahi koleksi.</p><form method="post"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="register"><label>Nama lengkap</label><input name="name" required maxlength="120"><label>Email</label><input type="email" name="email" required><label>Password (minimal 8 karakter)</label><input type="password" name="password" required minlength="8"><label>Konfirmasi password</label><input type="password" name="confirm_password" required><label>Alamat</label><textarea name="address" rows="2"></textarea><label>Nomor telepon</label><input name="phone"><label>Jenis kelamin</label><select name="gender"><option>Tidak ingin menyebutkan</option><option>Laki-laki</option><option>Perempuan</option></select><button class="btn btn-primary full">Daftar dan kirim OTP</button></form><p class="auth-bottom">Sudah punya akun? <a href="index.php?page=login">Masuk</a></p></div></section>';
} elseif ($page==='verify') {
    echo '<section class="auth-wrap"><div class="auth-card"><span class="eyebrow">EMAIL VERIFICATION</span><h1>Verifikasi email</h1><p class="muted">'.(!empty($_SESSION['dev_otp'])?'Masukkan kode 6 digit yang ditampilkan pada kotak di bawah.':'Masukkan kode 6 digit yang dikirim ke email kamu.').'</p><form method="post"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="verify"><label>Kode OTP</label><input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required placeholder="000000"><button class="btn btn-primary full">Verifikasi akun</button></form>';
    if (!empty($_SESSION['dev_otp'])) echo '<div class="dev-otp"><strong>Mode demo:</strong> kode OTP kamu adalah <b>'.e($_SESSION['dev_otp']).'</b>. Mode ini hanya untuk demo lokal, bukan untuk server publik.</div>';
    echo '</div></section>';
} elseif ($page==='login') {
    echo '<section class="auth-wrap"><div class="auth-card"><span class="eyebrow">WELCOME BACK</span><h1>Masuk ke DIGILIB</h1><p class="muted">Lanjutkan perjalanan membacamu.</p><form method="post"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="login"><label>Email</label><input type="email" name="email" required><label>Password</label><input type="password" name="password" required><button class="btn btn-primary full">Masuk</button></form><p class="auth-bottom">Belum punya akun? <a href="index.php?page=register">Daftar sekarang</a></p></div></section>';
} elseif ($page==='home') {
    require_login(); $uid=(int)current_user()['id'];
    $q=$pdo->prepare("SELECT COUNT(*) FROM loans WHERE user_id=? AND status='ACTIVE'"); $q->execute([$uid]); $active=$q->fetchColumn();
    echo '<div class="page-heading"><span class="eyebrow">DASHBOARD ANGGOTA</span><h1>Halo, '.e(current_user()['name']).' 👋</h1><p class="muted">Senang melihatmu kembali. Siap menemukan bacaan baru?</p></div><div class="stats-grid"><div class="stat-card"><span>Buku sedang dipinjam</span><strong>'.(int)$active.'</strong></div><div class="stat-card"><span>Waktu pinjam</span><strong>7 hari</strong></div><div class="stat-card"><span>Status akun</span><strong class="green">Terverifikasi</strong></div></div><div class="section-head"><h2>Jelajahi koleksi</h2><a class="text-link" href="index.php?page=books">Lihat katalog →</a></div>';
    $books=$pdo->query('SELECT b.*,c.category_name FROM books b LEFT JOIN categories c ON c.id=b.category_id ORDER BY b.created_at DESC LIMIT 8')->fetchAll(); echo '<div class="book-grid">'; foreach($books as $b) render_book_card($b); echo '</div>';
} elseif ($page==='books') {
    $search=trim($_GET['q']??''); $cat=(int)($_GET['category']??0);
    $sql='SELECT b.*,c.category_name FROM books b LEFT JOIN categories c ON c.id=b.category_id WHERE 1=1'; $args=[];
    if($search!==''){ $sql.=' AND (b.title LIKE ? OR b.author LIKE ?)'; $args[]="%$search%"; $args[]="%$search%"; }
    if($cat){$sql.=' AND b.category_id=?';$args[]=$cat;}
    $sql.=' ORDER BY b.created_at DESC'; $q=$pdo->prepare($sql);$q->execute($args);$books=$q->fetchAll();
    $cats=$pdo->query('SELECT * FROM categories ORDER BY category_name')->fetchAll();
    echo '<div class="page-heading"><span class="eyebrow">EXPLORE LIBRARY</span><h1>Katalog buku</h1><p class="muted">Temukan bacaan yang sesuai dengan minatmu.</p></div><form class="filter-bar" method="get"><input type="hidden" name="page" value="books"><input name="q" placeholder="Cari judul atau penulis..." value="'.e($search).'"><select name="category"><option value="0">Semua kategori</option>';
    foreach($cats as $c) echo '<option value="'.$c['id'].'" '.($cat===$c['id']?'selected':'').'>'.e($c['category_name']).'</option>';
    echo '</select><button class="btn btn-primary">Cari</button></form><div class="book-grid">';
    foreach($books as $b) render_book_card($b);
    if(!$books) echo '<div class="empty-state">Belum ada buku yang cocok dengan pencarianmu.</div>';
    echo '</div>';
} elseif ($page==='detail') {
    $id=(int)($_GET['id']??0);$q=$pdo->prepare('SELECT b.*,c.category_name FROM books b LEFT JOIN categories c ON c.id=b.category_id WHERE b.id=?');$q->execute([$id]);$b=$q->fetch();
    if(!$b) echo '<div class="empty-state">Buku tidak ditemukan.</div>';
    else {
        $available=(int)$b['total_license']-(int)$b['borrowed_license'];
        $detailCover=!empty($b['cover_image']) ? '<img class="detail-cover-img" src="'.e($b['cover_image']).'" alt="Cover '.e($b['title']).'">' : '<div class="cover-placeholder large">'.e(mb_substr($b['title'],0,1)).'</div>';
        echo '<div class="detail-layout"><div class="detail-cover">'.$detailCover.'</div><div><span class="eyebrow">'.e($b['category_name']??'KOLEKSI DIGILIB').'</span><h1>'.e($b['title']).'</h1><p class="muted">Oleh '.e($b['author']).'</p><p>'.nl2br(e($b['description'])).'</p><div class="detail-meta"><span>Penerbit: '.e($b['publisher']).'</span><span>Tahun: '.e($b['publication_year']).'</span><span>ISBN: '.e($b['isbn']).'</span></div><p><strong>Lisensi tersedia:</strong> '.$available.' / '.$b['total_license'].'</p>';
        if(current_user() && current_user()['role']==='member' && $available>0) echo '<form method="post"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="borrow"><input type="hidden" name="book_id" value="'.$b['id'].'"><button class="btn btn-primary">Pinjam & Baca</button></form>';
        elseif($available<=0) echo '<span class="badge badge-warn">Kuota penuh</span>';
        elseif(!current_user()) echo '<a class="btn btn-primary" href="index.php?page=login">Login untuk meminjam</a>';
        echo '</div></div>';
    }
} elseif ($page==='shelf' || $page==='history') {
    require_login();$uid=(int)current_user()['id'];$status=$page==='shelf'?"AND l.status='ACTIVE'":'';
    $q=$pdo->prepare("SELECT l.*,b.title,b.author,b.id AS bid FROM loans l JOIN books b ON b.id=l.book_id WHERE l.user_id=? $status ORDER BY l.created_at DESC");$q->execute([$uid]);$rows=$q->fetchAll();
    echo '<div class="page-heading"><span class="eyebrow">PERSONAL LIBRARY</span><h1>'.($page==='shelf'?'Rak buku saya':'Riwayat peminjaman').'</h1><p class="muted">Kelola buku digital yang kamu pinjam.</p></div><div class="table-wrap"><table><thead><tr><th>Buku</th><th>Tanggal pinjam</th><th>Batas akses</th><th>Status</th><th>Aksi</th></tr></thead><tbody>';
    foreach($rows as $r){$expired=strtotime($r['expires_at'])-time();echo '<tr><td><strong>'.e($r['title']).'</strong><small>'.e($r['author']).'</small></td><td>'.e($r['borrowed_at']).'</td><td>'.e($r['expires_at']).'</td><td><span class="badge">'.e($r['status']).'</span></td><td>';
        if($r['status']==='ACTIVE' && $expired>0) {
            echo '<div class="loan-actions">
                <a class="btn btn-read" href="reader.php?loan_id='.(int)$r['id'].'">📖 Baca Buku</a>
                <form class="inline" method="post" onsubmit="return confirm(\'Yakin ingin mengembalikan buku ini?\')">
                    <input type="hidden" name="csrf" value="'.csrf_token().'">
                    <input type="hidden" name="action" value="return">
                    <input type="hidden" name="loan_id" value="'.(int)$r['id'].'">
                    <button type="submit" class="btn btn-return">↩ Kembalikan</button>
                </form>
            </div>';
        } else {
            echo $r['status']==='EXPIRED' ? '<span class="badge badge-warn">Masa pinjam berakhir</span>' : '<span class="badge">Sudah dikembalikan</span>';
        }
        echo '</td></tr>';
    }
    if(!$rows) echo '<tr><td colspan="5" class="empty-state">Belum ada transaksi.</td></tr>';
    echo '</tbody></table></div>';
} elseif ($page==='admin') {
    require_admin(); expire_loans();
    $total=$pdo->query('SELECT COUNT(*) FROM books')->fetchColumn();$members=$pdo->query("SELECT COUNT(*) FROM users WHERE role='member' AND is_verified=1")->fetchColumn();$active=$pdo->query("SELECT COUNT(*) FROM loans WHERE status='ACTIVE'")->fetchColumn();$expired=$pdo->query("SELECT COUNT(*) FROM loans WHERE status='EXPIRED'")->fetchColumn();
    echo '<div class="page-heading"><span class="eyebrow">ADMINISTRATION</span><h1>Dashboard admin</h1><p class="muted">Ringkasan aktivitas perpustakaan digital.</p></div><div class="stats-grid"><div class="stat-card"><span>Total koleksi</span><strong>'.$total.'</strong></div><div class="stat-card"><span>Anggota terverifikasi</span><strong>'.$members.'</strong></div><div class="stat-card"><span>Peminjaman aktif</span><strong>'.$active.'</strong></div><div class="stat-card"><span>Sudah expired</span><strong>'.$expired.'</strong></div></div><div class="section-head"><h2>Akses cepat</h2></div><div class="quick-grid"><a href="index.php?page=manage-books" class="quick-card">＋<strong>Kelola buku</strong><small>Tambah dan edit koleksi</small></a><a href="index.php?page=categories" class="quick-card">▦<strong>Kategori</strong><small>Atur kategori buku</small></a><a href="index.php?page=admin-loans" class="quick-card">⇄<strong>Peminjaman</strong><small>Pantau transaksi</small></a><a href="index.php?page=monitoring" class="quick-card">⌁<strong>Monitoring node</strong><small>Status server</small></a></div>';
} elseif ($page==='manage-books') {
    require_admin();
    $rows=$pdo->query('SELECT b.*,c.category_name,bf.original_filename,bf.file_size FROM books b LEFT JOIN categories c ON c.id=b.category_id LEFT JOIN book_files bf ON bf.book_id=b.id ORDER BY b.id DESC')->fetchAll();
    echo '<div class="section-head"><div><span class="eyebrow">ADMIN</span><h1>Manajemen buku</h1></div><a class="btn btn-primary" href="index.php?page=book-form">＋ Tambah buku</a></div><div class="table-wrap"><table><thead><tr><th>Judul</th><th>Kategori</th><th>Lisensi</th><th>PDF</th><th>Aksi</th></tr></thead><tbody>';
    foreach($rows as $r) {
        $thumb = !empty($r['cover_image'])
            ? '<img class="table-cover" src="'.e($r['cover_image']).'" alt="Cover '.e($r['title']).'">'
            : '<div class="table-cover placeholder">'.e(mb_strtoupper(mb_substr($r['title'],0,1))).'</div>';
        $pdfCell = !empty($r['original_filename'])
            ? '<span class="badge badge-ok">PDF tersedia</span><small>'.e(round($r['file_size']/1048576,2)).' MB</small>'
            : '<span class="badge badge-no">Belum ada PDF</span>';
        echo '<tr><td><div class="book-cell">'.$thumb.'<div><strong>'.e($r['title']).'</strong><small>'.e($r['author']).'</small></div></div></td><td>'.e($r['category_name']).'</td><td>'.($r['total_license']-$r['borrowed_license']).' / '.$r['total_license'].'</td><td>'.$pdfCell.'</td><td><a class="text-link" href="index.php?page=book-form&id='.$r['id'].'">Edit</a> <form class="inline" method="post" onsubmit="return confirm(\'Hapus buku ini?\')"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="delete_book"><input type="hidden" name="id" value="'.$r['id'].'"><button class="link-button danger">Hapus</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
} elseif ($page==='book-form') {
    require_admin();$id=(int)($_GET['id']??0);$b=['book_code'=>'','title'=>'','isbn'=>'','author'=>'','publisher'=>'','publication_year'=>'','category_id'=>'','description'=>'','total_license'=>1,'cover_image'=>null];
    if($id){$q=$pdo->prepare('SELECT * FROM books WHERE id=?');$q->execute([$id]);$b=$q->fetch()?:$b;}
    $file=false;
    if($id){$fq=$pdo->prepare('SELECT original_filename,file_size,uploaded_at FROM book_files WHERE book_id=?');$fq->execute([$id]);$file=$fq->fetch();}
    $cats=$pdo->query('SELECT * FROM categories ORDER BY category_name')->fetchAll();
    echo '<div class="auth-wrap"><div class="auth-card wide"><span class="eyebrow">ADMIN · KOLEKSI</span><h1>'.($id?'Edit':'Tambah').' buku</h1><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="save_book"><input type="hidden" name="id" value="'.$id.'"><label>Kode buku</label><input name="book_code" value="'.e($b['book_code']).'"><label>Judul</label><input name="title" required value="'.e($b['title']).'"><label>Penulis</label><input name="author" required value="'.e($b['author']).'"><label>ISBN</label><input name="isbn" value="'.e($b['isbn']).'"><label>Penerbit</label><input name="publisher" value="'.e($b['publisher']).'"><label>Tahun terbit</label><input type="number" name="publication_year" value="'.e($b['publication_year']).'"><label>Kategori</label><select name="category_id"><option value="">Pilih kategori</option>';
    foreach($cats as $c) echo '<option value="'.$c['id'].'" '.($b['category_id']==$c['id']?'selected':'').'>'.e($c['category_name']).'</option>';
    echo '</select><label>Deskripsi</label><textarea name="description" rows="4">'.e($b['description']).'</textarea><label>Total lisensi</label><input type="number" name="total_license" min="1" value="'.e($b['total_license']).'">';
    echo '<label>Cover buku (JPG, PNG, WEBP · maks. 3 MB)</label>';
    if (!empty($b['cover_image'])) echo '<div class="file-status"><img class="admin-cover-preview" src="'.e($b['cover_image']).'" alt="Cover buku"><div><span class="badge badge-ok">Cover sudah diunggah</span><small>Pilih file baru hanya jika ingin mengganti.</small></div></div>';
    else echo '<div class="file-status"><span class="badge badge-no">Belum ada cover</span></div>';
    echo '<input type="file" name="cover" accept="image/jpeg,image/png,image/webp">';
    echo '<label>File e-book PDF (maks. 20 MB)</label>';
    if ($file) echo '<div class="file-status"><span class="badge badge-ok">PDF sudah diunggah</span><div><strong>'.e($file['original_filename']).'</strong><small>'.e(round($file['file_size']/1048576,2)).' MB · diunggah '.e(date('d M Y H:i',strtotime($file['uploaded_at']))).'</small></div></div>';
    else echo '<div class="file-status"><span class="badge badge-no">Belum ada PDF</span></div>';
    echo '<input type="file" name="pdf" accept="application/pdf"><small class="muted">Kosongkan jika tidak ingin mengganti file.</small><button class="btn btn-primary full">Simpan buku</button></form></div></div>';
} elseif ($page==='categories') {
    require_admin();
    $editId=(int)($_GET['edit']??0);
    $editing=['id'=>0,'category_name'=>'','description'=>''];
    if ($editId>0) {
        $q=$pdo->prepare('SELECT * FROM categories WHERE id=?');
        $q->execute([$editId]);
        $editing=$q->fetch() ?: $editing;
    }
    $rows=$pdo->query('SELECT c.*,COUNT(b.id) AS book_count FROM categories c LEFT JOIN books b ON b.category_id=c.id GROUP BY c.id ORDER BY c.category_name')->fetchAll();
    echo '<div class="page-heading"><span class="eyebrow">ADMIN</span><h1>Kategori buku</h1><p class="muted">Tambah, ubah, dan hapus kategori koleksi DIGILIB.</p></div><div class="split">';
    echo '<form class="panel" method="post"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="save_category"><input type="hidden" name="category_id" value="'.(int)$editing['id'].'"><h3>'.($editing['id']?'Edit kategori':'Tambah kategori').'</h3><label>Nama kategori</label><input name="category_name" required maxlength="100" value="'.e($editing['category_name']).'"><label>Deskripsi</label><textarea name="description">'.e($editing['description']).'</textarea><button class="btn btn-primary">'.($editing['id']?'Simpan perubahan':'Tambah kategori').'</button>';
    if ($editing['id']) echo ' <a class="btn btn-outline" href="index.php?page=categories">Batal</a>';
    echo '</form><div class="panel"><h3>Daftar kategori</h3>';
    foreach($rows as $r) {
        echo '<div class="list-row category-row"><div><strong>'.e($r['category_name']).'</strong><small>'.e($r['description']).' · '.(int)$r['book_count'].' buku</small></div><div class="category-actions"><a class="text-link" href="index.php?page=categories&edit='.(int)$r['id'].'">Edit</a><form class="inline" method="post" onsubmit="return confirm(\'Hapus kategori ini?\')"><input type="hidden" name="csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="delete_category"><input type="hidden" name="category_id" value="'.(int)$r['id'].'"><button type="submit" class="link-button danger" '.((int)$r['book_count']>0?'disabled title="Kategori masih digunakan oleh buku"':'').'>Hapus</button></form></div></div>';
    }
    if (!$rows) echo '<p class="muted">Belum ada kategori.</p>';
    echo '</div></div>';
} elseif ($page==='admin-loans') {
    require_admin();expire_loans();$rows=$pdo->query('SELECT l.*,u.name,u.email,b.title FROM loans l JOIN users u ON u.id=l.user_id JOIN books b ON b.id=l.book_id ORDER BY l.id DESC LIMIT 200')->fetchAll();
    echo '<div class="page-heading"><span class="eyebrow">ADMIN</span><h1>Transaksi peminjaman</h1></div><div class="table-wrap"><table><thead><tr><th>Anggota</th><th>Buku</th><th>Pinjam</th><th>Berakhir</th><th>Status</th></tr></thead><tbody>';
    foreach($rows as $r) echo '<tr><td>'.e($r['name']).'<small>'.e($r['email']).'</small></td><td>'.e($r['title']).'</td><td>'.e($r['borrowed_at']).'</td><td>'.e($r['expires_at']).'</td><td><span class="badge">'.e($r['status']).'</span></td></tr>';
    echo '</tbody></table></div>';
} elseif ($page==='members') {
    require_admin();
    $rows=$pdo->query("SELECT id,name,email,phone,is_verified,created_at FROM users WHERE role='member' ORDER BY created_at DESC")->fetchAll();
    echo '<div class="page-heading"><span class="eyebrow">ADMIN</span><h1>Direktori anggota</h1><p class="muted">Daftar anggota yang telah mendaftar di DIGILIB.</p></div><div class="table-wrap"><table><thead><tr><th>Nama</th><th>Email</th><th>Telepon</th><th>Status</th><th>Terdaftar</th></tr></thead><tbody>';
    foreach($rows as $r) echo '<tr><td><strong>'.e($r['name']).'</strong></td><td>'.e($r['email']).'</td><td>'.e($r['phone']).'</td><td><span class="badge">'.($r['is_verified']?'Terverifikasi':'Belum verifikasi').'</span></td><td>'.e($r['created_at']).'</td></tr>';
    if(!$rows) echo '<tr><td colspan="5">Belum ada anggota.</td></tr>';
    echo '</tbody></table></div>';
} elseif ($page==='monitoring') {
    require_admin();echo '<div class="page-heading"><span class="eyebrow">DISTRIBUTED SYSTEM</span><h1>Monitoring node</h1><p class="muted">Status node diambil dari endpoint health masing-masing instance.</p></div><div class="stats-grid"><div class="stat-card"><span>Node aktif</span><strong id="node-count">Memeriksa…</strong></div><div class="stat-card"><span>Database</span><strong class="green">Shared MySQL</strong></div></div><div id="nodes" class="quick-grid"></div><script>
async function checkNodes(){const el=document.getElementById("nodes");let ok=0;for(const [name,url] of [["Node 1","/node1/health"],["Node 2","/node2/health"]]){try{const r=await fetch(url);const d=await r.json();if(r.ok)ok++;el.innerHTML+=`<div class="quick-card"><strong>${name}</strong><span class="green">● ${d.status}</span><small>${d.node||"API node"}</small></div>`}catch(e){el.innerHTML+=`<div class="quick-card"><strong>${name}</strong><span class="danger">● Tidak terhubung</span></div>`}}document.getElementById("node-count").textContent=ok+"/2";}checkNodes();</script>';
} else {
    echo '<div class="empty-state"><h2>Halaman tidak ditemukan</h2><a href="index.php">Kembali ke beranda</a></div>';
}
page_footer();

// Kartu buku untuk katalog, beranda, dan landing page.
function render_book_card(array $b): void {
    $available=(int)$b['total_license']-(int)$b['borrowed_license'];
    $cover=!empty($b['cover_image']) ? '<img class="book-cover-img" src="'.e($b['cover_image']).'" alt="Cover '.e($b['title']).'">' : '<div class="cover-placeholder"><span>'.e(mb_substr($b['title'],0,1)).'</span><small>DIGILIB COLLECTION</small></div>';
    echo '<article class="book-card"><a href="index.php?page=detail&id='.$b['id'].'"><div class="book-cover-wrap">'.$cover.'</div></a><div class="book-info"><span class="book-category">'.e($b['category_name']??'Koleksi').'</span><h3><a href="index.php?page=detail&id='.$b['id'].'">'.e($b['title']).'</a></h3><p>'.e($b['author']).'</p><div class="book-bottom"><span class="'.($available>0?'green':'danger').'">'.($available>0?'Tersedia '.$available:'Kuota penuh').'</span><a href="index.php?page=detail&id='.$b['id'].'" class="text-link">Detail →</a></div></div></article>';
}