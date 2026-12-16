<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/employee_import.php';

final class ValidationTest extends TestCase
{
    public function testMoneyParsingHandlesCommonInputFormats(): void
    {
        self::assertSame(1500000.0, parse_money('1,500,000'));
        self::assertSame(1500000.0, parse_money('1 500 000'));
        self::assertSame(0.0, parse_money(''));
    }

    public function testTaxPercentageRatesRequireWholeNumbersFromZeroThroughOneHundred(): void
    {
        self::assertSame(5, parse_whole_percentage_rate('5'));
        self::assertSame(100, parse_whole_percentage_rate('100'));
        self::assertSame(0, parse_whole_percentage_rate('0'));
        self::assertNull(parse_whole_percentage_rate('5.5'));
        self::assertNull(parse_whole_percentage_rate('10.25'));
        self::assertNull(parse_whole_percentage_rate('-1'));
        self::assertNull(parse_whole_percentage_rate('101'));
        self::assertNull(parse_whole_percentage_rate(''));
    }

    public function testEmailDateAndPhoneValidation(): void
    {
        self::assertTrue(is_valid_email('hr@example.test'));
        self::assertFalse(is_valid_email('not-an-email'));
        self::assertTrue(is_valid_date('2024-02-29'));
        self::assertFalse(is_valid_date('2025-02-29'));
        self::assertFalse(is_valid_date('2024-2-9'));
        self::assertFalse(is_valid_date(''));
        self::assertTrue(is_valid_phone('+256 701 234 567'));
        self::assertFalse(is_valid_phone('phone-number'));
    }

    public function testImportMoneyValidationRejectsMalformedAndOverPrecisionValues(): void
    {
        self::assertTrue(is_valid_import_money('1,500,000.25'));
        self::assertTrue(is_valid_import_money('1 500 000'));
        self::assertFalse(is_valid_import_money('1,50,000'));
        self::assertFalse(is_valid_import_money('100.123'));
        self::assertFalse(is_valid_import_money(''));
    }

    public function testPositionTitleNormalizationAndValidation(): void
    {
        self::assertSame(
            'Senior Operations Manager',
            bulk_normalize_position_title("  Senior\tOperations   Manager  ")
        );
        self::assertSame(
            bulk_position_title_key('Senior Operations Manager'),
            bulk_position_title_key(' senior  operations manager ')
        );
        self::assertTrue(bulk_position_title_is_valid('Operations Manager'));
        self::assertFalse(bulk_position_title_is_valid(''));
        self::assertFalse(bulk_position_title_is_valid("Invalid\0Position"));
        self::assertFalse(bulk_position_title_is_valid(str_repeat('x', 151)));
    }

    public function testDepartmentNameNormalizationAndValidation(): void
    {
        self::assertSame('Human Resources', bulk_normalize_department_name('  Human Resources  '));
        self::assertSame(
            bulk_department_name_key('Human Resources'),
            bulk_department_name_key(' human resources ')
        );
        self::assertTrue(bulk_department_name_is_valid('Human Resources'));
        self::assertFalse(bulk_department_name_is_valid(''));
        self::assertFalse(bulk_department_name_is_valid("Invalid\0Department"));
        self::assertFalse(bulk_department_name_is_valid(str_repeat('x', 121)));
    }

    public function testBasicSalaryMustBeWithinAnExistingGradeBandIncludingItsBoundaries(): void
    {
        $grade = ['name' => 'Validation Grade', 'min_salary' => 1000, 'max_salary' => 2000];

        self::assertTrue(salary_in_range(1000, $grade));
        self::assertTrue(salary_in_range(2000, $grade));
        self::assertFalse(salary_in_range(999.99, $grade));
        self::assertFalse(salary_in_range(2000.01, $grade));
        self::assertFalse(salary_in_range(1500, null));
        self::assertNull(basic_salary_band_error(1000, $grade));
        self::assertNotNull(basic_salary_band_error(999.99, $grade));
        self::assertNotNull(basic_salary_band_error(2000.01, $grade));
        self::assertNotNull(basic_salary_band_error(1500, null));
    }

    public function testImportDateAndIdentityNormalization(): void
    {
        self::assertSame('2024-02-29', parse_import_date('29/02/2024'));
        self::assertSame('2024-02-29', parse_import_date('2024-02-29'));
        self::assertNull(parse_import_date('31/02/2024'));
        self::assertSame('256701234567', normalize_phone('+256 701 234 567'));
        self::assertSame('hr@example.test', normalize_email(' HR@Example.Test '));
    }

    public function testReportingPaginationIsDeterministicAndClamped(): void
    {
        $originalGet = $_GET;
        try {
            $_GET = ['per_page' => '50', 'page' => '3'];
            $state = report_page_state(347);
            self::assertSame(50, $state['per_page']);
            self::assertSame(3, $state['page']);
            self::assertSame(100, $state['offset']);
            self::assertSame(7, $state['total_pages']);

            $_GET = ['per_page' => '1000', 'page' => '999'];
            $clamped = report_page_state(25);
            self::assertSame(100, $clamped['per_page']);
            self::assertSame(1, $clamped['page']);
        } finally {
            $_GET = $originalGet;
        }
    }

    public function testCsrfVerificationRejectsMissingAndMismatchedTokens(): void
    {
        $originalSession = $_SESSION ?? [];
        $originalPost = $_POST;

        try {
            $_SESSION = ['csrf_token' => str_repeat('a', 64)];
            $_POST = ['csrf_token' => str_repeat('a', 64)];
            self::assertTrue(verify_csrf());

            $_POST = ['csrf_token' => str_repeat('b', 64)];
            self::assertFalse(verify_csrf());

            $_POST = [];
            self::assertFalse(verify_csrf());
        } finally {
            $_SESSION = $originalSession;
            $_POST = $originalPost;
        }
    }

    public function testLoginErrorFlashIsClearedWhenConsumedOrWhenANewAttemptStarts(): void
    {
        $originalSession = $_SESSION ?? null;
        try {
            $_SESSION = [];
            self::assertNull(consume_login_flash());

            set_login_error_flash('Invalid email or password.');
            self::assertSame(
                ['type' => 'error', 'message' => 'Invalid email or password.'],
                consume_login_flash()
            );
            self::assertNull(consume_login_flash());

            set_login_error_flash('Previous failed attempt.');
            clear_login_flash();
            set_login_error_flash('Current failed attempt.');
            self::assertSame(
                ['type' => 'error', 'message' => 'Current failed attempt.'],
                consume_login_flash()
            );

            set_login_error_flash('Failed attempt before success.');
            clear_login_flash();
            self::assertNull(consume_login_flash());
        } finally {
            if ($originalSession === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $originalSession;
            }
        }
    }

    public function testReportPreferenceAutoSaveFlashIsSuppressedWithoutDroppingOtherFlashes(): void
    {
        $originalSession = $_SESSION ?? null;
        try {
            $_SESSION = ['flash' => [
                ['type' => 'success', 'message' => 'Report preferences saved to your account.'],
                ['type' => 'success', 'message' => 'Department created.'],
            ]];

            self::assertSame(
                [['type' => 'success', 'message' => 'Department created.']],
                get_flash()
            );
            self::assertArrayNotHasKey('flash', $_SESSION);
        } finally {
            if ($originalSession === null) unset($_SESSION);
            else $_SESSION = $originalSession;
        }
    }
}
