<?php

function contract_money_amount(float|int|string|null $amount): string
{
    $formatted = number_format((float) ($amount ?? 0), 2, '.', ',');
    if (str_ends_with($formatted, '.00')) {
        $formatted = substr($formatted, 0, -3);
    }
    return $formatted . ' UGX';
}

function contract_template_vars(
    array $employee,
    array $company,
    string $contractType,
    string $startDate,
    string $endDate,
    string $signedBy
): array {
    $grade = employee_grade($employee);
    $department = !empty($employee['department_id'])
        ? db_fetch_scalar("SELECT name FROM departments WHERE id = ?", [(int) $employee['department_id']])
        : null;
    $position = !empty($employee['position_id'])
        ? db_fetch_one("SELECT title, code FROM positions WHERE id = ?", [(int) $employee['position_id']])
        : null;
    $salary = $employee['basic_salary'] ?? 0;
    $fullName = trim(
        ($employee['first_name'] ?? '') . ' '
        . ($employee['other_names'] ?? '') . ' '
        . ($employee['last_name'] ?? '')
    );
    $optional = static function ($value): string {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? '—' : $value;
    };

    return [
        'company_name' => $optional($company['name'] ?? null),
        'company_address' => $optional($company['address'] ?? null),
        'company_phone' => $optional($company['phone'] ?? null),
        'company_email' => $optional($company['email'] ?? null),
        'company_tin' => $optional($company['tin_number'] ?? null),
        'employee_name' => $optional($fullName),
        'employee_number' => $optional($employee['employee_number'] ?? null),
        'position' => $optional($position['title'] ?? null),
        'position_code' => $optional($position['code'] ?? null),
        'department' => $optional($department),
        'grade' => $optional($grade['name'] ?? null),
        'grade_min' => $grade ? contract_money_amount($grade['min_salary']) : '—',
        'grade_max' => $grade ? contract_money_amount($grade['max_salary']) : '—',
        'contract_type' => humanize_enum($contractType),
        'start_date' => long_date($startDate),
        'end_date' => $endDate !== ''
            ? long_date($endDate)
            : ($contractType === 'PERMANENT' ? 'No end date' : 'Not provided'),
        'salary_amount' => contract_money_amount($salary),
        'salary_words' => money_to_words($salary),
        'today_date' => long_date(today_date()),
        'signed_by' => $optional($signedBy),
    ];
}

function fill_contract_template(string $body, array $vars): string
{
    $replacements = [];
    foreach ($vars as $key => $value) {
        $replacements['{{' . $key . '}}'] = (string) $value;
    }

    $filled = strtr($body, $replacements);
    return preg_replace('/\{\{\s*[A-Za-z0-9_]+\s*\}\}/', '—', $filled) ?? $filled;
}

function contract_body_html(string $filled): string
{
    $lines = preg_split('/\r\n|\r|\n/', $filled);
    $html = '';
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $html .= '<p style="margin:0 0 10px 0;line-height:1.65;">' . e($line) . '</p>';
    }
    return $html;
}

function contract_document_html(array $vars, string $filled): string
{
    return '<!doctype html><html><head><meta charset="utf-8"><title>Employment Contract</title>'
        . '<style>body{font-family:DejaVu Sans,sans-serif;font-size:11pt;color:#111;line-height:1.5}'
        . 'h1{text-align:center;font-size:16pt;margin:0 0 6px}'
        . '.company-address{text-align:center;color:#555;margin:0 0 18px}'
        . '.signature{width:100%;margin-top:42px;border-collapse:collapse}'
        . '.signature td{width:50%;vertical-align:top;padding:8px 18px 0 0}'
        . '.signature-line{border-top:1px solid #222;padding-top:8px}</style></head><body>'
        . '<h1>' . e($vars['company_name']) . '</h1>'
        . '<p class="company-address">' . e($vars['company_address']) . '</p><hr>'
        . contract_body_html($filled)
        . '<table class="signature"><tr>'
        . '<td><div class="signature-line">Authorized Signatory<br>' . e($vars['signed_by'])
        . '<br>For: ' . e($vars['company_name']) . '</div></td>'
        . '<td><div class="signature-line">Employee<br>' . e($vars['employee_name'])
        . '<br>Employee: ' . e($vars['employee_number']) . '</div></td>'
        . '</tr></table></body></html>';
}

function contract_pdf_bytes(string $html): string
{
    if (!class_exists(\Dompdf\Dompdf::class)) {
        throw new RuntimeException('PDF generation is unavailable. Install the application Composer dependencies.');
    }

    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $pdf = new \Dompdf\Dompdf($options);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    $pdf->render();
    $bytes = $pdf->output();

    if (!str_starts_with($bytes, '%PDF-')) {
        throw new RuntimeException('The PDF renderer returned an invalid document.');
    }
    return $bytes;
}

function contract_save_pdf(string $html): string
{
    if (!is_dir(DOC_PATH) && !mkdir(DOC_PATH, 0770, true) && !is_dir(DOC_PATH)) {
        throw new RuntimeException('Contract document storage could not be created.');
    }

    $filename = 'contract_' . bin2hex(random_bytes(16)) . '.pdf';
    $destination = DOC_PATH . DIRECTORY_SEPARATOR . $filename;
    $temporary = $destination . '.tmp';
    $bytes = contract_pdf_bytes($html);

    if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
        if (is_file($temporary)) {
            unlink($temporary);
        }
        throw new RuntimeException('The generated contract PDF could not be written.');
    }
    if (!rename($temporary, $destination)) {
        unlink($temporary);
        throw new RuntimeException('The generated contract PDF could not be saved.');
    }

    return 'documents/' . $filename;
}

function contract_remove_pdf(string $relativePath): void
{
    if (!preg_match('#^documents/contract_[a-f0-9]{32}\.pdf$#D', $relativePath)) {
        return;
    }
    $path = DOC_PATH . DIRECTORY_SEPARATOR . basename($relativePath);
    if (is_file($path) && !unlink($path)) {
        error_log('Unable to remove an unrecorded generated contract PDF.');
    }
}

function contract_submission_error(
    int $employeeId,
    int $templateId,
    string $contractType,
    string $startDate,
    string $endDate,
    string $signedBy
): ?string {
    if ($employeeId <= 0) {
        return 'Select an employee.';
    }
    if ($templateId <= 0) {
        return 'Select an active contract template.';
    }
    if (!in_array($contractType, ['PERMANENT', 'CONTRACT', 'PROBATION', 'INTERN', 'CONSULTANT'], true)) {
        return 'Select a valid contract type.';
    }
    if (!is_valid_date($startDate)) {
        return 'Enter a valid contract start date.';
    }
    if ($endDate !== '' && !is_valid_date($endDate)) {
        return 'Enter a valid contract end date.';
    }
    if ($endDate !== '' && $endDate < $startDate) {
        return 'The contract end date cannot be before its start date.';
    }
    if ($contractType === 'CONTRACT' && $endDate === '') {
        return 'Enter an end date for a fixed-term contract.';
    }
    if (trim($signedBy) === '') {
        return 'Enter the authorized signatory.';
    }
    if (mb_strlen(trim($signedBy)) > 120) {
        return 'The authorized signatory cannot exceed 120 characters.';
    }
    return null;
}

function contract_expiry_state(?string $endDate, int $warningDays): array
{
    if (!$endDate) {
        return ['label' => 'No end date', 'variant' => 'secondary'];
    }
    if ($endDate < today_date()) {
        return ['label' => 'Expired', 'variant' => 'danger'];
    }
    $warningDays = max(1, $warningDays);
    $warningThrough = date('Y-m-d', strtotime('+' . $warningDays . ' days', strtotime(today_date())));
    if ($endDate <= $warningThrough) {
        return ['label' => 'Expiring soon', 'variant' => 'warning'];
    }
    return ['label' => 'Active', 'variant' => 'success'];
}
