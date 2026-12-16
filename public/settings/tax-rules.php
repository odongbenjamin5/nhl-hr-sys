<?php
/**
 * Legacy route retained for bookmarks and links; rule management now lives
 * inside the Deductions module.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/functions.php';

$params = [];
$params['section'] = 'tax-rules';
foreach ([
    'edit' => 'edit_tax',
    'q' => 'tax_q',
    'tax_type' => 'tax_rule_type',
    'status' => 'tax_rule_status',
    'per_page' => 'per_page',
    'print' => 'print',
    'format' => 'format',
] as $oldKey => $newKey) {
    if (isset($_GET[$oldKey]) && is_scalar($_GET[$oldKey])) {
        $params[$newKey] = (string) $_GET[$oldKey];
    }
}
$queryString = http_build_query($params);
redirect('/deductions/types.php' . ($queryString !== '' ? '?' . $queryString : '') . '#tax-rules');
