
<?php
require_once 'includes.php';

$user = require_login();

$id = (int)($_GET['id'] ?? 0);

$q = $pdo->prepare(
    'SELECT stored_name, original_name, uploaded_by
     FROM documents WHERE id = ?'
);
$q->execute([$id]);
$row = $q->fetch();

if (!$row) {
    http_response_code(404);
    exit('Document not found.');
}

// Admin: lahat ng documents.
// Staff: sariling uploaded documents lamang, ayon sa kasalukuyang permission.
if (
    $user['role'] !== 'admin' &&
    (int)$row['uploaded_by'] !== (int)$user['id']
) {
    http_response_code(403);
    exit('Hindi ka pinapayagang tingnan ang dokumentong ito.');
}

$path = UPLOAD_DIR . basename($row['stored_name']);

if (!is_file($path)) {
    http_response_code(404);
    exit('File is missing on the server.');
}

$filename = $row['original_name'];
$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

$mimeTypes = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png'
];

$canPreview = isset($mimeTypes[$ext]);

// Actual file preview
if (isset($_GET['raw']) && $_GET['raw'] === '1') {

    if (!$canPreview) {
        http_response_code(415);
        exit('Preview not supported.');
    }

    header('Content-Type: ' . $mimeTypes[$ext]);
    header(
        "Content-Disposition: inline; filename*=UTF-8''" .
        rawurlencode(basename($filename))
    );
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    readfile($path);
    exit;
}

$safeTitle = htmlspecialchars(
    $filename,
    ENT_QUOTES,
    'UTF-8'
);

$safeId = $id;
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Preview - <?= $safeTitle ?></title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f1f4f8;
}

.header {
    background: #12345a;
    color: white;
    padding: 15px 22px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

.header h3 {
    margin: 0;
    font-size: 18px;
    overflow-wrap: anywhere;
}

.actions {
    display: flex;
    gap: 8px;
}

.btn {
    display: inline-block;
    padding: 10px 16px;
    border-radius: 6px;
    text-decoration: none;
    font-size: 14px;
    font-weight: bold;
}

.download {
    background: #0d6efd;
    color: white;
}

.back {
    background: white;
    color: #12345a;
}

.viewer {
    width: 100%;
    height: calc(100vh - 65px);
    border: none;
    display: block;
    background: white;
}

.message {
    background: white;
    max-width: 650px;
    margin: 60px auto;
    padding: 35px;
    border-radius: 12px;
    text-align: center;
    box-shadow: 0 3px 12px rgba(0,0,0,.08);
}

@media(max-width: 600px) {
    .header {
        padding: 12px;
    }

    .viewer {
        height: calc(100vh - 110px);
    }
}
</style>
</head>

<body>

<div class="header">
    <h3>Document Preview: <?= $safeTitle ?></h3>

    <div class="actions">
        <a href="app.html#documents" class="btn back">
            Back
        </a>

        <a href="download.php?id=<?= $safeId ?>"
           class="btn download">
            Download
        </a>
    </div>
</div>

<?php if ($canPreview): ?>

    <iframe
        class="viewer"
        src="preview.php?id=<?= $safeId ?>&raw=1"
        title="Document Preview">
    </iframe>

<?php else: ?>

    <div class="message">
        <h2>Preview is not available</h2>

        <p>
            Hindi direktang sinusuportahan ng browser ang
            Word at Excel preview sa kasalukuyang local setup.
        </p>

        <p>
            Maaari mong i-download ang file upang mabuksan
            ito gamit ang Microsoft Word o Excel.
        </p>

        <a href="download.php?id=<?= $safeId ?>"
           class="btn download">
            Download File
        </a>
    </div>

<?php endif; ?>

</body>
</html>
