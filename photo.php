<?php
// Shows a photo you took of a book. Only for you: photos are never public.
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require_login();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$st = db()->prepare('SELECT mime, bytes FROM book_photos WHERE id = ?');
$st->execute([$id]);
$row = $st->fetch();
if (!$row) {
    http_response_code(404);
    exit('Photo not found.');
}
$bytes = is_resource($row['bytes']) ? (string)stream_get_contents($row['bytes']) : (string)$row['bytes'];
$etag = '"p' . $id . '"';
// A replaced photo gets a new id, so a photo never changes and the browser can keep it.
header_remove('Pragma');
header_remove('Expires');
header('Cache-Control: private, max-age=31536000, immutable');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Type: ' . (in_array($row['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) ? $row['mime'] : 'application/octet-stream'));
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
echo $bytes;
