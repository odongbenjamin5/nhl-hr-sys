<?php

final class UserPreferencesTest extends DatabaseTestCase
{
    public function testPreferencesAreIsolatedAndResetOnlyForTheCurrentUser(): void
    {
        $originalSession = $_SESSION ?? [];
        $officerId = (int) db_fetch_scalar(
            'SELECT id FROM users WHERE email = ?',
            [getenv('NHL_TEST_OFFICER_EMAIL') ?: 'test-officer@example.test']
        );
        self::assertGreaterThan(0, $officerId);

        try {
            $_SESSION['user_id'] = $this->testUserId;
            user_preference_set('sidebar.collapsed', true);
            self::assertTrue(user_preference_get('sidebar.collapsed'));

            $_SESSION['user_id'] = $officerId;
            self::assertNull(user_preference_get('sidebar.collapsed'));
            user_preference_set('sidebar.collapsed', false);
            self::assertFalse(user_preference_get('sidebar.collapsed'));
            user_preferences_reset();
            self::assertNull(user_preference_get('sidebar.collapsed'));

            $_SESSION['user_id'] = $this->testUserId;
            self::assertTrue(user_preference_get('sidebar.collapsed'));
        } finally {
            $_SESSION = $originalSession;
        }
    }

    public function testReportFiltersResetPaginationAndExplicitPageNavigationIsPreserved(): void
    {
        $saved = [
            'status' => 'POSTED',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'page' => '4',
            'per_page' => '25',
        ];
        $filtered = report_merge_preference_state(
            $saved,
            ['status' => 'VOIDED', 'per_page' => '5'],
        );

        self::assertSame('VOIDED', $filtered['status']);
        self::assertSame('2026-02-01', $filtered['start_date']);
        self::assertSame('5', $filtered['per_page']);
        self::assertSame('1', $filtered['page']);

        $pageNavigation = report_merge_preference_state(
            $filtered,
            ['status' => 'VOIDED', 'per_page' => '5', 'page' => '2'],
        );
        self::assertSame('2', $pageNavigation['page']);
    }

    public function testAllRowsPaginationResetsAndPersistsThePageNumber(): void
    {
        $originalSession = $_SESSION ?? [];
        $originalGet = $_GET;
        $originalMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SESSION['user_id'] = $this->testUserId;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = ['page' => '4', 'per_page' => 'all'];
        $preferenceKey = report_preference_key();

        try {
            $state = report_page_state_named(500);
            self::assertSame(1, $state['page']);
            self::assertSame(0, $state['offset']);
            self::assertSame('1', user_preference_get($preferenceKey, [])['page']);
        } finally {
            user_preference_delete($preferenceKey);
            $_SESSION = $originalSession;
            $_GET = $originalGet;
            if ($originalMethod === null) unset($_SERVER['REQUEST_METHOD']);
            else $_SERVER['REQUEST_METHOD'] = $originalMethod;
        }
    }

    public function testPreferenceKeysAndSidebarValuesAreValidated(): void
    {
        $originalSession = $_SESSION ?? [];
        try {
            $_SESSION['user_id'] = $this->testUserId;
            $this->expectException(InvalidArgumentException::class);
            user_preference_set('sidebar.collapsed', 'true');
        } finally {
            $_SESSION = $originalSession;
        }
    }
}
