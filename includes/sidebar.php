<?php
function sidebar_menu_structure(): array
{
    return [
        ['key'=>'employees','label'=>'Employees','patterns'=>['employees/'],'items'=>[['key'=>'employees.all','url'=>'/employees/index.php','label'=>'All Employees','icon'=>'people-fill','pattern'=>'employees/index'],['key'=>'employees.create','url'=>'/employees/create.php','label'=>'Add Employee','icon'=>'person-plus-fill','pattern'=>'employees/create'],['key'=>'employees.bulk','url'=>'/employees/bulk-import.php','label'=>'Bulk Import','icon'=>'cloud-upload-fill','pattern'=>'employees/bulk-import']]],
        ['key'=>'organization','label'=>'Organization','patterns'=>['organization/'],'items'=>[
            ['key'=>'organization.departments','url'=>'/organization/departments.php','label'=>'Departments','icon'=>'diagram-3-fill','pattern'=>'departments'],
            ['key'=>'organization.positions','url'=>'/organization/positions.php','label'=>'Positions','icon'=>'briefcase-fill','pattern'=>'positions'],
            ['key'=>'organization.job-grades','url'=>'/organization/job-grades.php','label'=>'Job Grades','icon'=>'list-stars','pattern'=>'job-grades'],['key'=>'organization.reassign','url'=>'/organization/reassign.php','label'=>'Reassign Employees','icon'=>'arrow-left-right','pattern'=>'organization/reassign'],['key'=>'organization.reassign-grade','url'=>'/organization/reassign-grade.php','label'=>'Reassign Job Grades','icon'=>'list-stars','pattern'=>'organization/reassign-grade'],
        ]],
        ['key'=>'attendance','label'=>'Attendance','patterns'=>['attendance/'],'items'=>[['key'=>'attendance.dashboard','url'=>'/attendance/index.php','label'=>'Attendance Dashboard','icon'=>'calendar-check-fill','pattern'=>'attendance/index'],['key'=>'attendance.record','url'=>'/attendance/record.php','label'=>'Record Attendance','icon'=>'clock-fill','pattern'=>'attendance/record'],['key'=>'attendance.import','url'=>'/attendance/excel.php?mode=import','label'=>'Excel Import','icon'=>'file-earmark-arrow-up-fill','pattern'=>'attendance/excel.php?mode=import'],['key'=>'attendance.export','url'=>'/attendance/excel.php?mode=export','label'=>'Excel Export','icon'=>'file-earmark-arrow-down-fill','pattern'=>'attendance/excel.php?mode=export'],['key'=>'attendance.reports','url'=>'/attendance/reports.php','label'=>'Attendance Reports','icon'=>'file-bar-graph-fill','pattern'=>'attendance/reports'],['key'=>'attendance.history','url'=>'/attendance/import-history.php','label'=>'Import History','icon'=>'clock-history','pattern'=>'attendance/import-history'],['key'=>'attendance.corrections','url'=>'/attendance/corrections.php','label'=>'Attendance Corrections','icon'=>'pencil-square','pattern'=>'attendance/corrections']]],
        ['key'=>'hr-management','label'=>'HR Management','patterns'=>['leave/','disciplinary/','training/','documents/'],'items'=>[['key'=>'hr-management.leave','url'=>'/leave/index.php','label'=>'Leave Management','icon'=>'calendar2-check-fill','pattern'=>'leave'],['key'=>'hr-management.disciplinary','url'=>'/disciplinary/index.php','label'=>'Disciplinary Management','icon'=>'shield-exclamation','pattern'=>'disciplinary'],['key'=>'hr-management.training','url'=>'/training/index.php','label'=>'Employee Training','icon'=>'mortarboard-fill','pattern'=>'training'],['key'=>'hr-management.documents','url'=>'/documents/index.php','label'=>'Employee Documents','icon'=>'folder2-open','pattern'=>'documents']]],
        ['key'=>'salary-management','label'=>'Salary Management','patterns'=>['salary/'],'items'=>[['key'=>'salary-management.structures','url'=>'/salary/structures.php','label'=>'Salary Structures','icon'=>'currency-exchange','pattern'=>'salary/structures'],['key'=>'salary-management.adjustments','url'=>'/salary/adjustments.php','label'=>'Salary Adjustments','icon'=>'graph-up-arrow','pattern'=>'salary/adjustments']]],
        ['key'=>'allowances','label'=>'Allowances','patterns'=>['allowances/'],'items'=>[['key'=>'allowances.types','url'=>'/allowances/types.php','label'=>'Allowance Types','icon'=>'plus-circle-fill','pattern'=>'allowances/types'],['key'=>'allowances.employee','url'=>'/allowances/employee-allowances.php','label'=>'Employee Allowances','icon'=>'cash-stack','pattern'=>'allowances/employee-allowances']]],
        ['key'=>'deductions','label'=>'Deductions','patterns'=>['deductions/'],'items'=>[['key'=>'deductions.types','url'=>'/deductions/types.php','label'=>'Deduction Types','icon'=>'dash-circle-fill','pattern'=>'deductions/types'],['key'=>'deductions.employee','url'=>'/deductions/employee-deductions.php','label'=>'Employee Deductions','icon'=>'credit-card-fill','pattern'=>'deductions/employee-deductions']]],
        ['key'=>'advances-loans','label'=>'Advances & Loans','patterns'=>['advances/'],'items'=>[['key'=>'advances.new','url'=>'/advances/new.php','label'=>'New Advance','icon'=>'plus-circle','pattern'=>'advances/new'],['key'=>'advances.history','url'=>'/advances/history.php','label'=>'Advance History','icon'=>'clock-history','pattern'=>'advances/history'],['key'=>'advances.repayments','url'=>'/advances/repayments.php','label'=>'Repayments','icon'=>'arrow-repeat','pattern'=>'advances/repayments']]],
        ['key'=>'payroll','label'=>'Payroll','patterns'=>['payroll/'],'items'=>[['key'=>'payroll.monthly','url'=>'/payroll/monthly.php','label'=>'Monthly Payroll','icon'=>'calendar-check-fill','pattern'=>'payroll/monthly'],['key'=>'payroll.prepare','url'=>'/payroll/prepare.php','label'=>'Prepare Payroll','icon'=>'gear-fill','pattern'=>'payroll/prepare'],['key'=>'payroll.history','url'=>'/payroll/history.php','label'=>'Payroll History','icon'=>'archive-fill','pattern'=>'payroll/history']]],
        ['key'=>'payments-payslips','label'=>'Payments & Payslips','patterns'=>['payments/','payslips/'],'items'=>[['key'=>'payments.salary','url'=>'/payments/payments.php','label'=>'Salary Payments','icon'=>'bank2','pattern'=>'payments/payments'],['key'=>'payments.history','url'=>'/payments/history.php','label'=>'Payment History','icon'=>'clock-history','pattern'=>'payments/history'],['key'=>'payments.payslips','url'=>'/payslips/generate.php','label'=>'Generate Payslips','icon'=>'printer-fill','pattern'=>'payslips/generate']]],
        ['key'=>'reports','label'=>'Reports','patterns'=>['reports/'],'items'=>[['key'=>'reports.employees','url'=>'/reports/employees.php','label'=>'Employee Reports','icon'=>'file-bar-graph-fill','pattern'=>'reports/employees'],['key'=>'reports.payroll','url'=>'/reports/payroll.php','label'=>'Payroll Reports','icon'=>'file-spreadsheet-fill','pattern'=>'reports/payroll'],['key'=>'reports.deductions','url'=>'/reports/deductions.php','label'=>'Deduction Reports','icon'=>'file-earmark-minus-fill','pattern'=>'reports/deductions'],['key'=>'reports.payments','url'=>'/reports/payments.php','label'=>'Payment Reports','icon'=>'file-earmark-check-fill','pattern'=>'reports/payments']]],
        ['key'=>'employment','label'=>'Employment','patterns'=>['employment/'],'items'=>[
            ['key'=>'employment.contracts','url'=>'/employment/contracts.php','label'=>'Contracts','icon'=>'file-earmark-text-fill','pattern'=>'employment/contracts'],
            ['key'=>'employment.templates','url'=>'/employment/contract-templates.php','label'=>'Contract Templates','icon'=>'file-earmark-ruled-fill','pattern'=>'employment/contract-templates'],
            ['key'=>'employment.generate','url'=>'/employment/contract-generate.php','label'=>'Generate Contract','icon'=>'file-earmark-arrow-down-fill','pattern'=>'employment/contract-generate'],['key'=>'employment.lifecycle','url'=>'/employment/contract-lifecycle.php','label'=>'Renew / Terminate Contracts','icon'=>'arrow-repeat','pattern'=>'employment/contract-lifecycle'],
            ['key'=>'employment.promotions','url'=>'/employment/promotions.php','label'=>'Promotions & Demotions','icon'=>'arrow-up-circle-fill','pattern'=>'employment/promotions'],
            ['key'=>'employment.transfers','url'=>'/employment/transfers.php','label'=>'Transfers','icon'=>'shuffle','pattern'=>'employment/transfers'],
            ['key'=>'employment.terminations','url'=>'/employment/terminations.php','label'=>'Terminations','icon'=>'x-circle-fill','pattern'=>'employment/terminations'],
        ]],
        ['key'=>'settings','label'=>'Settings','patterns'=>['settings/'],'items'=>[['key'=>'settings.company','url'=>'/settings/company.php','label'=>'Company Details','icon'=>'building-fill','pattern'=>'settings/company'],['key'=>'settings.payroll','url'=>'/settings/payroll.php','label'=>'Payroll Settings','icon'=>'gear','pattern'=>'settings/payroll'],['key'=>'settings.users','url'=>'/settings/users.php','label'=>'User Accounts','icon'=>'people-fill','pattern'=>'settings/users'],['key'=>'settings.profile','url'=>'/settings/profile.php','label'=>'My Profile','icon'=>'person-circle','pattern'=>'settings/profile'],['key'=>'settings.preferences','url'=>'/settings/preferences.php','label'=>'My Preferences','icon'=>'sliders','pattern'=>'settings/preferences'],['key'=>'settings.tax-rules','url'=>'/settings/tax-rules.php','label'=>'Salary Tax Rules','icon'=>'receipt-cutoff','pattern'=>'settings/tax-rules'],['key'=>'settings.sidebar','url'=>'/settings/sidebar-menu.php','label'=>'Sidebar Menu Management','icon'=>'layout-text-sidebar-reverse','pattern'=>'settings/sidebar-menu','permanent'=>true],['key'=>'settings.audit','url'=>'/settings/audit-logs.php','label'=>'Audit Logs','icon'=>'shield-check-fill','pattern'=>'settings/audit-logs']]],
    ];
}

function sidebar_menu_item_is_permanent(string $key): bool
{
    return $key === 'settings.sidebar';
}

function sidebar_visibility_map(): array
{
    static $map;
    if ($map !== null) return $map;
    $map = [];
    try {
        foreach (db_fetch_all('SELECT menu_key,is_visible FROM sidebar_menu_visibility') as $row) {
            $key = (string) $row['menu_key'];
            if (sidebar_menu_item_is_permanent($key)) continue;
            $map[$key] = (bool) $row['is_visible'];
        }
    } catch (Throwable $e) {}
    return $map;
}

function sidebar_menu_is_visible(string $key): bool
{
    if (sidebar_menu_item_is_permanent($key)) return true;
    $map = sidebar_visibility_map();
    return $map[$key] ?? true;
}
