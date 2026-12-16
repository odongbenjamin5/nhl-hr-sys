<?php

use PHPUnit\Framework\TestCase;

final class SecurityHelpersTest extends TestCase
{
    public function testHtmlEscapingNeutralizesMarkup(): void
    {
        self::assertSame('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', e('<script>alert("x")</script>'));
    }

    public function testCsvTextNeutralizesSpreadsheetFormulaPrefixes(): void
    {
        self::assertSame("'=1+1", csv_safe_text('=1+1'));
        self::assertSame("'  +1+1", csv_safe_text('  +1+1'));
        self::assertSame("'\t@SUM(A1:A2)", csv_safe_text("\t@SUM(A1:A2)"));
        self::assertSame('Employee name', csv_safe_text('Employee name'));
    }

    public function testRoleHelpersReadTheCurrentSession(): void
    {
        $originalSession = $_SESSION ?? [];

        try {
            $_SESSION = [];
            self::assertFalse(is_logged_in());
            self::assertFalse(is_admin());

            $_SESSION = ['user_id' => 17, 'user_role' => 'HR_OFFICER'];
            self::assertTrue(is_logged_in());
            self::assertFalse(is_admin());
            self::assertSame(17, current_user_id());

            $_SESSION['user_role'] = 'HR_ADMIN';
            self::assertTrue(is_admin());
        } finally {
            $_SESSION = $originalSession;
        }
    }
}
