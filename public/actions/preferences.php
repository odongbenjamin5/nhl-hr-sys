<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/preferences.php';

start_session();
require_login();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Only preference updates are accepted.']);
    exit;
}
if (!verify_csrf()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your session has expired. Refresh and try again.']);
    exit;
}

$key = (string) post('key', '');
$value = (string) post('value', '');
if ($key !== 'sidebar.collapsed' || !in_array($value, ['true', 'false'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'The requested preference is not supported.']);
    exit;
}

try {
    user_preference_set($key, $value === 'true');
    echo json_encode(['success' => true]);
} catch (Throwable $exception) {
    error_log('User preference update failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'The preference could not be saved.']);
}
