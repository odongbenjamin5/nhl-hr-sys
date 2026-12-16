<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/contract_documents.php';

final class ContractDocumentsTest extends TestCase
{
    public function testEveryDisplayedPlaceholderIsReplacedAndUnknownTokensAreNotLeftBehind(): void
    {
        $keys = [
            'company_name', 'company_address', 'company_phone', 'company_email', 'company_tin',
            'employee_name', 'employee_number', 'position', 'position_code', 'department',
            'grade', 'grade_min', 'grade_max', 'contract_type', 'start_date', 'end_date',
            'salary_amount', 'salary_words', 'today_date', 'signed_by',
        ];
        $vars = array_combine($keys, array_map(static fn(string $key): string => 'value-' . $key, $keys));
        $body = implode('|', array_map(static fn(string $key): string => '{{' . $key . '}}', $keys));
        $filled = fill_contract_template($body . '|{{unknown_field}}', $vars);

        self::assertStringNotContainsString('{{', $filled);
        foreach ($vars as $value) {
            self::assertStringContainsString($value, $filled);
        }
        self::assertStringEndsWith('|—', $filled);
    }

    public function testContractHtmlEscapesEmployeeAndTemplateText(): void
    {
        $html = contract_document_html([
            'company_name' => '<script>alert(1)</script>',
            'company_address' => 'Address',
            'signed_by' => 'HR Officer',
            'employee_name' => 'Employee',
            'employee_number' => 'NHL-001',
        ], '<script>not executable</script>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('not executable', $html);
    }

    public function testGeneratedPdfIsAValidPrivateDocumentAndCanBeCleanedUp(): void
    {
        $html = contract_document_html([
            'company_name' => 'NHL',
            'company_address' => 'Kampala',
            'signed_by' => 'HR Officer',
            'employee_name' => 'Test Employee',
            'employee_number' => 'NHL-TEST',
        ], 'Permanent employment contract.');
        $path = contract_save_pdf($html);

        try {
            self::assertStringStartsWith('documents/contract_', $path);
            self::assertStringStartsWith('%PDF-', file_get_contents(DOC_PATH . DIRECTORY_SEPARATOR . basename($path)));
        } finally {
            contract_remove_pdf($path);
        }
    }

    public function testContractDatesRequireValidRangesAndAnEndDateForFixedTermContracts(): void
    {
        self::assertNull(contract_submission_error(1, 1, 'PERMANENT', '2026-01-01', '', 'HR Officer'));
        self::assertNotNull(contract_submission_error(1, 1, 'CONTRACT', '2026-01-01', '', 'HR Officer'));
        self::assertNull(contract_submission_error(1, 1, 'CONTRACT', '2026-01-01', '2026-12-31', 'HR Officer'));
        self::assertNotNull(contract_submission_error(1, 1, 'CONTRACT', '2026-12-31', '2026-01-01', 'HR Officer'));
    }

    public function testContractExpiryStateUsesTheConfiguredWarningWindow(): void
    {
        $today = today_date();
        $soon = date('Y-m-d', strtotime('+10 days', strtotime($today)));
        $later = date('Y-m-d', strtotime('+40 days', strtotime($today)));

        self::assertSame('No end date', contract_expiry_state(null, 30)['label']);
        self::assertSame('Expired', contract_expiry_state('2000-01-01', 30)['label']);
        self::assertSame('Expiring soon', contract_expiry_state($soon, 30)['label']);
        self::assertSame('Active', contract_expiry_state($later, 30)['label']);
    }

    public function testSalaryWordsIncludeFractionalAmountsInsteadOfSilentlyDroppingThem(): void
    {
        self::assertSame('1,250,000.50 UGX', contract_money_amount('1250000.50'));
        self::assertSame('1,250,000 UGX', contract_money_amount('1250000.00'));
        self::assertSame(
            'Uganda Shillings One Million Two Hundred Fifty Thousand and Fifty Cents Only',
            money_to_words('1250000.50')
        );
        self::assertSame('Uganda Shillings Zero Only', money_to_words(0));
    }
}
