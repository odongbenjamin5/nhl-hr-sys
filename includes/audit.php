<?php
/**
 * Audit logging.
 *
 * Every state-changing action (create/update/delete/approve/pay) writes a row
 * here. Stored in the audit_logs table. Captures who, what, when, from where.
 */

/**
 * Write an audit entry.
 *
 * @param string      $action       Short verb (CREATE, UPDATE, DELETE, APPROVE, LOGIN, ...)
 * @param string      $entity       Affected table/entity name (employee, payroll_period, ...)
 * @param string|null $entityId     ID of the affected record
 * @param string|null $description  Human-readable description
 * @param array|null  $details      Arbitrary structured payload (JSON-encoded)
 */
function log_audit(string $action, string $entity, ?string $entityId, ?string $description = null, ?array $details = null): void
{
    db_insert(
        "INSERT INTO audit_logs (user_id, user_name, action, entity, entity_id, description, details, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [
            $_SESSION['user_id'] ?? null,
            $_SESSION['user_name'] ?? null,
            $action,
            $entity,
            $entityId,
            $description,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            client_ip(),
            user_agent(),
        ]
    );
}
