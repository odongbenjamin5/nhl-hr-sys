<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_admin();
$user = db_fetch_one('SELECT profile_photo_path FROM users WHERE id = ?', [current_user_id()]);
$relativePath = $user['profile_photo_path'] ?? null;
if (!$relativePath || !str_starts_with($relativePath, 'profile-photos/')) {
    http_response_code(404);
    exit;
}
$path = hr_secure_file_path($relativePath);
$mime = hr_file_mime($relativePath);
$allowed = ['image/jpeg', 'image/png', 'image/webp'];
if (!$path || !$mime || !in_array($mime, $allowed, true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
