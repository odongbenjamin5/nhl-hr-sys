<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/hr_modules.php';

start_session();
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        redirect_with_error('/settings/profile.php', 'Invalid session token.');
    }

    $userId = current_user_id();
    $user = db_fetch_one('SELECT profile_photo_path FROM users WHERE id = ?', [$userId]);
    if (!$user) {
        redirect_with_error('/settings/profile.php', 'Administrator account not found.');
    }

    $action = post('action', '');
    if ($action === 'update_account') {
        $name = trim((string) post('name', ''));
        $email = strtolower(trim((string) post('email', '')));
        if ($name === '' || !is_valid_email($email)) redirect_with_error('/settings/profile.php', 'Enter a valid name and email address.');
        if (db_fetch_one('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $userId])) redirect_with_error('/settings/profile.php', 'That email address is already in use.');
        try {
            db_transaction(function () use ($userId, $name, $email): void {
                db_execute('UPDATE users SET name = ?, email = ? WHERE id = ?', [$name, $email, $userId]);
                log_audit('UPDATE', 'user_profile', (string) $userId, 'Updated administrator account information', ['email' => $email]);
            });
            $_SESSION['user_name'] = $name;
            $_SESSION['user_email'] = $email;
            redirect_with_success('/settings/profile.php', 'Account information updated.');
        } catch (Throwable $exception) {
            error_log('Administrator account update failed: ' . $exception->getMessage());
            redirect_with_error('/settings/profile.php', 'Account information could not be updated.');
        }
    }
    if ($action === 'remove_photo') {
        if (!$user['profile_photo_path']) {
            redirect_with_error('/settings/profile.php', 'There is no profile photo to remove.');
        }
        try {
            db_transaction(function () use ($userId): void {
                db_execute('UPDATE users SET profile_photo_path = NULL WHERE id = ?', [$userId]);
                log_audit('UPDATE', 'user_profile', (string) $userId, 'Removed administrator profile photo');
            });
        } catch (Throwable $exception) {
            error_log('Administrator profile photo removal failed: ' . $exception->getMessage());
            redirect_with_error('/settings/profile.php', 'Profile photo could not be removed.');
        }
        hr_delete_stored_file($user['profile_photo_path']);
        redirect_with_success('/settings/profile.php', 'Profile photo removed.');
    }

    if ($action !== 'upload_photo') {
        redirect_with_error('/settings/profile.php', 'Unknown profile action.');
    }

    try {
        $upload = $_FILES['profile_photo'] ?? null;
        if (!is_array($upload)) {
            throw new DomainException('Choose a profile photo to upload.');
        }
        $uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Choose a profile photo to upload.');
        }
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
            throw new DomainException('Profile photos must not exceed 2 MB.');
        }
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw new DomainException('The profile photo upload could not be read.');
        }

        $temporaryPath = (string) ($upload['tmp_name'] ?? '');
        $size = (int) ($upload['size'] ?? 0);
        if ($size <= 0 || $size > 2 * 1024 * 1024 || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new DomainException('Choose a valid image no larger than 2 MB.');
        }

        $extension = strtolower((string) pathinfo((string) ($upload['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = [
            'jpg' => ['image/jpeg', 'jpg'],
            'jpeg' => ['image/jpeg', 'jpg'],
            'png' => ['image/png', 'png'],
            'webp' => ['image/webp', 'webp'],
        ];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $temporaryPath) : false;
        if ($finfo) finfo_close($finfo);
        $image = @getimagesize($temporaryPath);
        if (!isset($allowed[$extension])
            || !is_string($mime)
            || $mime !== $allowed[$extension][0]
            || !is_array($image)
            || ($image['mime'] ?? null) !== $mime
            || (int) ($image[0] ?? 0) <= 0
            || (int) ($image[1] ?? 0) <= 0
            || (int) $image[0] > 6000
            || (int) $image[1] > 6000
            || (int) $image[0] * (int) $image[1] > 12000000) {
            throw new DomainException('Upload a valid JPEG, PNG or WebP image.');
        }

        $directory = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'profile-photos';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('The profile photo directory could not be created.');
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$extension][1];
        $absolutePath = $directory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($temporaryPath, $absolutePath)) {
            throw new RuntimeException('The profile photo could not be saved.');
        }
        $newPath = 'profile-photos/' . $filename;

        try {
            db_transaction(function () use ($userId, $newPath): void {
                db_execute('UPDATE users SET profile_photo_path = ? WHERE id = ?', [$newPath, $userId]);
                log_audit('UPDATE', 'user_profile', (string) $userId, 'Updated administrator profile photo');
            });
        } catch (Throwable $exception) {
            hr_delete_stored_file($newPath);
            throw $exception;
        }
        hr_delete_stored_file($user['profile_photo_path']);
    } catch (Throwable $exception) {
        error_log('Administrator profile photo update failed: ' . $exception->getMessage());
        redirect_with_error(
            '/settings/profile.php',
            $exception instanceof DomainException ? $exception->getMessage() : 'Profile photo could not be saved.'
        );
    }

    redirect_with_success('/settings/profile.php', 'Profile photo updated.');
}

$user = current_user();
layout_header('Administrator Profile', 'Manage your HR Administrator account photo');
breadcrumb([['label' => 'Settings', 'href' => '/settings/users.php'], ['label' => 'My Profile']]);
page_header('Administrator Profile', 'Your profile photo is visible in the navigation bar.');
?>
<div class="row">
    <div class="col-lg-7">
        <?php card_start('Account Information'); ?>
        <div class="d-flex align-items-center gap-3 mb-4">
            <?php if (!empty($user['profile_photo_path'])): ?>
                <img id="profile-photo-preview" src="<?= e(app_url('/settings/profile-photo.php')) ?>"
                     alt="Current administrator profile photo" class="rounded-circle object-fit-cover border"
                     style="width:96px;height:96px;">
                <div id="profile-photo-placeholder" class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-semibold"
                     style="display:none;width:96px;height:96px;font-size:24px;">
                    <?= e(implode('', array_map(static fn(string $part): string => strtoupper($part[0] ?? ''), array_slice(explode(' ', trim((string) $user['name'])), 0, 2)))) ?>
                </div>
            <?php else: ?>
                <img id="profile-photo-preview" alt="Profile photo preview" class="rounded-circle object-fit-cover border"
                     style="display:none;width:96px;height:96px;">
                <div id="profile-photo-placeholder" class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-semibold"
                     style="width:96px;height:96px;font-size:24px;">
                    <?= e(implode('', array_map(static fn(string $part): string => strtoupper($part[0] ?? ''), array_slice(explode(' ', trim((string) $user['name'])), 0, 2)))) ?>
                </div>
            <?php endif; ?>
            <div>
                <div class="fw-semibold"><?= e($user['name']) ?></div>
                <div class="text-muted small"><?= e($user['email']) ?></div>
                <div class="text-muted small"><?= e(humanize_enum($user['role'])) ?></div>
            </div>
        </div>
                <form method="post" class="mb-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_account">
            <div class="row g-3">
                <div class="col-md-6"><label for="profile-name" class="form-label">Name</label><input id="profile-name" name="name" class="form-control" value="<?= e($user['name']) ?>" required></div>
                <div class="col-md-6"><label for="profile-email" class="form-label">Email</label><input id="profile-email" type="email" name="email" class="form-control" value="<?= e($user['email']) ?>" required></div>
                <div class="col-12"><button type="submit" class="btn btn-outline-primary"><i class="bi bi-person-check"></i> Update Account Information</button></div>
            </div>
        </form>
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload_photo">
            <label for="profile-photo-input" class="form-label">Profile photo</label>
            <input id="profile-photo-input" type="file" name="profile_photo" class="form-control"
                   accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required>
            <div class="form-text mb-3">JPEG, PNG or WebP; maximum file size 2 MB. Preview the image before saving.</div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-upload"></i> Save Photo</button>
        </form>
        <?php if (!empty($user['profile_photo_path'])): ?>
            <form method="post" class="mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove_photo">
                <button type="submit" class="btn btn-outline-danger"
                        onclick="return confirm('Remove your profile photo?')">
                    <i class="bi bi-trash"></i> Remove Photo
                </button>
            </form>
        <?php endif; ?>
        <?php card_end(); ?>
    </div>
</div>
<script>
(function () {
    var input = document.getElementById('profile-photo-input');
    var preview = document.getElementById('profile-photo-preview');
    var placeholder = document.getElementById('profile-photo-placeholder');
    var objectUrl = null;
    if (!input || !preview) return;
    input.addEventListener('change', function () {
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        var file = input.files && input.files[0];
        if (!file) return;
        objectUrl = URL.createObjectURL(file);
        preview.src = objectUrl;
        preview.style.display = '';
        if (placeholder) placeholder.style.display = 'none';
    });
})();
</script>
<?php layout_footer(); ?>
