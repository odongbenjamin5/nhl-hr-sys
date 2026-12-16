UPDATE payroll_entries pe
JOIN employees e ON e.id = pe.employee_id
LEFT JOIN departments d ON d.id = e.department_id
LEFT JOIN positions p ON p.id = e.position_id
SET pe.employee_number_snapshot = COALESCE(pe.employee_number_snapshot, e.employee_number),
    pe.employee_name_snapshot = COALESCE(pe.employee_name_snapshot, TRIM(CONCAT_WS(' ', e.first_name, e.last_name, NULLIF(e.other_names, '')))),
    pe.department_name_snapshot = COALESCE(pe.department_name_snapshot, d.name),
    pe.position_title_snapshot = COALESCE(pe.position_title_snapshot, p.title);
