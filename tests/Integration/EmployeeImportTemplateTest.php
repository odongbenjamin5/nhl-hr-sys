<?php

require_once __DIR__ . '/../../includes/employee_import.php';

final class EmployeeImportTemplateTest extends DatabaseTestCase
{
    public function testTemplateShowsEveryConfiguredBandAndValidatesGradeSalaryCells(): void
    {
        $grades = db_fetch_all('SELECT name, min_salary, max_salary FROM job_grades ORDER BY level');
        $workbook = bulk_build_import_template(bulk_import_template_headers(), $grades);

        try {
            self::assertSame(
                ['Employee Import', 'Job Grade Salary Bands', 'Instructions'],
                $workbook->getSheetNames()
            );

            $employeeSheet = $workbook->getSheetByName('Employee Import');
            $bandsSheet = $workbook->getSheetByName('Job Grade Salary Bands');
            self::assertNotNull($employeeSheet);
            self::assertNotNull($bandsSheet);

            foreach ($grades as $index => $grade) {
                $row = $index + 3;
                self::assertSame($grade['name'], $employeeSheet->getCell('AA' . $row)->getValue());
                self::assertSame((float) $grade['min_salary'], (float) $employeeSheet->getCell('AB' . $row)->getValue());
                self::assertSame((float) $grade['max_salary'], (float) $employeeSheet->getCell('AC' . $row)->getValue());
                self::assertSame($grade['name'], $bandsSheet->getCell('A' . $row)->getValue());
                self::assertSame((float) $grade['min_salary'], (float) $bandsSheet->getCell('B' . $row)->getValue());
                self::assertSame((float) $grade['max_salary'], (float) $bandsSheet->getCell('C' . $row)->getValue());
            }

            self::assertSame(
                PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST,
                $employeeSheet->getCell('Q2')->getDataValidation()->getType()
            );
            self::assertSame(
                PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_CUSTOM,
                $employeeSheet->getCell('W2')->getDataValidation()->getType()
            );
            self::assertStringContainsString(
                'VLOOKUP',
                $employeeSheet->getCell('W2')->getDataValidation()->getFormula1()
            );
            self::assertStringContainsString(
                'UGX',
                $bandsSheet->getStyle('B3')->getNumberFormat()->getFormatCode()
            );
        } finally {
            $workbook->disconnectWorksheets();
        }
    }
}
