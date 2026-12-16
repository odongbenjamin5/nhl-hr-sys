<?php
/**
 * Shared procedural reporting helpers.
 */

require_once __DIR__ . '/preferences.php';

function report_preference_parameters(): array
{
    return [
        'page', 'per_page', 'search', 'q', 'sort', 'direction', 'order', 'order_by',
        'department_id', 'department', 'position_id', 'job_grade_id', 'status',
        'employment_status', 'contract_type', 'period_id', 'payroll_period_id',
        'payment_status', 'start_date', 'end_date', 'from_date', 'to_date',
        'end_date_from', 'end_date_to', 'history_start', 'history_end',
        'method', 'kind', 'scope', 'mode', 'employee_id', 'leave_type_id',
        'allowance_type_id', 'deduction_type_id', 'type_id', 'category_id',
        'programme_id', 'outcome', 'review_status', 'award_status', 'branch',
        'late', 'absence', 'overtime', 'year', 'month', 'salary_page',
        'termination_type', 'movement_type', 'expiry', 'template_type',
        'history_search', 'tax_q', 'tax_rule_type', 'tax_rule_status', 'section',
        'paye_applicable', 'nssf_applicable', 'role', 'attendance_date', 'period_status',
        'salary_per_page', 'allowance_page', 'allowance_per_page', 'deduction_page',
        'deduction_per_page', 'advance_page', 'advance_per_page', 'payroll_page',
        'payroll_per_page', 'promotion_page', 'promotion_per_page', 'transfer_page',
        'transfer_per_page', 'termination_page', 'termination_per_page',
    ];
}

function report_page_parameter_pairs(): array
{
    return [
        'page' => 'per_page',
        'salary_page' => 'salary_per_page',
        'allowance_page' => 'allowance_per_page',
        'deduction_page' => 'deduction_per_page',
        'advance_page' => 'advance_per_page',
        'payroll_page' => 'payroll_per_page',
        'promotion_page' => 'promotion_per_page',
        'transfer_page' => 'transfer_per_page',
        'termination_page' => 'termination_per_page',
    ];
}

function report_preference_key(): string
{
    $scriptFile = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    $publicRoot = defined('PUBLIC_PATH') ? realpath(PUBLIC_PATH) : false;
    if ($scriptFile !== false && $publicRoot !== false
        && str_starts_with($scriptFile, $publicRoot . DIRECTORY_SEPARATOR)) {
        $route = str_replace(
            DIRECTORY_SEPARATOR,
            '/',
            substr($scriptFile, strlen($publicRoot) + 1)
        );
    } else {
        $route = ltrim(str_replace('\\', '/', (string) parse_url($_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH)), '/');
    }

    $route = preg_replace('/[^A-Za-z0-9._\/-]/', '', $route);
    return 'report.state.' . substr((string) $route, 0, 130);
}

function report_clear_preferences_href(array $extra = []): string
{
    $route = substr(report_preference_key(), strlen('report.state.'));
    $params = array_merge(['clear_preferences' => '1'], $extra);
    return app_url('/' . $route . '?' . http_build_query($params));
}

function report_preference_value(mixed $value): ?string
{
    if (!is_scalar($value) && $value !== null) return null;
    $value = trim((string) ($value ?? ''));
    return strlen($value) <= 200 ? $value : null;
}

function report_merge_preference_state(array $saved, array $incoming, bool $exportRequest = false): array
{
    $merged = array_merge($saved, $incoming);
    $pagePairs = report_page_parameter_pairs();
    $hasPage = (bool) array_intersect(array_keys($incoming), array_keys($pagePairs));

    if (!$hasPage && !$exportRequest) {
        foreach ($pagePairs as $pageParameter => $perPageParameter) {
            if (array_key_exists($pageParameter, $merged)
                || array_key_exists($perPageParameter, $incoming)
                || $pageParameter === 'page') {
                $merged[$pageParameter] = '1';
            }
        }
    }

    $filterSubmitted = !$exportRequest && array_diff(
        array_keys($incoming),
        array_merge(array_keys($pagePairs), array_values($pagePairs))
    );
    if ($filterSubmitted) {
        foreach (['late', 'absence', 'overtime'] as $checkbox) {
            if (!array_key_exists($checkbox, $incoming) && array_key_exists($checkbox, $saved)) {
                $merged[$checkbox] = '0';
            }
        }
    }

    return $merged;
}

function report_preferences_bootstrap(): void
{
    static $bootstrapped = false;
    if ($bootstrapped || !function_exists('current_user_id') || current_user_id() < 1
        || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $bootstrapped = true;

    $preferenceKey = report_preference_key();
    $saved = user_preference_get($preferenceKey, []);
    if (!is_array($saved)) $saved = [];

    if (isset($_GET['clear_preferences']) && (string) $_GET['clear_preferences'] === '1') {
        user_preference_delete($preferenceKey);
        unset($_GET['clear_preferences']);
        return;
    }

    $allowed = array_fill_keys(report_preference_parameters(), true);
    $incoming = [];
    foreach ($_GET as $parameter => $value) {
        if (!isset($allowed[$parameter])) continue;
        $safeValue = report_preference_value($value);
        if ($safeValue !== null) {
            $incoming[$parameter] = $safeValue;
        } else {
            unset($_GET[$parameter]);
        }
    }

    if (!$incoming) {
        foreach ($saved as $parameter => $value) {
            if (isset($allowed[$parameter])) $_GET[$parameter] = $value;
        }
        return;
    }

    $exportRequest = isset($_GET['format']) || isset($_GET['print']);
    $merged = report_merge_preference_state($saved, $incoming, $exportRequest);

    foreach ($merged as $parameter => $value) {
        if (isset($allowed[$parameter])) $_GET[$parameter] = $value;
    }

    if (!$exportRequest && $merged !== $saved) {
        user_preference_set($preferenceKey, $merged);
    }
}

function report_save_clamped_page(string $parameter, int $page): void
{
    if (!function_exists('current_user_id') || current_user_id() < 1) return;

    $key = report_preference_key();
    $saved = user_preference_get($key, []);
    if (!is_array($saved)) $saved = [];
    $pageValue = (string) $page;
    if (!array_key_exists($parameter, $_GET) && !array_key_exists($parameter, $saved)) return;
    $_GET[$parameter] = $pageValue;
    if (($saved[$parameter] ?? null) === $pageValue) return;
    $saved[$parameter] = $pageValue;
    user_preference_set($key, $saved);
}

function report_per_page(): int
{
    $value = trim((string) query('per_page', '25'));
    if ($value === 'all') return 0;
    return max(5, min(100, (int) $value));
}

function report_page(): int
{
    return max(1, (int) query('page', 1));
}

function report_page_state(int $totalRows): array
{
    $perPage = report_per_page();
    $page = report_page();
    if ($perPage === 0) {
        report_save_clamped_page('page', 1);
        return [
            'per_page' => 0,
            'page' => 1,
            'offset' => 0,
            'total_pages' => 1,
            'total_rows' => $totalRows,
        ];
    }

    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) $page = $totalPages;
    report_save_clamped_page('page', $page);
    return [
        'per_page' => $perPage,
        'page' => $page,
        'offset' => ($page - 1) * $perPage,
        'total_pages' => $totalPages,
        'total_rows' => $totalRows,
    ];
}

function report_page_state_named(
    int $totalRows,
    string $pageParameter = 'page',
    string $perPageParameter = 'per_page'
): array {
    $perPageValue = trim((string) query($perPageParameter, '25'));
    $perPage = $perPageValue === 'all' ? 0 : max(5, min(100, (int) $perPageValue));
    $page = max(1, (int) query($pageParameter, 1));
    if ($perPage === 0) {
        report_save_clamped_page($pageParameter, 1);
        return [
            'per_page' => 0,
            'page' => 1,
            'offset' => 0,
            'total_pages' => 1,
            'total_rows' => $totalRows,
        ];
    }
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($page > $totalPages) $page = $totalPages;
    report_save_clamped_page($pageParameter, $page);
    return [
        'per_page' => $perPage,
        'page' => $page,
        'offset' => ($page - 1) * $perPage,
        'total_pages' => $totalPages,
        'total_rows' => $totalRows,
    ];
}

function report_limit_sql(array $state, string $format = '', string $printScope = ''): string
{
    if ($format === 'csv' || $printScope === 'all' || (int) $state['per_page'] === 0) return '';
    return " LIMIT {$state['per_page']} OFFSET {$state['offset']}";
}

function report_query_string(array $extra = []): string
{
    $params = $_GET;
    unset($params['format'], $params['print'], $params['page']);
    foreach ($extra as $key => $value) {
        if ($value === '' || $value === null) unset($params[$key]);
        else $params[$key] = $value;
    }
    return http_build_query($params);
}

function report_export_href(string $format = 'csv', array $extra = []): string
{
    $params = $_GET;
    unset($params['page'], $params['per_page'], $params['print']);
    $params['format'] = $format;
    foreach ($extra as $key => $value) $params[$key] = $value;
    return '?' . http_build_query($params);
}

function report_print_href(string $scope = 'all', array $extra = []): string
{
    $params = $_GET;
    unset($params['format'], $params['page'], $params['per_page']);
    $params['print'] = $scope;
    foreach ($extra as $key => $value) $params[$key] = $value;
    return '?' . http_build_query($params);
}

function report_filters_active(array $labels): array
{
    $active = [];
    foreach ($labels as $parameter => $label) {
        $value = trim((string) query($parameter, ''));
        if ($value !== '') $active[$parameter] = $label . ': ' . $value;
    }
    return $active;
}

function render_report_pagination(array $state): void
{
    $totalRows = $state['total_rows'];
    $perPage = $state['per_page'];
    $page = $state['page'];
    $totalPages = $state['total_pages'];
    $start = $totalRows === 0 ? 0 : $state['offset'] + 1;
    $end = min($state['offset'] + $perPage, $totalRows);
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3 border-top bg-light small no-print">
        <div class="text-muted">
            <?= $perPage === 0
                ? 'Showing all ' . num($totalRows) . ' records'
                : 'Showing ' . num($start) . '–' . num($end) . ' of ' . num($totalRows) . ' records' ?>
        </div>
        <div class="d-flex align-items-center gap-2">
            <form method="get" class="d-flex align-items-center gap-2">
                <?php foreach ($_GET as $key => $value): ?>
                    <?php if (!in_array($key, ['per_page', 'page'], true)): ?>
                        <?php if (is_array($value)): ?>
                            <?php foreach ($value as $item): ?>
                                <input type="hidden" name="<?= e($key) ?>[]" value="<?= e((string) $item) ?>">
                            <?php endforeach; ?>
                        <?php else: ?>
                            <input type="hidden" name="<?= e($key) ?>" value="<?= e((string) $value) ?>">
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <label class="text-muted">Rows</label>
                <select name="per_page" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ([5, 10, 25, 50, 100] as $size): ?>
                        <option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?></option>
                    <?php endforeach; ?>
                    <option value="all" <?= $perPage === 0 ? 'selected' : '' ?>>All</option>
                </select>
            </form>
            <div class="btn-group btn-group-sm">
                <?php
                $base = report_query_string();
                $sep = $base === '' ? '?' : '?' . $base . '&';
                ?>
                <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= e($sep . 'page=1&per_page=' . $perPage) ?>">First</a>
                <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= e($sep . 'page=' . max(1, $page - 1) . '&per_page=' . $perPage) ?>">Previous</a>
                <span class="btn btn-light disabled"><?= $page ?> / <?= $totalPages ?></span>
                <a class="btn btn-outline-secondary <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= e($sep . 'page=' . min($totalPages, $page + 1) . '&per_page=' . $perPage) ?>">Next</a>
                <a class="btn btn-outline-secondary <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= e($sep . 'page=' . $totalPages . '&per_page=' . $perPage) ?>">Last</a>
            </div>
        </div>
    </div>
    <?php
}

function render_report_pagination_named(
    array $state,
    string $pageParameter = 'page',
    string $perPageParameter = 'per_page'
): void {
    $totalRows = $state['total_rows'];
    $perPage = $state['per_page'];
    $page = $state['page'];
    $totalPages = $state['total_pages'];
    $start = $totalRows === 0 ? 0 : $state['offset'] + 1;
    $end = min($state['offset'] + $perPage, $totalRows);
    $params = $_GET;
    unset($params[$pageParameter], $params[$perPageParameter]);
    $base = http_build_query($params);
    $prefix = $base === '' ? '?' : '?' . $base . '&';
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3 border-top bg-light small no-print">
        <div class="text-muted">
            <?= $perPage === 0
                ? 'Showing all ' . num($totalRows) . ' records'
                : 'Showing ' . num($start) . '–' . num($end) . ' of ' . num($totalRows) . ' records' ?>
        </div>
        <div class="d-flex align-items-center gap-2">
            <form method="get" class="d-flex align-items-center gap-2">
                <?php foreach ($_GET as $key => $value): ?>
                    <?php if (!in_array($key, [$pageParameter, $perPageParameter], true)): ?>
                        <?php if (is_array($value)): ?>
                            <?php foreach ($value as $item): ?>
                                <input type="hidden" name="<?= e($key) ?>[]" value="<?= e((string) $item) ?>">
                            <?php endforeach; ?>
                        <?php else: ?>
                            <input type="hidden" name="<?= e($key) ?>" value="<?= e((string) $value) ?>">
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                <label class="text-muted">Rows</label>
                <select name="<?= e($perPageParameter) ?>" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ([5,10,25,50,100] as $size): ?>
                        <option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?></option>
                    <?php endforeach; ?>
                    <option value="all" <?= $perPage === 0 ? 'selected' : '' ?>>All</option>
                </select>
            </form>
            <div class="btn-group btn-group-sm">
                <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= e($prefix . $pageParameter . '=1&' . $perPageParameter . '=' . ($perPage === 0 ? 'all' : $perPage)) ?>">First</a>
                <a class="btn btn-outline-secondary <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= e($prefix . $pageParameter . '=' . max(1, $page - 1) . '&' . $perPageParameter . '=' . ($perPage === 0 ? 'all' : $perPage)) ?>">Previous</a>
                <span class="btn btn-light disabled"><?= $page ?> / <?= $totalPages ?></span>
                <a class="btn btn-outline-secondary <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= e($prefix . $pageParameter . '=' . min($totalPages, $page + 1) . '&' . $perPageParameter . '=' . ($perPage === 0 ? 'all' : $perPage)) ?>">Next</a>
                <a class="btn btn-outline-secondary <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= e($prefix . $pageParameter . '=' . $totalPages . '&' . $perPageParameter . '=' . ($perPage === 0 ? 'all' : $perPage)) ?>">Last</a>
            </div>
        </div>
    </div>
    <?php
}

function render_report_header(string $title, array $filters = []): void
{
    $company = db_fetch_one("SELECT name, address, phone FROM company LIMIT 1");
    ?>
    <div class="report-print-header d-none d-print-block">
        <div class="report-company"><?= e($company['name'] ?? APP_NAME) ?></div>
        <?php if (!empty($company['address'])): ?>
            <div><?= e($company['address']) ?></div>
        <?php endif; ?>
        <h2><?= e($title) ?></h2>
        <div>Generated: <?= e(date('d M Y, H:i')) ?></div>
        <?php if ($filters): ?>
            <div><strong>Applied filters:</strong> <?= e(implode(' | ', $filters)) ?></div>
        <?php endif; ?>
    </div>
    <?php
}

function render_report_print_buttons(
    string $printAllHref,
    string $csvHref = '',
    bool $sensitive = false,
    string $exportLabel = 'Export CSV'
): void
{
    ?>
    <div class="d-flex gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer"></i> Print Current Page
        </button>
        <a href="<?= e($printAllHref) ?>" class="btn btn-outline-secondary btn-sm" target="_blank">
            <i class="bi bi-printer-fill"></i> Print All Filtered Results
        </a>
        <?php if ($csvHref !== ''): ?>
            <a href="<?= e($csvHref) ?>" class="btn btn-success btn-sm">
                <i class="bi bi-download"></i> <?= e($exportLabel) ?>
            </a>
        <?php endif; ?>
    </div>
    <?php
}

function render_report_auto_print(): void
{
    if (query('print', '') !== 'all') return;
    ?>
    <script>
        window.addEventListener('load', function () {
            window.setTimeout(function () { window.print(); }, 100);
        });
    </script>
    <?php
}
