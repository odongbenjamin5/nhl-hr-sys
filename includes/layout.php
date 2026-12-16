<?php
/**
 * Layout helpers - Bootstrap 5 sidebar + topbar + page wrapper.
 *
 * The sidebar is a Bootstrap-styled vertical nav. On mobile it collapses
 * into an offcanvas. The topbar is a Bootstrap navbar.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/components.php';
require_once __DIR__ . '/sidebar.php';
require_once __DIR__ . '/preferences.php';

/**
 * Get the current "active" nav key for highlighting.
 */
function current_nav_key(): string
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $script = str_replace('/public', '', $script);
    $query = $_SERVER['QUERY_STRING'] ?? '';
    return ltrim($script, '/') . ($query !== '' ? '?' . $query : '');
}

/**
 * Render a sidebar nav item with active state.
 */
function nav_item(string $url, string $label, string $icon = '', string $activePattern = ''): string
{
    $current = current_nav_key();
    $pattern = $activePattern ?: basename($url);
    $isActive = $pattern === 'index.php'
        ? $current === 'index.php' || str_starts_with($current, 'index.php?')
        : (str_contains($current, $pattern) || $current === ltrim($url, '/'));
    $cls = $isActive ? 'nav-link active fw-semibold' : 'nav-link';
    $iconHtml = $icon !== '' ? '<i class="bi bi-' . e($icon) . '"></i>' : '';
    return '<a href="' . e(app_url($url)) . '" class="' . $cls . '" title="' . e($label)
        . '" aria-label="' . e($label) . '">' . $iconHtml . '<span class="nav-label">' . e($label) . '</span></a>';
}

/**
 * Render a collapsible sidebar section toggle and submenu.
 */
function nav_section_title(string $title, string $id, array $activePatterns = []): string
{
    $current = current_nav_key();
    $isActive = false;
    foreach ($activePatterns as $pattern) {
        if ($pattern !== '' && str_contains($current, $pattern)) {
            $isActive = true;
            break;
        }
    }

    $menuId = 'nav-menu-' . $id;
    $toggleId = 'nav-toggle-' . $id;
    $expanded = $isActive ? 'true' : 'false';
    $menuClass = $isActive ? 'collapse show' : 'collapse';

    return '<div class="nav-section-title" id="' . e($toggleId) . '" title="' . e($title)
        . '" aria-label="' . e($title) . '"'
        . ' role="button" tabindex="0" data-bs-toggle="collapse" data-bs-target="#' . e($menuId)
        . '" aria-expanded="' . $expanded . '" aria-controls="' . e($menuId) . '">'
        . '<span class="nav-section-label">' . e($title) . '</span></div><div class="' . $menuClass . '" id="' . e($menuId) . '">';
}

/**
 * Close a collapsible sidebar section.
 */
function nav_section_end(): string
{
    return '</div>';
}

/**
 * Open the page layout: <html>, <head> (Bootstrap CSS), sidebar, topbar, page-content.
 */
function layout_header(string $pageTitle, string $pageSubtitle = ''): void
{
    $company = db_fetch_one("SELECT name, address, phone FROM company LIMIT 1");
    $companyName = $company ? $company['name'] : APP_SHORT_NAME;
    $user = current_user();
    $sidebarCollapsedPreference = user_preference_get('sidebar.collapsed');
    $GLOBALS['layout_sidebar_collapsed_preference'] = $sidebarCollapsedPreference;
    $initials = '';
    if ($user) {
        $parts = explode(' ', trim($user['name']));
        foreach ($parts as $p) {
            if ($p !== '') $initials .= strtoupper($p[0]);
            if (strlen($initials) >= 2) break;
        }
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> Ã¢â‚¬â€ <?= e($companyName) ?> HR</title>
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/vendor/bootstrap-icons/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/app.css">
</head>
<body>
<div class="connection-status" id="connection-status" role="status" aria-live="polite" hidden>
    <span id="connection-status-message"></span>
    <button type="button" class="btn btn-sm btn-light ms-2" id="connection-status-action" hidden></button>
</div>
<div class="app-loading-indicator" id="app-loading-indicator" role="status" aria-live="polite" hidden>
    <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
    <span>Loading…</span>
</div>
<div class="app-wrapper" id="app-wrapper">

    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <div class="sidebar-brand-copy">
                <span class="brand-name"><?= e($companyName) ?></span>
                <span class="brand-sub">HR &amp; Payroll</span>
            </div>
            <button type="button" class="btn btn-link sidebar-collapse-toggle" id="sidebar-collapse-toggle"
                    aria-label="Collapse sidebar" title="Collapse sidebar" aria-expanded="true" aria-controls="sidebar">
                <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </button>
            <button type="button" class="btn btn-link sidebar-mobile-close" id="sidebar-mobile-close"
                    aria-label="Close navigation menu" aria-controls="sidebar">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <nav class="sidebar-nav">
            <div class="nav-group">
                <?= nav_item('/index.php', 'Dashboard', 'speedometer2', 'index.php') ?>
            </div>
            <?php foreach (sidebar_menu_structure() as $section): ?>
                <?php
                $sectionVisible = sidebar_menu_is_visible($section['key']);
                $hasPermanentItem = $user && $user['role'] === 'HR_ADMIN'
                    && count(array_filter($section['items'], static fn(array $item): bool => sidebar_menu_item_is_permanent($item['key']))) > 0;
                if (!$sectionVisible && !$hasPermanentItem) continue;
                ?>
                <div class="nav-group">
                    <?= nav_section_title($section['label'], $section['key'], $section['patterns']) ?>
                    <?php foreach ($section['items'] as $item): ?>
                        <?php
                        $isPermanent = sidebar_menu_item_is_permanent($item['key']);
                        if ($isPermanent && (!$user || $user['role'] !== 'HR_ADMIN')) continue;
                        if (!$isPermanent && (!$sectionVisible || !sidebar_menu_is_visible($item['key']))) continue;
                        ?>
                        <?= nav_item($item['url'], $item['label'], $item['icon'], $item['pattern']) ?>
                    <?php endforeach; ?>
                    <?= nav_section_end() ?>
                </div>
            <?php endforeach; ?>
        </nav>
    </aside>
    <div class="sidebar-backdrop" id="sidebar-backdrop"></div>

    <!-- Main content -->
    <div class="main">
        <!-- Topbar -->
        <nav class="topbar navbar navbar-light bg-white border-bottom sticky-top py-0">
            <div class="d-flex align-items-center w-100" style="height:60px;">
                <button class="btn btn-link text-dark d-lg-none p-2 sidebar-toggle" type="button" id="sidebar-toggle"
                        aria-label="Open navigation menu" aria-controls="sidebar" aria-expanded="false">
                    <i class="bi bi-list fs-4"></i>
                </button>
                <div class="fw-semibold ms-2"><?= e($pageTitle) ?></div>
                <div class="ms-auto d-flex align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2 px-2 py-1 rounded-3 bg-light topbar-user">
                        <?php if ($user && $user['role'] === 'HR_ADMIN'): ?>
                            <div class="dropdown">
                            <button type="button" class="btn btn-link p-0 border-0 d-flex align-items-center text-decoration-none"
                                    id="hr-admin-profile-menu" data-bs-toggle="dropdown" aria-expanded="false"
                                    aria-label="Open HR Administrator menu">
                                <?php if (!empty($user['profile_photo_path'])): ?>
                                    <img src="<?= e(app_url('/settings/profile-photo.php')) ?>" alt=""
                                         class="rounded-circle object-fit-cover" style="width:30px;height:30px;"
                                         onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                                    <span class="rounded-circle bg-primary text-white align-items-center justify-content-center fw-semibold"
                                          style="display:none;width:30px;height:30px;font-size:12px;"><?= e($initials) ?></span>
                                <?php else: ?>
                                    <span class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-semibold"
                                          style="width:30px;height:30px;font-size:12px;"><?= e($initials) ?></span>
                                <?php endif; ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="hr-admin-profile-menu">
                                <li><a class="dropdown-item" href="<?= e(app_url('/settings/users.php')) ?>">
                                    <i class="bi bi-people-fill me-2" aria-hidden="true"></i>HR Administration
                                </a></li>
                                <li><a class="dropdown-item" href="<?= e(app_url('/settings/profile.php')) ?>">
                                    <i class="bi bi-person-circle me-2" aria-hidden="true"></i>My Profile
                                </a></li>
                            </ul>
                            </div>
                        <?php else: ?>
                            <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-semibold" style="width:30px;height:30px;font-size:12px;"><?= e($initials) ?></div>
                        <?php endif; ?>
                        <div class="lh-1 topbar-user-meta">
                            <div class="fw-semibold small">
                                <?php if ($user && $user['role'] === 'HR_ADMIN'): ?>
                                    <a class="text-decoration-none text-dark" href="<?= e(app_url('/settings/profile.php')) ?>"><?= e($user['name']) ?></a>
                                <?php else: ?>
                                    <?= e($user ? $user['name'] : '') ?>
                                <?php endif; ?>
                            </div>
                            <div class="text-muted" style="font-size:10px;text-transform:uppercase;letter-spacing:0.5px;"><?= e(humanize_enum($user ? $user['role'] : '')) ?></div>
                        </div>
                    </div>
                    <a href="<?= e(app_url('/actions/logout.php')) ?>" class="btn btn-outline-secondary btn-sm" aria-label="Log out" title="Log out">
                        <i class="bi bi-box-arrow-right"></i> <span class="d-none d-md-inline">Logout</span>
                    </a>
                </div>
            </div>
        </nav>

        <!-- Page content -->
        <main class="page-content">
            <?php if ($pageSubtitle): ?>
                <div class="text-muted small mb-3"><?= e($pageSubtitle) ?></div>
            <?php endif; ?>
            <?php render_flash(); ?>
    <?php
}

/**
 * Close the page layout.
 */
function layout_footer(): void
{
    $sidebarCollapsedPreference = $GLOBALS['layout_sidebar_collapsed_preference'] ?? null;
    ?>
        </main>
    </div>
</div>
<script src="<?= ASSETS_URL ?>/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script>
// Connection feedback and request loading state. Requests are never retried automatically.
(function() {
    var status = document.getElementById('connection-status');
    var message = document.getElementById('connection-status-message');
    var action = document.getElementById('connection-status-action');
    var loading = document.getElementById('app-loading-indicator');
    if (!status || !message || !action || !loading) return;
    var pendingRequests = 0;
    var loadingTimer = null;
    var statusTimer = null;

    function showStatus(text, actionLabel, actionHandler, success) {
        message.textContent = text;
        action.hidden = !actionLabel;
        action.textContent = actionLabel || '';
        action.onclick = actionHandler || null;
        status.classList.toggle('is-success', success === true);
        status.hidden = false;
        window.clearTimeout(statusTimer);
    }
    window.nhlShowAppStatus = function(text, success) {
        showStatus(text, '', null, success === true);
        statusTimer = window.setTimeout(function() { status.hidden = true; }, 4000);
    };

    function updateOfflineState() {
        if (!navigator.onLine) {
            showStatus('You are offline. Changes need a server connection; do not retry financial actions until their result is confirmed.');
            return;
        }
        showStatus('Connection restored. Refresh to load current records.', 'Refresh', function() {
            window.location.reload();
        });
        statusTimer = window.setTimeout(function() { status.hidden = true; }, 8000);
    }

    window.addEventListener('offline', updateOfflineState);
    window.addEventListener('online', updateOfflineState);
    if (!navigator.onLine) updateOfflineState();

    function showLoading() {
        window.clearTimeout(loadingTimer);
        loadingTimer = window.setTimeout(function() { loading.hidden = false; }, 150);
    }
    function hideLoading() {
        pendingRequests = Math.max(0, pendingRequests - 1);
        if (pendingRequests === 0) {
            window.clearTimeout(loadingTimer);
            loading.hidden = true;
        }
    }

    var originalFetch = window.fetch.bind(window);
    window.fetch = function() {
        pendingRequests++;
        showLoading();
        var input = arguments[0];
        var options = arguments[1] || {};
        var requestMethod = typeof Request !== 'undefined' && input instanceof Request ? input.method : '';
        var method = String(options.method || requestMethod || 'GET').toUpperCase();
        var controller = null;
        var timeout = null;
        if (method === 'GET' && !options.signal && typeof AbortController !== 'undefined') {
            controller = new AbortController();
            options = Object.assign({}, options, {signal: controller.signal});
            timeout = window.setTimeout(function() { controller.abort(); }, 30000);
        }
        return originalFetch(input, options).catch(function(error) {
            if (error instanceof TypeError) {
                showStatus(navigator.onLine
                    ? 'The request could not be completed. Check your connection and try again if the action is safe.'
                    : 'You are offline. The request was not automatically retried.',
                    navigator.onLine ? 'Refresh to check' : '',
                    navigator.onLine ? function() { window.location.reload(); } : null);
            } else if (error.name === 'AbortError') {
                showStatus('The report request took too long. Review your filters and retry the read-only request.',
                    'Retry page', function() { window.location.reload(); });
            }
            throw error;
        }).finally(function() {
            if (timeout !== null) window.clearTimeout(timeout);
            hideLoading();
        });
    };

    document.addEventListener('submit', function(event) {
        if (navigator.onLine) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        showStatus('You are offline. This form was not submitted; its entries remain on this page.');
    }, true);

    document.addEventListener('submit', function(event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.dataset.asyncForm === 'true') return;
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        form.setAttribute('aria-busy', 'true');
        showLoading();
        var submitter = event.submitter;
        if (submitter && submitter.tagName === 'BUTTON') {
            var spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm me-2';
            spinner.setAttribute('aria-hidden', 'true');
            spinner.setAttribute('data-submit-spinner', '');
            submitter.insertBefore(spinner, submitter.firstChild);
        }
    });

    window.addEventListener('pageshow', function() {
        document.querySelectorAll('form[data-submitting="true"]').forEach(function(form) {
            delete form.dataset.submitting;
            form.removeAttribute('aria-busy');
            form.querySelectorAll('[data-submit-spinner]').forEach(function(spinner) {
                spinner.remove();
            });
        });
    });

    document.addEventListener('click', function(event) {
        var link = event.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download')
            || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey
            || event.shiftKey || event.altKey) return;
        var target = new URL(link.href, window.location.href);
        if (target.origin !== window.location.origin || target.href === window.location.href
            || target.hash && target.pathname === window.location.pathname
                && target.search === window.location.search) return;
        showLoading();
    });
})();
// Mobile navigation drawer
(function() {
    var sidebar = document.getElementById('sidebar');
    var backdrop = document.getElementById('sidebar-backdrop');
    var toggle = document.getElementById('sidebar-toggle');
    var closeButton = document.getElementById('sidebar-mobile-close');
    var toggleIcon = toggle && toggle.querySelector('i');
    if (!sidebar || !backdrop || !toggle || !closeButton) return;
    var scrollTop = 0;

    function open() {
        if (sidebar.classList.contains('show')) return;
        scrollTop = window.scrollY || document.documentElement.scrollTop;
        sidebar.classList.add('show');
        backdrop.classList.add('show');
        document.body.style.top = '-' + scrollTop + 'px';
        document.body.classList.add('sidebar-open');
        toggle.setAttribute('aria-expanded', 'true');
        toggle.setAttribute('aria-label', 'Close navigation menu');
        if (toggleIcon) {
            toggleIcon.classList.remove('bi-list');
            toggleIcon.classList.add('bi-x-lg');
        }
        requestAnimationFrame(function() {
            var firstItem = sidebar.querySelector('.sidebar-nav a[href], .sidebar-nav [data-bs-toggle="collapse"]');
            if (firstItem) firstItem.focus();
        });
    }

    function close(restoreFocus) {
        if (!sidebar.classList.contains('show')) return;
        sidebar.classList.remove('show');
        backdrop.classList.remove('show');
        document.body.classList.remove('sidebar-open');
        document.body.style.top = '';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', 'Open navigation menu');
        if (toggleIcon) {
            toggleIcon.classList.remove('bi-x-lg');
            toggleIcon.classList.add('bi-list');
        }
        window.scrollTo(0, scrollTop);
        if (restoreFocus) toggle.focus();
    }

    toggle.addEventListener('click', function() {
        if (sidebar.classList.contains('show')) close(false);
        else open();
    });
    closeButton.addEventListener('click', function() { close(true); });
    backdrop.addEventListener('click', function() { close(true); });
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape' && sidebar.classList.contains('show')) close(true);
    });
    sidebar.querySelectorAll('a[href]').forEach(function(link) {
        link.addEventListener('click', function() { close(false); });
    });
    window.addEventListener('resize', function() {
        if (window.innerWidth >= 992) close(false);
    });
})();
// Keep the desktop rail preference independent from mobile drawer and menu visibility.
(function() {
    var wrapper = document.getElementById('app-wrapper');
    var sidebar = document.getElementById('sidebar');
    var toggle = document.getElementById('sidebar-collapse-toggle');
    if (!wrapper || !sidebar || !toggle) return;
    var storageKey = 'nhlHrSidebarCollapsed:<?= (int) current_user_id() ?>';
    var serverPreference = <?= is_bool($sidebarCollapsedPreference) ? json_encode($sidebarCollapsedPreference) : 'null' ?>;
    var collapsed = serverPreference === true;
    try {
        if (serverPreference === null) {
            var userPreference = localStorage.getItem(storageKey);
            var legacyPreference = localStorage.getItem('nhlHrSidebarCollapsed');
            collapsed = userPreference === null
                ? legacyPreference === 'true'
                : userPreference === 'true';
        }
    } catch (e) {
        console.warn('Unable to read the sidebar display preference.', e);
    }

    function desktopViewport() {
        return window.innerWidth > 991.98;
    }
    function applyPreference() {
        var isCollapsed = desktopViewport() && collapsed;
        wrapper.classList.toggle('sidebar-collapsed', isCollapsed);
        toggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
        toggle.setAttribute('aria-label', isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
        toggle.setAttribute('title', isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
        var toggleIcon = toggle.querySelector('i');
        if (toggleIcon) {
            toggleIcon.classList.toggle('bi-chevron-left', !isCollapsed);
            toggleIcon.classList.toggle('bi-chevron-right', isCollapsed);
        }
    }
    function setCollapsed(value) {
        if (!desktopViewport()) return;
        collapsed = value;
        try {
            localStorage.setItem(storageKey, collapsed ? 'true' : 'false');
        } catch (e) {
            console.warn('Unable to save the sidebar display preference.', e);
        }
        applyPreference();
        var body = new URLSearchParams();
        body.set('csrf_token', '<?= e(csrf_token()) ?>');
        body.set('key', 'sidebar.collapsed');
        body.set('value', collapsed ? 'true' : 'false');
        fetch('<?= e(app_url('/actions/preferences.php')) ?>', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
            body: body.toString(),
            keepalive: true
        }).then(function(response) {
            return response.json().then(function(result) {
                if (!response.ok || !result.success) throw new Error('Sidebar preference could not be saved.');
            });
        }).catch(function(error) {
            if (window.nhlShowAppStatus) window.nhlShowAppStatus('Sidebar preference could not be saved to your account.', false);
            console.error('Unable to synchronize the sidebar preference.', error);
        });
        toggle.focus();
    }
    toggle.addEventListener('click', function() { setCollapsed(!collapsed); });
    window.addEventListener('resize', applyPreference);
    applyPreference();

    function positionFlyout(menu) {
        if (!wrapper.classList.contains('sidebar-collapsed') || !menu.id) return;
        var toggleElement = Array.from(sidebar.querySelectorAll('[data-bs-target]'))
            .find(function(candidate) { return candidate.getAttribute('data-bs-target') === '#' + menu.id; });
        if (!toggleElement) return;
        var top = toggleElement.getBoundingClientRect().top;
        menu.style.setProperty('--sidebar-flyout-top', Math.max(8, Math.min(top, window.innerHeight - 48)) + 'px');
    }
    sidebar.addEventListener('shown.bs.collapse', function(event) {
        if (event.target.classList.contains('collapse')) positionFlyout(event.target);
    });
    sidebar.querySelectorAll('.collapse.show').forEach(positionFlyout);
})();
// Preserve the sidebar viewport and expanded menu state across full-page navigation.
(function() {
    var sidebar = document.getElementById('sidebar');
    if (!sidebar) return;
    var storageKey = 'nhlHrSidebarState';

    function saveState() {
        var expanded = [];
        sidebar.querySelectorAll('.collapse.show').forEach(function(menu) {
            if (menu.id) expanded.push(menu.id);
        });
        sidebar.querySelectorAll('[aria-expanded="true"]').forEach(function(toggle) {
            if (toggle.id) expanded.push('toggle:' + toggle.id);
        });
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({
                scrollTop: sidebar.scrollTop,
                expanded: expanded
            }));
        } catch (e) {
            console.warn('Unable to preserve sidebar navigation state.', e);
        }
    }

    function restoreState() {
        var state;
        try {
            state = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
        } catch (e) {
            console.warn('Unable to restore sidebar navigation state.', e);
            return;
        }
        if (!state) return;
        (state.expanded || []).forEach(function(value) {
            if (value.indexOf('toggle:') === 0) {
                var toggle = document.getElementById(value.substring(7));
                if (toggle) toggle.setAttribute('aria-expanded', 'true');
            } else {
                var menu = document.getElementById(value);
                if (menu) menu.classList.add('show');
            }
        });
        sidebar.scrollTop = Number(state.scrollTop) || 0;
    }

    sidebar.addEventListener('scroll', saveState, { passive: true });
    sidebar.addEventListener('shown.bs.collapse', saveState);
    sidebar.addEventListener('hidden.bs.collapse', saveState);
    sidebar.addEventListener('keydown', function(event) {
        var toggle = event.target.closest('[data-bs-toggle="collapse"]');
        if (!toggle || (event.key !== 'Enter' && event.key !== ' ')) return;
        event.preventDefault();
        toggle.click();
    });
    sidebar.querySelectorAll('a[href]').forEach(function(link) {
        link.addEventListener('click', saveState);
    });
    window.addEventListener('beforeunload', saveState);
    window.addEventListener('pageshow', function() {
        requestAnimationFrame(function() {
            requestAnimationFrame(restoreState);
        });
    });
})();
// Auto-dismiss toasts after 5 seconds
setTimeout(function() {
    document.querySelectorAll('.toast.show').forEach(function(t) {
        var toast = bootstrap.Toast.getInstance(t);
        if (toast) toast.hide();
    });
}, 5000);
// Money inputs: format with thousands separators while typing (keeps caret)
function formatMoneyValue(raw) {
    var digits = raw.replace(/[^0-9]/g, '');
    if (!digits) return '';
    return digits.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}
document.addEventListener('input', function(ev) {
    var el = ev.target;
    if (!el.classList || !el.classList.contains('money-input')) return;
    var caret = el.selectionStart || 0;
    var digitsBefore = el.value.slice(0, caret).replace(/[^0-9]/g, '').length;
    var formatted = formatMoneyValue(el.value);
    if (formatted === el.value) return;
    el.value = formatted;
    var seen = 0, newPos = el.value.length;
    for (var i = 0; i < el.value.length; i++) {
        if (el.value[i] !== ',') seen++;
        if (seen >= digitsBefore) { newPos = i + 1; break; }
    }
    try { el.setSelectionRange(newPos, newPos); } catch (e) {}
});
document.addEventListener('change', function(ev) {
    var el = ev.target;
    if (!el.classList || !el.classList.contains('money-input')) return;
    if (el.value.trim() === '') return;
    el.value = formatMoneyValue(el.value);
});
</script>
</body>
</html>
    <?php
}
