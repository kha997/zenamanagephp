-- OWN-2026-024 (O-17h) — H0 amendment G3 (Owner: G3_PREPARATION_APPROVED, 2026-11-27). STRICTLY READ-ONLY. NOT EXECUTED.
-- Exactly ONE additional aggregate SELECT (Q11) next to the 12 approved SELECTs of o17h-h0-readonly-inventory.sql, which stays
-- byte-identical. Execution needs the same separate Owner authorization as H0 itself and an independent SQL review first.
--
-- Purpose: H4 removed the users.role fallback from document authorization. Users WITHOUT any canonical role (no user_roles
-- row) that relied only on users.role would silently lose access. Q11 measures how many such users exist per legacy value.
--
-- Output: one row per bucket, counts only. No names, e-mails, user ids, tenant ids or raw role values are selected:
-- the bucket is a fixed literal from the whitelist below; any other value is reported as OTHER, NULL as NULL, blank as EMPTY.
-- Soft-deleted users are excluded. "Canonical role" = a user_roles row (the table H4 policies and User::roles() read).
-- TRIM strips spaces only; values with tabs/newlines land in OTHER. The READ ONLY session flag persists after ROLLBACK
-- (harmless). Buckets are global (no per-tenant split); a count of 1 reveals only that such a user exists. Target: MySQL 8.

SET SESSION TRANSACTION READ ONLY;
START TRANSACTION READ ONLY;

-- Q11. Users without a canonical role, by normalised legacy users.role bucket.
SELECT bucket, COUNT(*) AS users_without_canonical_role, SUM(is_active = 1) AS active_users_without_canonical_role
FROM (
    SELECT u.is_active,
        CASE
            WHEN u.role IS NULL THEN 'NULL'
            WHEN TRIM(u.role) = '' THEN 'EMPTY'
            WHEN LOWER(TRIM(u.role)) = 'super_admin' THEN 'super_admin'
            WHEN LOWER(TRIM(u.role)) = 'admin' THEN 'admin'
            WHEN LOWER(TRIM(u.role)) = 'system_admin' THEN 'system_admin'
            WHEN LOWER(TRIM(u.role)) = 'project_manager' THEN 'project_manager'
            WHEN LOWER(TRIM(u.role)) = 'pm' THEN 'pm'
            WHEN LOWER(TRIM(u.role)) = 'team_member' THEN 'team_member'
            WHEN LOWER(TRIM(u.role)) = 'member' THEN 'member'
            WHEN LOWER(TRIM(u.role)) = 'lead' THEN 'lead'
            WHEN LOWER(TRIM(u.role)) = 'owner' THEN 'owner'
            WHEN LOWER(TRIM(u.role)) = 'designer' THEN 'designer'
            WHEN LOWER(TRIM(u.role)) = 'engineer' THEN 'engineer'
            WHEN LOWER(TRIM(u.role)) = 'site_engineer' THEN 'site_engineer'
            WHEN LOWER(TRIM(u.role)) = 'siteengineer' THEN 'siteengineer'
            WHEN LOWER(TRIM(u.role)) = 'qc' THEN 'qc'
            WHEN LOWER(TRIM(u.role)) = 'qc_engineer' THEN 'qc_engineer'
            WHEN LOWER(TRIM(u.role)) = 'qc_inspector' THEN 'qc_inspector'
            WHEN LOWER(TRIM(u.role)) = 'quality_inspector' THEN 'quality_inspector'
            WHEN LOWER(TRIM(u.role)) = 'finance' THEN 'finance'
            WHEN LOWER(TRIM(u.role)) = 'procurement' THEN 'procurement'
            WHEN LOWER(TRIM(u.role)) = 'operations' THEN 'operations'
            WHEN LOWER(TRIM(u.role)) = 'client' THEN 'client'
            WHEN LOWER(TRIM(u.role)) = 'client_rep' THEN 'client_rep'
            WHEN LOWER(TRIM(u.role)) = 'viewer' THEN 'viewer'
            WHEN LOWER(TRIM(u.role)) = 'user' THEN 'user'
            ELSE 'OTHER'
        END AS bucket
    FROM users u
    WHERE u.deleted_at IS NULL
      AND NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = u.id)
) AS legacy
GROUP BY bucket
ORDER BY bucket;

ROLLBACK;
