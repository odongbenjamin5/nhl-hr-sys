<?php
/**
 * Reusable Bootstrap 5 component helpers.
 *
 * Procedural functions that emit Bootstrap 5 markup. Every view page calls
 * these instead of writing raw HTML, so the UI stays consistent and any
 * styling change only needs to happen here.
 *
 * The backend (config, database, auth, audit, payroll) is unchanged —
 * these helpers only affect presentation.
 */

require_once __DIR__ . '/functions.php';

// ---------------------------------------------------------------------
// Badges
// ---------------------------------------------------------------------

/**
 * Bootstrap badge.
 */
function badge(string $text, string $color = 'secondary'): string
{
    return '<span class="badge text-bg-' . e($color) . '">' . e($text) . '</span>';
}

/**
 * Employee status badge (color-mapped).
 */
function status_badge(string $status): string
{
    $map = [
        'ACTIVE'     => 'success',
        'PROBATION'  => 'info',
        'ON_LEAVE'   => 'warning',
        'SUSPENDED'  => 'warning',
        'RESIGNED'   => 'secondary',
        'TERMINATED' => 'danger',
        'RETIRED'    => 'secondary',
    ];
    return badge(humanize_enum($status), $map[$status] ?? 'secondary');
}

/**
 * Payroll period status badge.
 */
function payroll_status_badge(string $status): string
{
    $map = [
        'DRAFT'    => 'secondary',
        'PREPARED' => 'info',
        'APPROVED' => 'warning',
        'PAID'     => 'success',
        'CLOSED'   => 'secondary',
        'CANCELLED' => 'danger',
    ];
    return badge(humanize_enum($status), $map[$status] ?? 'secondary');
}

// ---------------------------------------------------------------------
// Buttons
// ---------------------------------------------------------------------

/**
 * Bootstrap anchor button.
 */
function btn(string $text, string $href = '', string $color = 'primary', string $size = '', string $icon = ''): string
{
    $cls = 'btn btn-' . $color;
    if ($size) $cls .= ' btn-' . $size;
    $iconHtml = $icon !== '' ? '<i class="bi bi-' . e($icon) . '"></i> ' : '';
    if ($href === '') {
        return '<button type="button" class="' . $cls . '">' . $iconHtml . e($text) . '</button>';
    }
    return '<a href="' . e(app_url($href)) . '" class="' . $cls . '">' . $iconHtml . e($text) . '</a>';
}

/**
 * Bootstrap submit button.
 */
function btn_submit(string $text, string $color = 'primary', string $size = '', string $icon = ''): string
{
    $cls = 'btn btn-' . $color;
    if ($size) $cls .= ' btn-' . $size;
    $iconHtml = $icon !== '' ? '<i class="bi bi-' . e($icon) . '"></i> ' : '';
    return '<button type="submit" class="' . $cls . '">' . $iconHtml . e($text) . '</button>';
}

// ---------------------------------------------------------------------
// Cards
// ---------------------------------------------------------------------

/**
 * Open a Bootstrap card with optional header (title + actions).
 */
function card_start(string $title = '', string $actionsHtml = '', bool $bodyNoPad = false): void
{
    echo '<div class="card shadow-sm mb-4">';
    if ($title !== '') {
        echo '<div class="card-header d-flex align-items-center justify-content-between bg-white py-3">';
        echo '<h6 class="mb-0 fw-semibold">' . $title . '</h6>';
        if ($actionsHtml !== '') echo '<div class="btn-group btn-group-sm">' . $actionsHtml . '</div>';
        echo '</div>';
    }
    echo '<div class="card-body' . ($bodyNoPad ? ' p-0' : '') . '">';
}

/**
 * Close a Bootstrap card.
 */
function card_end(): void
{
    echo '</div></div>';
}

// ---------------------------------------------------------------------
// Stat cards (dashboard KPIs)
// ---------------------------------------------------------------------

/**
 * Render a KPI stat card.
 *
 * Responsive: the value (often a big money amount like "57,050,000 UGX")
 * uses a fluid font size and may wrap instead of overflowing the card.
 */
function stat_card(string $label, string $value, string $icon = 'speedometer2', string $color = 'primary', string $sub = ''): void
{
    echo '<div class="card border-0 shadow-sm h-100 stat-card-fluid">';
    echo '<div class="card-body d-flex align-items-center">';
    echo '<div class="flex-shrink-0 me-3">';
    echo '<div class="rounded-3 d-flex align-items-center justify-content-center bg-' . e($color) . '-subtle text-' . e($color) . '" style="width:44px;height:44px;">';
    echo '<i class="bi bi-' . e($icon) . ' fs-4"></i>';
    echo '</div>';
    echo '</div>';
    echo '<div class="flex-grow-1 min-w-0 overflow-hidden">';
    echo '<div class="text-uppercase small text-muted fw-semibold stat-label" style="letter-spacing:0.5px;">' . e($label) . '</div>';
    echo '<div class="fw-bold lh-sm stat-value">' . $value . '</div>';
    if ($sub !== '') echo '<div class="small text-muted mt-1 stat-sub">' . $sub . '</div>';
    echo '</div>';
    echo '</div></div>';
}

/**
 * Badge that emphasises a grade movement: PROMOTION (up, green),
 * DEMOTION (down, red) or LATERAL (neutral).
 */
function movement_badge(string $movementType, bool $large = false): string
{
    $map = [
        'PROMOTION' => ['success', 'arrow-up-circle-fill', 'Promotion'],
        'DEMOTION'  => ['danger', 'arrow-down-circle-fill', 'Demotion'],
        'LATERAL'   => ['secondary', 'arrow-right-circle', 'Lateral'],
    ];
    [$color, $icon, $label] = $map[$movementType] ?? $map['LATERAL'];
    $cls = 'badge text-bg-' . $color . ($large ? ' fs-6 py-2 px-3' : '');
    return '<span class="' . $cls . '"><i class="bi bi-' . $icon . '"></i> ' . $label . '</span>';
}

// ---------------------------------------------------------------------
// Page header + breadcrumbs
// ---------------------------------------------------------------------

/**
 * Page header with title, subtitle, and action buttons.
 */
function page_header(string $title, string $subtitle = '', string $actionsHtml = ''): void
{
    echo '<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">';
    echo '<div>';
    echo '<h4 class="mb-1 fw-bold">' . e($title) . '</h4>';
    if ($subtitle !== '') echo '<p class="text-muted mb-0 small">' . e($subtitle) . '</p>';
    echo '</div>';
    if ($actionsHtml !== '') echo '<div class="btn-group">' . $actionsHtml . '</div>';
    echo '</div>';
}

/**
 * Bootstrap breadcrumb.
 */
function breadcrumb(array $items): void
{
    echo '<nav aria-label="breadcrumb" class="mb-2">';
    echo '<ol class="breadcrumb small mb-0">';
    $last = count($items) - 1;
    foreach ($items as $i => $item) {
        if ($i === $last) {
            echo '<li class="breadcrumb-item active" aria-current="page">' . e($item['label']) . '</li>';
        } else {
            echo '<li class="breadcrumb-item"><a href="' . e($item['href']) . '" class="text-decoration-none">' . e($item['label']) . '</a></li>';
        }
    }
    echo '</ol></nav>';
}

// ---------------------------------------------------------------------
// Tables
// ---------------------------------------------------------------------

/**
 * Open a Bootstrap table wrapper (responsive).
 */
function table_start(array $headers, bool $hover = true, string $tableClass = ''): void
{
    echo '<div class="table-responsive">';
    echo '<table class="table table-sm align-middle' . ($hover ? ' table-hover' : '') . ' mb-0'
        . ($tableClass !== '' ? ' ' . e($tableClass) : '') . '">';
    echo '<thead class="table-light"><tr>';
    foreach ($headers as $h) {
        if (is_array($h) && isset($h['class'])) {
            echo '<th class="' . e($h['class']) . '">' . e($h['label']) . '</th>';
        } else {
            echo '<th>' . e($h) . '</th>';
        }
    }
    echo '</tr></thead><tbody>';
}

/**
 * Close a Bootstrap table.
 */
function table_end(string $footerHtml = ''): void
{
    echo '</tbody>';
    if ($footerHtml !== '') {
        echo '<tfoot>' . $footerHtml . '</tfoot>';
    }
    echo '</table></div>';
}

// ---------------------------------------------------------------------
// Forms
// ---------------------------------------------------------------------

/**
 * Render a Bootstrap form group (label + field).
 *
 * $inputHtml is the raw HTML for the input/select/textarea.
 */
function form_group(string $label, string $inputHtml, bool $required = false, string $hint = '', string $error = ''): void
{
    echo '<div class="mb-3">';
    if ($label !== '') {
        echo '<label class="form-label small fw-semibold">' . e($label);
        if ($required) echo ' <span class="text-danger">*</span>';
        echo '</label>';
    }
    echo $inputHtml;
    if ($hint !== '') echo '<div class="form-text">' . e($hint) . '</div>';
    if ($error !== '') echo '<div class="invalid-feedback d-block">' . e($error) . '</div>';
    echo '</div>';
}

/**
 * Standard text input.
 */
function form_input(string $name, ?string $value = '', string $type = 'text', bool $required = false, string $placeholder = '', string $extra = ''): string
{
    $req = $required ? ' required' : '';
    $ph = $placeholder !== '' ? ' placeholder="' . e($placeholder) . '"' : '';
    $ro = '';
    if (stripos($extra, 'readonly') !== false) $ro = ' readonly';
    return '<input type="' . e($type) . '" class="form-control" name="' . e($name) . '" value="' . e($value) . '"' . $ph . $req . $ro . ' ' . $extra . '>';
}

/**
 * Standard select. $options is [['value'=>..,'label'=>..,'selected'=>bool], ...] or ['value'=>'label'].
 */
function form_select(string $name, array $options, string $placeholder = ''): string
{
    $html = '<select class="form-select" name="' . e($name) . '">';
    if ($placeholder !== '') $html .= '<option value="">' . e($placeholder) . '</option>';
    foreach ($options as $key => $opt) {
        if (is_array($opt)) {
            $sel = !empty($opt['selected']) ? ' selected' : '';
            $val = e($opt['value'] ?? '');
            $lbl = e($opt['label'] ?? '');
            $extra = $opt['data'] ?? '';
            $html .= '<option value="' . $val . '"' . $sel . ' ' . $extra . '>' . $lbl . '</option>';
        } else {
            $html .= '<option value="' . e($key) . '">' . e($opt) . '</option>';
        }
    }
    $html .= '</select>';
    return $html;
}

/**
 * Textarea.
 */
function form_textarea(string $name, ?string $value = '', string $placeholder = ''): string
{
    $ph = $placeholder !== '' ? ' placeholder="' . e($placeholder) . '"' : '';
    return '<textarea class="form-control" name="' . e($name) . '" rows="3"' . $ph . '>' . e($value) . '</textarea>';
}

/**
 * Money input with live thousands separators while typing ("1,500,000").
 * Use for every UGX amount. Backend uses parse_money() which strips commas.
 */
function form_money_input(string $name, ?string $value = '', bool $required = false, string $placeholder = 'e.g. 1,500,000', string $extra = ''): string
{
    $req = $required ? ' required' : '';
    $ph = $placeholder !== '' ? ' placeholder="' . e($placeholder) . '"' : '';
    return '<input type="text" inputmode="numeric" autocomplete="off" class="form-control money-input" name="' . e($name) . '" value="' . e($value) . '"' . $ph . $req . ' ' . $extra . '>';
}

/**
 * Open a form section card with a title (use card_end() to close).
 */
function form_section(string $title, string $bodyHtml = ''): void
{
    echo '<div class="card shadow-sm mb-3">';
    echo '<div class="card-header bg-white py-2"><h6 class="mb-0 small fw-bold text-primary">' . e($title) . '</h6></div>';
    echo '<div class="card-body">';
    if ($bodyHtml !== '') echo $bodyHtml;
}

/**
 * Close a form section (alias for card_end).
 */
function form_section_end(): void
{
    card_end();
}

// ---------------------------------------------------------------------
// Alerts / Flash
// ---------------------------------------------------------------------

/**
 * Render flash messages as Bootstrap alerts.
 */
function render_flash(): void
{
    $flash = get_flash();
    if (!$flash) return;
    $map = ['success' => 'success', 'error' => 'danger', 'warning' => 'warning', 'info' => 'info'];
    echo '<div class="toast-container p-3" style="position:fixed;top:70px;right:20px;z-index:9999;">';
    foreach ($flash as $f) {
        $color = $map[$f['type']] ?? 'info';
        echo '<div class="toast show align-items-center text-bg-' . $color . ' border-0" role="alert">';
        echo '<div class="d-flex">';
        echo '<div class="toast-body">' . e($f['message']) . '</div>';
        echo '<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>';
        echo '</div></div>';
    }
    echo '</div>';
}

// ---------------------------------------------------------------------
// Empty state
// ---------------------------------------------------------------------

/**
 * Render an empty state inside a card body.
 */
function empty_state(string $title, string $subtitle = '', string $icon = 'inbox'): void
{
    echo '<div class="text-center py-5 text-muted">';
    echo '<i class="bi bi-' . e($icon) . '" style="font-size:3rem;opacity:0.4;"></i>';
    echo '<div class="mt-2 fw-semibold text-dark">' . e($title) . '</div>';
    if ($subtitle !== '') echo '<div class="small">' . e($subtitle) . '</div>';
    echo '</div>';
}

// ---------------------------------------------------------------------
// Employee photo / avatar
// ---------------------------------------------------------------------

/**
 * Small employee photo (for tables).
 */
function emp_photo(?string $photoPath, string $initials): string
{
    if ($photoPath) {
        return '<img src="' . e(private_file_url($photoPath)) . '" class="rounded-circle" style="width:34px;height:34px;object-fit:cover;" alt="">';
    }
    return '<div class="rounded-circle d-inline-flex align-items-center justify-content-center bg-primary text-white fw-semibold" style="width:34px;height:34px;font-size:12px;">' . e($initials) . '</div>';
}

/**
 * Small employee photo (for tables).
 * Alias for emp_photo() — kept for backward compatibility with older pages.
 */
function employee_photo_small(?string $photoPath, string $initials): string
{
    return emp_photo($photoPath, $initials);
}

/**
 * Large employee photo (for profile header).
 */
function emp_photo_lg(?string $photoPath, string $initials): string
{
    if ($photoPath) {
        return '<img src="' . e(private_file_url($photoPath)) . '" class="rounded-3" style="width:130px;height:130px;object-fit:cover;" alt="">';
    }
    return '<div class="rounded-3 d-flex align-items-center justify-content-center bg-primary text-white fw-bold" style="width:130px;height:130px;font-size:36px;">' . e($initials) . '</div>';
}

// ---------------------------------------------------------------------
// Detail list (key-value pairs)
// ---------------------------------------------------------------------

/**
 * Render a grid of detail items.
 */
function detail_list(array $items): void
{
    echo '<div class="row g-3">';
    foreach ($items as $item) {
        echo '<div class="col-sm-6 col-lg-4">';
        echo '<div class="small text-uppercase text-muted fw-semibold" style="letter-spacing:0.5px;">' . e($item['label']) . '</div>';
        echo '<div class="fw-medium">' . ($item['html'] ?? e($item['value'])) . '</div>';
        echo '</div>';
    }
    echo '</div>';
}

// ---------------------------------------------------------------------
// Filters bar
// ---------------------------------------------------------------------

/**
 * Open a filters bar form.
 */
function filters_start(string $method = 'get'): void
{
    echo '<form method="' . e($method) . '" class="card card-body shadow-sm mb-3">';
    echo '<div class="row g-2 align-items-end">';
}

/**
 * Close a filters bar.
 */
function filters_end(string $buttonsHtml = ''): void
{
    echo '<div class="col-auto">';
    echo $buttonsHtml;
    echo '</div></div></form>';
}

/**
 * A filter field (label + control).
 */
function filter_field(string $label, string $inputHtml): void
{
    echo '<div class="col-auto"><div class="mb-0">';
    echo '<label class="form-label small text-muted mb-1">' . e($label) . '</label>';
    echo $inputHtml;
    echo '</div></div>';
}
