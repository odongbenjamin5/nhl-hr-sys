<?php
/**
 * Serve privately stored employee photographs and employment documents.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

start_session();
require_login();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$relativePath = $_GET['path'] ?? '';
if (!is_string($relativePath)
    || !preg_match('#^(photos|documents)/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp|gif|pdf|doc|docx)$#iD', $relativePath)
) {
    http_response_code(404);
    exit;
}

$storageRoot = realpath(UPLOAD_PATH);
$filePath = $storageRoot === false
    ? false
    : realpath($storageRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
$storagePrefix = $storageRoot === false
    ? ''
    : rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

if ($filePath === false || !str_starts_with($filePath, $storagePrefix) || !is_file($filePath)) {
    http_response_code(404);
    exit;
}

$extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
$disposition = $_GET['disposition'] ?? 'attachment';
if (!is_string($disposition) || !in_array($disposition, ['attachment', 'inline'], true)) {
    http_response_code(404);
    exit;
}
$allowedMimeTypes = [
    'image/jpeg' => ['jpg', 'jpeg'],
    'image/png' => ['png'],
    'image/webp' => ['webp'],
    'image/gif' => ['gif'],
    'application/pdf' => ['pdf'],
    'application/msword' => ['doc'],
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = $finfo ? finfo_file($finfo, $filePath) : false;
if ($finfo) finfo_close($finfo);

if (!is_string($mimeType)
    || !isset($allowedMimeTypes[$mimeType])
    || !in_array($extension, $allowedMimeTypes[$mimeType], true)
) {
    http_response_code(404);
    exit;
}

$isPhoto = str_starts_with($relativePath, 'photos/');
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($filePath));
$isInlinePdf = !$isPhoto && $extension === 'pdf' && $disposition === 'inline';
header('Content-Disposition: ' . (($isPhoto || $isInlinePdf) ? 'inline' : 'attachment') . '; filename="employee-file.' . $extension . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: sandbox');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    readfile($filePath);
}
