-- OWN-2026-024 L-1 pre-release check — auth.bulk.manage without project.create. STRICTLY READ-ONLY. NOT EXECUTED on production.
-- Why: since L-1, a bulk project create needs project.create as well as auth.bulk.manage. A role or user that holds
-- auth.bulk.manage but not project.create would silently lose bulk project creation. Expected result: both checks empty / 0.
-- Grants are evaluated exactly as User::hasPermission does: canonical user_roles -> role_permissions -> permissions.name,
-- excluding grants with an unsuperseded row in role_permission_revocations.
-- Executing it on production needs a separate, explicit Owner authorization. Output is role names and counts only (no PII).
-- Locally, tests/Feature/Recovery/UatRecovery14bL1BulkManageGrantCheckTest.php runs the two checks below (between the BEGIN/END markers)
-- after production:rbac and after each repository seeder that grants auth.bulk.manage.

SET SESSION TRANSACTION READ ONLY;
START TRANSACTION READ ONLY;

-- BEGIN CHECK roles
SELECT r.name AS role_name,
       (SELECT COUNT(*) FROM user_roles ur WHERE ur.role_id = r.id) AS holders
FROM roles r
WHERE EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
              WHERE rp.role_id = r.id AND p.name = 'auth.bulk.manage'
                AND NOT EXISTS (SELECT 1 FROM role_permission_revocations v
                                WHERE v.role_id = rp.role_id AND v.permission_id = rp.permission_id AND v.superseded_at IS NULL))
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                  WHERE rp.role_id = r.id AND p.name = 'project.create'
                    AND NOT EXISTS (SELECT 1 FROM role_permission_revocations v
                                    WHERE v.role_id = rp.role_id AND v.permission_id = rp.permission_id AND v.superseded_at IS NULL))
ORDER BY r.name
-- END CHECK roles
;

-- BEGIN CHECK users
SELECT COUNT(*) AS users_with_bulk_but_no_project_create
FROM users u
WHERE EXISTS (SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id
              JOIN permissions p ON p.id = rp.permission_id
              WHERE ur.user_id = u.id AND p.name = 'auth.bulk.manage'
                AND NOT EXISTS (SELECT 1 FROM role_permission_revocations v
                                WHERE v.role_id = rp.role_id AND v.permission_id = rp.permission_id AND v.superseded_at IS NULL))
  AND NOT EXISTS (SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id
                  JOIN permissions p ON p.id = rp.permission_id
                  WHERE ur.user_id = u.id AND p.name = 'project.create'
                    AND NOT EXISTS (SELECT 1 FROM role_permission_revocations v
                                    WHERE v.role_id = rp.role_id AND v.permission_id = rp.permission_id AND v.superseded_at IS NULL))
-- END CHECK users
;

ROLLBACK;
