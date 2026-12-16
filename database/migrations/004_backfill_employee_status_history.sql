INSERT INTO employee_status_history (employee_id, previous_status, new_status, effective_date, changed_by_user_id)
SELECT e.id, NULL, e.employment_status,
       COALESCE(e.status_effective_date, e.employment_date, CURDATE()), NULL
FROM employees e
WHERE NOT EXISTS (
    SELECT 1 FROM employee_status_history h WHERE h.employee_id = e.id
);
