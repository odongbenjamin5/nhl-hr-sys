<?php
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

function bulk_import_template_headers(): array
{
    return [
        'Employee Number', 'Employee First Name', 'Employee Last Name', 'Other Names',
        'Gender', 'Date of Birth', 'Nationality', 'National ID', 'Phone Number',
        'Email Address', 'Residential Address', 'Emergency Contact Name',
        'Emergency Contact Phone', 'Relationship', 'Department', 'Position', 'Job Grade',
        'Employment Date', 'Employment Type', 'Contract Start Date', 'Contract End Date',
        'Employment Status', 'Basic Salary', 'Bank Name', 'Bank Account Name', 'Bank Account Number',
    ];
}

function bulk_salary_display(float|int|string|null $amount): string
{
    return money_precise($amount);
}

function bulk_salary_band_display(?array $grade): string
{
    if (!$grade) return 'Unavailable';
    return bulk_salary_display($grade['min_salary']) . ' - ' . bulk_salary_display($grade['max_salary']);
}

function bulk_normalize_department_name(string $name): string
{
    $normalized = preg_replace('/^\s+|\s+$/u', '', $name);
    return is_string($normalized) ? $normalized : trim($name);
}

function bulk_department_name_key(string $name): string
{
    $normalized = bulk_normalize_department_name($name);
    return function_exists('mb_strtolower')
        ? mb_strtolower($normalized, 'UTF-8')
        : strtolower($normalized);
}

function bulk_department_name_is_valid(string $name): bool
{
    if ($name === '' || preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
        return false;
    }

    $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    return $length <= 120;
}

function bulk_normalize_position_title(string $title): string
{
    $normalized = preg_replace('/\s+/u', ' ', $title);
    return is_string($normalized) ? trim($normalized) : '';
}

function bulk_position_title_key(string $title): string
{
    $normalized = bulk_normalize_position_title($title);
    return function_exists('mb_strtolower')
        ? mb_strtolower($normalized, 'UTF-8')
        : strtolower($normalized);
}

function bulk_position_title_is_valid(string $title): bool
{
    if ($title === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $title)) {
        return false;
    }

    $length = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
    return $length <= 150;
}

function bulk_lock_department_name(string $name): void
{
    if (!db()->inTransaction()) {
        throw new LogicException('Department names must be resolved inside a transaction.');
    }

    $entityKey = 'department-name:' . hash('sha256', bulk_department_name_key($name));
    db_execute(
        'INSERT INTO code_sequences (entity_key, `last_value`) VALUES (?, 0)
         ON DUPLICATE KEY UPDATE `last_value` = `last_value`',
        [$entityKey]
    );
}

function bulk_build_import_template(array $headers, array $grades): Spreadsheet
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Employee Import');
    $sheet->fromArray($headers, null, 'A1');
    $sheet->getStyle('A1:Z1')->getFont()->setBold(true);
    $sheet->getStyle('A1:Z1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID);
    $sheet->getStyle('A1:Z1')->getFill()->getStartColor()->setARGB('FFDCE6F1');
    $sheet->freezePane('A2');
    foreach (range('A', 'Z') as $column) {
        $sheet->getColumnDimension($column)->setAutoSize(true);
    }

    $referenceHeaders = [
        'Job Grade',
        'Minimum Basic Salary (UGX)',
        'Maximum Basic Salary (UGX)',
    ];
    $sheet->mergeCells('AA1:AC1');
    $sheet->setCellValue('AA1', 'JOB GRADE SALARY BANDS (UGX)');
    $sheet->getStyle('AA1:AC1')->getFont()->setBold(true);
    $sheet->getStyle('AA1:AC1')->getFont()->getColor()->setARGB('FFFFFFFF');
    $sheet->getStyle('AA1:AC1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID);
    $sheet->getStyle('AA1:AC1')->getFill()->getStartColor()->setARGB('FF1F4E78');
    $sheet->fromArray($referenceHeaders, null, 'AA2');
    $sheet->getStyle('AA2:AC2')->getFont()->setBold(true);
    $sheet->getStyle('AA2:AC2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID);
    $sheet->getStyle('AA2:AC2')->getFill()->getStartColor()->setARGB('FFDCE6F1');
    foreach ($grades as $index => $grade) {
        $sheet->fromArray(
            [[$grade['name'], (float) $grade['min_salary'], (float) $grade['max_salary']]],
            null,
            'AA' . ($index + 3)
        );
    }
    $lastBandRow = max(3, count($grades) + 2);
    $sheet->getStyle('AB3:AC' . $lastBandRow)
        ->getNumberFormat()->setFormatCode('"UGX "#,##0.00');
    $sheet->mergeCells('AA' . ($lastBandRow + 2) . ':AC' . ($lastBandRow + 2));
    $sheet->setCellValue(
        'AA' . ($lastBandRow + 2),
        'Select a configured Job Grade. Basic Salary must be within its minimum and maximum.'
    );
    $sheet->getStyle('AA' . ($lastBandRow + 2) . ':AC' . ($lastBandRow + 2))
        ->getAlignment()->setWrapText(true);
    $sheet->getColumnDimension('AA')->setWidth(24);
    $sheet->getColumnDimension('AB')->setWidth(28);
    $sheet->getColumnDimension('AC')->setWidth(28);

    $bandsSheet = $spreadsheet->createSheet();
    $bandsSheet->setTitle('Job Grade Salary Bands');
    $bandsSheet->fromArray(
        [['Job Grade Salary Bands (UGX)'], $referenceHeaders],
        null,
        'A1'
    );
    $bandsSheet->mergeCells('A1:C1');
    $bandsSheet->getStyle('A1:C1')->getFont()->setBold(true);
    $bandsSheet->getStyle('A1:C1')->getFont()->getColor()->setARGB('FFFFFFFF');
    $bandsSheet->getStyle('A1:C1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID);
    $bandsSheet->getStyle('A1:C1')->getFill()->getStartColor()->setARGB('FF1F4E78');
    $bandsSheet->getStyle('A2:C2')->getFont()->setBold(true);
    $bandsSheet->getStyle('A2:C2')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID);
    $bandsSheet->getStyle('A2:C2')->getFill()->getStartColor()->setARGB('FFDCE6F1');
    foreach ($grades as $index => $grade) {
        $bandsSheet->fromArray(
            [[$grade['name'], (float) $grade['min_salary'], (float) $grade['max_salary']]],
            null,
            'A' . ($index + 3)
        );
    }
    $lastGradeRow = max(3, count($grades) + 2);
    $bandsSheet->getStyle('B3:C' . $lastGradeRow)
        ->getNumberFormat()->setFormatCode('"UGX "#,##0.00');
    $spreadsheet->addNamedRange(new NamedRange('JobGradeNames', $bandsSheet, '$A$3:$A$' . $lastGradeRow));

    $gradeValidation = new DataValidation();
    $gradeValidation->setType(DataValidation::TYPE_LIST);
    $gradeValidation->setErrorStyle(DataValidation::STYLE_STOP);
    $gradeValidation->setAllowBlank(false);
    $gradeValidation->setShowInputMessage(true);
    $gradeValidation->setShowErrorMessage(true);
    $gradeValidation->setFormula1('=JobGradeNames');
    $gradeValidation->setPromptTitle('Configured job grades');
    $gradeValidation->setPrompt('Select a grade listed on the Job Grade Salary Bands worksheet.');
    $gradeValidation->setErrorTitle('Invalid job grade');
    $gradeValidation->setError('Select a configured job grade from the dropdown.');
    for ($row = 2; $row <= 500; $row++) {
        $sheet->getCell('Q' . $row)->setDataValidation(clone $gradeValidation);
    }

    $salaryValidation = new DataValidation();
    $salaryValidation->setType(DataValidation::TYPE_CUSTOM);
    $salaryValidation->setErrorStyle(DataValidation::STYLE_STOP);
    $salaryValidation->setAllowBlank(false);
    $salaryValidation->setShowInputMessage(true);
    $salaryValidation->setShowErrorMessage(true);
    $salaryValidation->setPromptTitle('Basic salary range');
    $salaryValidation->setPrompt('The basic salary must be within the selected job grade range.');
    $salaryValidation->setErrorTitle('Salary outside job grade band');
    $salaryValidation->setError('Enter a basic salary between the selected grade minimum and maximum.');
    for ($row = 2; $row <= 500; $row++) {
        $rowValidation = clone $salaryValidation;
        $rowValidation->setFormula1(
            '=IFERROR(AND($Q' . $row . '<>"",$W' . $row . '>=VLOOKUP($Q' . $row . ',$AA$3:$AC$' .
            $lastBandRow . ',2,FALSE),$W' . $row . '<=VLOOKUP($Q' . $row . ',$AA$3:$AC$' .
            $lastBandRow . ',3,FALSE)),FALSE)'
        );
        $sheet->getCell('W' . $row)->setDataValidation($rowValidation);
    }
    $sheet->getStyle('W2:W500')->getNumberFormat()->setFormatCode('"UGX "#,##0.00');

    foreach (['A', 'B', 'C'] as $column) {
        $bandsSheet->getColumnDimension($column)->setAutoSize(true);
    }
    $bandsSheet->freezePane('A3');

    $instructions = $spreadsheet->createSheet();
    $instructions->setTitle('Instructions');
    $instructions->fromArray([
        ['Employee Import Instructions'],
        ['Choose Job Grade from the dropdown on the Employee Import worksheet.'],
        ['Basic Salary must be within the minimum and maximum configured for that grade.'],
        ['The Job Grade Salary Bands worksheet contains the current configured salary bands.'],
        ['Rows outside their configured salary band are excluded until corrected.'],
        ['Only valid rows are imported after HR confirms the preview.'],
    ], null, 'A1');
    $instructions->getStyle('A1')->getFont()->setBold(true);
    $instructions->getColumnDimension('A')->setAutoSize(true);
    $spreadsheet->setActiveSheetIndex(0);

    return $spreadsheet;
}
