<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/preferences.php';

start_session();
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        redirect_with_error('/settings/preferences.php', 'Your session expired. Refresh and try again.');
    }
    if (post('action') !== 'reset') {
        redirect_with_error('/settings/preferences.php', 'Unknown preference action.');
    }
    try {
        user_preferences_reset();
        redirect_with_success('/settings/preferences.php?reset=1', 'Your saved preferences were reset. Business records and system settings were not changed.');
    } catch (Throwable $exception) {
        error_log('User preference reset failed: ' . $exception->getMessage());
        redirect_with_error('/settings/preferences.php', 'Your preferences could not be reset.');
    }
}

$sidebarPreference = user_preference_get('sidebar.collapsed');
layout_header('My Preferences', 'Manage display and report preferences for your account');
breadcrumb([['label' => 'Settings', 'href' => '/settings/profile.php'], ['label' => 'My Preferences']]);
page_header('My Preferences', 'Display and report preferences save automatically to your account.');
?>
<div class="row g-3">
    <div class="col-lg-8">
        <?php card_start('Saved preferences'); ?>
        <div class="d-flex align-items-start gap-3 mb-3">
            <i class="bi bi-info-circle text-primary fs-4" aria-hidden="true"></i>
            <div>
                <div class="fw-semibold">Your settings follow your account</div>
                <p class="text-muted mb-0">
                    Report filters, search terms and page sizes are saved when you use a report.
                    The desktop sidebar state is also saved. Preferences are private to your user account.
                </p>
            </div>
        </div>
        <div class="small text-muted mb-4">
            Desktop sidebar: <?= $sidebarPreference === true ? 'Collapsed' : 'Expanded' ?>.
            No passwords, unfinished forms or transaction data are stored as preferences.
        </div>
        <form method="post" onsubmit="return confirm('Reset only your saved display and report preferences? Business records and system settings will not be changed.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset">
            <button type="submit" class="btn btn-outline-danger">
                <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset My Preferences
            </button>
        </form>
        <?php card_end(); ?>
    </div>
</div>
<?php if (query('reset') === '1'): ?>
<script>
try {
    localStorage.removeItem('nhlHrSidebarCollapsed:<?= (int) current_user_id() ?>');
    localStorage.removeItem('nhlHrSidebarCollapsed');
} catch (error) {
    console.warn('Unable to clear the local sidebar display preference.', error);
}
</script>
<?php endif; ?>
<?php layout_footer(); ?>
