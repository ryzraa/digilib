
<?php
require_once __DIR__ . '/includes/bootstrap.php';

require_login();

if (current_user()['role'] !== 'member') {
    http_response_code(403);
    exit('Akses ditolak.');
}

$loanId = (int)($_GET['loan_id'] ?? 0);

$q = db()->prepare("
    SELECT
        l.*,
        b.title,
        b.author,
        bf.storage_name
    FROM loans l
    JOIN books b ON b.id = l.book_id
    LEFT JOIN book_files bf ON bf.book_id = b.id
    WHERE l.id = ? AND l.user_id = ?
");

$q->execute([
    $loanId,
    current_user()['id']
]);

$loan = $q->fetch();

if (
    !$loan ||
    $loan['status'] !== 'ACTIVE' ||
    strtotime($loan['expires_at']) <= time()
) {
    http_response_code(403);
    exit('Masa akses buku telah berakhir atau peminjaman tidak valid.');
}

if (
    !$loan['storage_name'] ||
    !is_file(STORAGE_PATH . '/' . $loan['storage_name'])
) {
    http_response_code(404);
    exit('File buku belum tersedia.');
}

$fileUrl = '../pdf-stream.php?loan_id=' . $loanId;

$viewerUrl = 'pdf-viewer/viewer.html?file=' .
    rawurlencode($fileUrl);
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title><?= e($loan['title']) ?> - DIGILIB Reader</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #e9edf3;
            overflow: hidden;
        }

        .reader-header {
            height: 65px;
            width: 100%;
            background: #193b65;
            color: white;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 25px;
            gap: 15px;
        }

        .book-info {
            min-width: 0;
        }

        .book-info strong {
            display: block;
            font-size: 15px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .book-info small {
            display: block;
            color: #c9d9eb;
            font-size: 11px;
            margin-top: 3px;
        }

        .reader-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .reader-btn {
            border: none;
            padding: 10px 16px;
            border-radius: 7px;
            cursor: pointer;
            font-weight: bold;
            font-size: 12px;
            text-decoration: none;
        }

        .back-btn {
            background: white;
            color: #193b65;
        }

        .back-btn:hover {
            background: #eaf3fc;
        }

        .fullscreen-btn {
            background: #3977b8;
            color: white;
        }

        .fullscreen-btn:hover {
            background: #4b8bc9;
        }

        .reader-container {
            width: 100%;
            height: calc(100vh - 65px);
            background: #dce2e9;
        }

        .reader-container iframe {
            width: 100%;
            height: 100%;
            display: block;
            border: none;
        }

        .reader-container:fullscreen {
            height: 100vh;
            background: #dce2e9;
        }

        .reader-container:fullscreen iframe {
            height: 100vh;
        }

        @media(max-width:600px) {
            .reader-header {
                padding: 0 10px;
                height: 60px;
            }

            .book-info strong {
                font-size: 11px;
            }

            .book-info small {
                font-size: 9px;
            }

            .reader-btn {
                padding: 8px;
                font-size: 10px;
            }

            .reader-container {
                height: calc(100vh - 60px);
            }
        }
    </style>
</head>

<body>

<header class="reader-header">

    <div class="book-info">
        <strong><?= e($loan['title']) ?></strong>

        <small>
            <?= e($loan['author']) ?>
            · Batas akses:
            <?= e($loan['expires_at']) ?>
        </small>
    </div>

    <div class="reader-actions">

        <a href="index.php?page=shelf"
           class="reader-btn back-btn">
            ← Rak Buku
        </a>

        <button
            class="reader-btn fullscreen-btn"
            onclick="toggleFullscreen()">

            ⛶ Layar Penuh

        </button>

    </div>

</header>

<div class="reader-container" id="readerContainer">

    <iframe
        src="<?= e($viewerUrl) ?>"
        title="DIGILIB PDF Reader"
        allowfullscreen>
    </iframe>

</div>

<script>
function toggleFullscreen() {

    const container =
        document.getElementById('readerContainer');

    if (!document.fullscreenElement) {

        container.requestFullscreen().catch(function() {
            alert('Mode layar penuh tidak dapat dibuka.');
        });

    } else {

        document.exitFullscreen();

    }
}
</script>

</body>
</html>