<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/layout.php';
start_session(); require_admin();
$redirect='/settings/sidebar-menu.php'; $structure=sidebar_menu_structure();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verify_csrf()) redirect_with_error($redirect,'Invalid session token.');
    $action=post('action','save'); $submitted=post('visible',[]); if (!is_array($submitted)) $submitted=[];
    try {
        if ($action==='restore') { db_transaction(function():void { db_execute('DELETE FROM sidebar_menu_visibility'); log_audit('UPDATE','sidebar_menu_visibility','all','Restored default sidebar visibility'); }); redirect_with_success($redirect,'Default sidebar visibility restored.'); }
        db_transaction(function() use($structure,$submitted):void {
            db_execute('DELETE FROM sidebar_menu_visibility WHERE menu_key = ?', ['settings.sidebar']);
            foreach($structure as $section){
                db_execute('INSERT INTO sidebar_menu_visibility (menu_key,parent_key,label,is_visible,updated_by_user_id) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE parent_key=VALUES(parent_key),label=VALUES(label),is_visible=VALUES(is_visible),updated_by_user_id=VALUES(updated_by_user_id)',[$section['key'],null,$section['label'],!empty($submitted[$section['key']])?1:0,current_user_id()]);
                foreach($section['items'] as $item) {
                    if (sidebar_menu_item_is_permanent($item['key'])) continue;
                    db_execute('INSERT INTO sidebar_menu_visibility (menu_key,parent_key,label,is_visible,updated_by_user_id) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE parent_key=VALUES(parent_key),label=VALUES(label),is_visible=VALUES(is_visible),updated_by_user_id=VALUES(updated_by_user_id)',[$item['key'],$section['key'],$item['label'],!empty($submitted[$item['key']])?1:0,current_user_id()]);
                }
            }
            log_audit('UPDATE','sidebar_menu_visibility','all','Updated sidebar menu visibility settings');
        });
        redirect_with_success($redirect,'Sidebar visibility settings saved.');
    } catch(Throwable $exception) { error_log('Sidebar visibility update failed: '.$exception->getMessage()); redirect_with_error($redirect,'Sidebar visibility could not be saved. Apply the database migration and try again.'); }
}
$visibility=sidebar_visibility_map();
layout_header('Sidebar Menu Management','Control which navigation groups and submenu pages are displayed');
breadcrumb([['label'=>'Settings','href'=>'/settings/users.php'],['label'=>'Sidebar Menu Management']]);
page_header('Sidebar Menu Management','Visibility only — routes, permissions and data remain unchanged.');
?>
<div class="alert alert-info d-flex gap-2 align-items-start"><i class="bi bi-info-circle-fill mt-1"></i><div>Group and page visibility are saved independently. A hidden group keeps its page selections, so showing it again restores its configured submenu. Hiding a menu item does not remove the module or grant/revoke access; direct URL access continues to use existing server-side permissions.</div></div>
<form method="post">
 <?= csrf_field() ?><input type="hidden" name="action" value="save">
 <div class="d-flex flex-wrap gap-2 mb-3"><button class="btn btn-primary" type="submit"><i class="bi bi-save"></i> Save Visibility</button><button class="btn btn-outline-secondary" type="submit" name="action" value="restore" onclick="return confirm('Restore all sidebar items to visible?')"><i class="bi bi-arrow-counterclockwise"></i> Restore Defaults</button></div>
 <div class="row g-3">
 <?php foreach($structure as $section): $sid='sidebar-'.preg_replace('/[^a-z0-9]+/i','-',$section['key']); ?>
  <div class="col-12 col-lg-6"><div class="card shadow-sm h-100"><div class="card-header bg-white d-flex align-items-center gap-2"><button class="btn btn-sm btn-link text-dark p-0" type="button" data-bs-toggle="collapse" data-bs-target="#<?=e($sid)?>" aria-expanded="true"><i class="bi bi-chevron-down"></i></button><div class="form-check form-switch flex-grow-1 mb-0"><input type="hidden" name="visible[<?=e($section['key'])?>]" value="0"><input class="form-check-input" type="checkbox" name="visible[<?=e($section['key'])?>]" value="1" id="<?=e($sid)?>-toggle" <?=($visibility[$section['key']]??true)?'checked':''?>><label class="form-check-label fw-semibold" for="<?=e($sid)?>-toggle"><?=e($section['label'])?></label></div><span class="badge text-bg-light border">Main group</span></div><div class="collapse show" id="<?=e($sid)?>"><div class="card-body pt-2">
   <?php foreach($section['items'] as $item): if(sidebar_menu_item_is_permanent($item['key'])) continue; $iid=$sid.'-'.preg_replace('/[^a-z0-9]+/i','-',$item['key']); ?><div class="d-flex align-items-center justify-content-between gap-2 py-2 border-bottom"><label class="mb-0" for="<?=e($iid)?>"><i class="bi bi-<?=e($item['icon'])?> text-muted me-2"></i><?=e($item['label'])?></label><div class="form-check form-switch mb-0"><input type="hidden" name="visible[<?=e($item['key'])?>]" value="0"><input class="form-check-input" type="checkbox" name="visible[<?=e($item['key'])?>]" value="1" id="<?=e($iid)?>" <?=($visibility[$item['key']]??true)?'checked':''?>></div></div><?php endforeach; ?>
  </div></div></div></div>
 <?php endforeach; ?>
 </div>
</form>
<?php layout_footer(); ?>
