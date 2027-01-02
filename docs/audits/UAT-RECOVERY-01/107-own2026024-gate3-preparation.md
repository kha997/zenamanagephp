# 107 — OWN-2026-024: Gate 3 preparation (M4, G1, G2, G3, RB-1, blocker matrix)

Work ID: OWN-2026-024. PR #422 (Draft) at `0c24009c7`.

**Gate 3 NOT approved. MERGE_NO_GO.** Local work only:
- no push, merge or deploy;
- no production H0 and no `production:rbac`;
- no new platform grants and no production data touched.

The original checkout is untouched. This report records facts and proposals; it approves nothing.

**Owner resolution (2026-11-27):**
- `M4_APPROVED`
- `G1_CONDITIONALLY_APPROVED`
- `G2_DESIGN_APPROVED`
- `G3_PREPARATION_APPROVED`
- `RB1_APPROVED`

## 1. Phase A — CI baseline

| Head | Checks | Result |
|---|---|---|
| `38f51e3df` | 37 | 37 success |
| `0c24009c7` (docs-only) | 37 | 37 success. The check names and conclusions are **identical** to `38f51e3df`: no regression. |

Detail for `0c24009c7`:
- `UAT Recovery suite (real MySQL 8)`, run 45971266671:
  - MySQL server `8.0.46`;
  - 233 listed, 233 executed, 0 not executed;
  - 0 failed, 0 skipped, 0 mapped to a baseline;
  - OK (233 tests, 3243 assertions).
- `Security Vulnerability Scan` and `Dependency Vulnerability Scan` (run 45971266590): success.

All passing security assertions are preserved. This work weakens no assertion; §2.6 lists every changed expectation.

## 2. Phase B — M4: a NULL share is unrecorded

### 2.1 Rules implemented

| M4 requirement | Implementation |
|---|---|
| NULL = unrecorded, never zero | `TaskAssignmentShares::assertFits()` first calls `assertNoUnresolved()`. Any NULL row on the task makes the allocation fail with `unresolved_legacy_shares`. NULL is never summed as 0 and never rewritten. |
| No automatic historical backfill | There is no backfill. The migration still adds a nullable column with no default. |
| Prevent new unrecorded shares | Both `TaskAssignment` models refuse a create with a NULL share (`TaskAssignmentShares::assertRecorded`, a `LogicException`). The template writer records explicit shares (§2.2). The App factory defaults to 100. |
| Fail closed on unresolved legacy shares | Status **409**, after authorization (403/404) and tenant checks (422).<br>Covers dashboard store and update, v1 store and update, an update of the unrecorded row itself, and the service-level replacement of the assignment set (`TaskService::updateTaskAssignments`, which would have deleted the row). |
| Audited reconciliation path | `php artisan task-assignments:shares report\|set` (§2.4). It is the **only** way to record a historical share. |
| Rollback does not silently delete recorded shares | The migration `down()` throws while any non-NULL share exists, with no override. Verified on MySQL 8: refused with 1 recorded share; the column stays and data is intact. It succeeds when every share is NULL. |
| Uniqueness, duplicates, races | See §2.3. |
| Single-assignee API default kept | An omitted share still means 100 % (dashboard, v1 and the Src model default). Unchanged. |

Removing an assignment is not an allocation, so it stays allowed. Once no NULL row is left on the task, allocation works again.
- **Deletion is not audited.** Removing a legacy row goes through the normal authorised DELETE, which writes no audit row.
- **Readers never infer zero** (independent review MEDIUM-1):
  - `Src TaskAssignment::calculateCompensationValue()` returns `null` for an unrecorded share;
  - `CompensationService::syncTaskAssignments` skips such rows and reports `unrecorded_share_count`;
  - the Compensation resource returns `split_percent: null` and the label "Unrecorded Share";
  - the v1 `userStats` sums recorded shares only and reports `unrecorded_shares`;
  - the v1 assignment resource returns `estimated_hours`/`actual_hours` as `null`, not 0, for an unrecorded share (re-review).
- **Recorded shares cannot be erased.** Both models refuse an update that sets a recorded share to NULL (review LOW-2). Other fields of a legacy row can still change.

### 2.2 Every assignment writer

| Writer | Routed? | M4 status |
|---|---|---|
| `Api\TaskAssignmentController@store/update` (dashboard + `api/task-assignments/{id}` update) | yes | lock → duplicate → `assertFits` (incl. unresolved) |
| `Src\…\TaskAssignmentController@store/update` (`api/v1/task-assignments`) | yes | same |
| `Src\…\TaskService::createTaskAssignments` (`POST api/v1/tasks`) | yes | task-row lock, 100 % / duplicate checks; new task ⇒ no legacy rows |
| `Src\…\TaskService::updateTaskAssignments` | not over HTTP (`UpdateTaskRequest` has no `assignments` rule) | lock, then **fails closed** if any NULL row (409) |
| `Api\WorkTemplateController` apply-template (`api/zena/projects/{id}/apply-template`, `…/components/{id}/apply-template`) | yes | rows belong to tasks created by the same apply; shares now **recorded**: primary assignees split 100 % equally (`evenSplit`, remainder on the first, total exactly 100), reviewer/watcher rows 0 % |
| `Src\…\WorkTemplateApplicationService` (`api/work-templates/{id}/apply`) | yes | fresh task, single default assignee, 100 % (recorded) |
| `Api\TaskController::assignTeam`, `App\Http\Controllers\TaskController::assign`, `App\Http\Controllers\TaskAssignmentController`, `Src TaskController::assignUser`, `App\Services\TaskAssignmentService` | **no** (unrouted / unused) | tripwire `UatRecovery08cNullShareSafetyTest::test_legacy_unlocked_assignment_writers_are_not_routed` fails if any becomes routed or used; the model guard also refuses NULL shares |
| `database/seeders/TaskSeeder` | dev seed | passes an explicit share |
| Task deletion (`TaskService::deleteTask`) | yes | deletes the task's rows with the task — not an allocation |

**Owner confirmation requested (M4-a):** template applies with several primary assignees now record an equal split, and reviewer and watcher rows record 0 %. This is the only reading that never writes NULL and never exceeds 100 %. Confirm it, or define another rule.

### 2.3 Uniqueness, duplicates and races

**Database constraint.** The real MySQL 8 schema has `UNIQUE (task_id, user_id, role)`, not `(task_id, user_id)`.
- The application rule "a user is assigned to a task at most once" is enforced by the task-row lock (dashboard, v1 and task creation).
- Template applies may legitimately give one user two roles.

**A new `UNIQUE (task_id, user_id)` is not proposed now:**
- it would fail on any existing duplicate;
- it would forbid the template's multi-role rows.

A **production inventory** is required first. `task-assignments:shares report` prints the count of duplicate `(task, user)` pairs.

**Races.**
- Every routed check-then-write runs under `FOR UPDATE` on the task row, locking the task first and then the assignment rows.
- The two-process race test `UatRecovery08b` passes on MySQL 8.
- Unlocked writers are unrouted (§2.2).

**Template applies can still give one user two roles** (review LOW-1). The `UNIQUE (task_id, user_id, role)` constraint allows it, and it is pre-existing. This is documented, not changed.

### 2.4 Reconciliation runbook (`task-assignments:shares`)

**`report`.** Read-only and aggregate:
- assignments;
- unrecorded shares;
- blocked tasks;
- tasks with recorded shares above 100 %;
- duplicate `(task, user)` pairs.

`--task=<id>` lists one task's assignment ids, roles and shares, with no names or e-mails.

**`set`.** Records **one** unrecorded share:

```bash
php artisan task-assignments:shares set --assignment=<id> --percent=<0-100> --reason="…" --approval="<ref>" --approved-by=<Owner e-mail>
```

- It is a dry run unless `--apply` is given.
- It needs:
  - a reason;
  - an approving app user with canonical Owner authority (`RbacProtection::hasOwnerAuthority`) **in the task's company**;
  - a target row that is still NULL (a recorded share is changed only through the authorised API).
- The task's recorded total plus the new value must not exceed 100 %.
- It runs under the task-row lock, and the new value and its strict audit row (`task_assignment.share_reconciled`) commit together.
- There is no bulk or automatic mode.

### 2.5 Tests

- `UatRecovery08cNullShareSafetyTest` (8 tests, new):
  - every allocation path fails closed;
  - unassigning stays allowed;
  - model guards;
  - aggregate read-only report;
  - every refusal of `set`;
  - audited `set` that unblocks the task;
  - rollback refusal;
  - unrouted legacy writers.
- `UatRecovery06…`:
  - template rows always record a share;
  - a new test for 3 primary assignees (33.34 + 33.33 + 33.33 = 100).
- `UatRecovery08…`: §2.6.

### 2.6 Changed expectations

These were changed by the Owner's decision, not to make tests pass:

| Test | Before | After | Reason |
|---|---|---|---|
| `UatRecovery08SplitPercentTest::test_historical_rows_…` | a 100 % allocation next to a NULL row → 201 | 409 on dashboard and v1; nothing written; row not rewritten | M4: NULL is unknown, never zero; fail closed |
| Fixtures in `V1DashboardTaskAssignmentsCompatibilityTest`, `AudTenantScopeCoverageTest`, `TeamCollaborationTest` | rows created without a share | rows record an explicit share (0 % for the reviewer and compatibility fixtures, 100 % otherwise) | M4: no new unrecorded share. Assertions unchanged; one `assertDatabaseHas` got stricter. |

## 3. Phase C — G1 policy control

### Inventory

Evidence: `evidence/g1-policy-ability-inventory.tsv`, `evidence/g1-role-name-decision-sites.tsv`.
- **Policies.** 33 policy classes, 225 abilities:
  - 108 decide by canonical permission;
  - 36 through canonical helpers (Owner authority, PM/tenant rules, Treasury gates);
  - **81 by role name or `users.role`**.
- **The 81 role-name abilities:**
  - they are the 10 policies `ChangeRequest`, `Component`, `Invitation`, `Ncr`, `Notification` (3 abilities), `QcInspection`, `QcPlan`, `Rfi`, `Template` and `User`, plus `TaskPolicy`'s 7 legacy abilities;
  - **every one has 0 callers.**
- **Route-level abilities.** The only `can:` route middleware is `can:viewAny,App\Models\Team` (`app/team`). `TeamPolicy::viewAny` uses `hasPermission('team.view')`, so it is canonical.
- **No global hook.** There is no `Gate::before` or `Gate::after`.
- **Variable-ability authorization calls.** There are 9, all resolved:
  - `Submittal approve/reject` → `SubmittalPolicy`;
  - Treasury `$ability` → `treasury.*` Gates;
  - `Src TaskController::actorCan` → `update`/`delete` only (canonical `TaskPolicy`);
  - `OperatorNavigationComposer` → route `can:` only (Team).

### Tripwire

`UatRecovery07fG1PolicyControlTest` (new) complements 07e. It freezes:
- per-file counts of role-name decisions outside policies;
- the variable-ability caller set;
- the `can:` middleware set;
- the absence of Gate hooks.

It is mutation-tested: one new `hasRole(...)` and one new `->can($ability, …)` in a scratch controller made 2 of its 3 tests fail. The 07e tripwire, which keeps the 81 abilities unreachable, still passes.
- **Scope:** all of `app/`, `src/`, `routes/` and Blade views, policies excluded. It was widened after review.
- **Known limits:**
  - counts are per file, so swapping one site for another in the same file passes;
  - a multi-line call whose ability argument starts on the next line is not seen;
  - a constant or `self::` ability is not seen.
- The Owner gate stays the real control.

### Canonical mapping proposal

`evidence/g1-canonical-mapping-proposal.tsv` uses existing codes only, with no new grants. Every ability also requires the same tenant (string-safe).
- 48 of the 81 abilities map to an existing code.
- **33 have no canonical code** (for example all of NCR and QC plan, `ChangeRequest comment/assign/close`, `User restore/forceDelete/viewActivity`). They must stay denied or unreachable until the Owner defines codes.

**`TaskPolicy::view`**: `task.view` and the same tenant. This aligns with O-3, under which tenant-visible reads are kept. Since O-18, `task.view` is held by Project Member and Project Manager. Not wired; the ability has no caller.

### Reachable role-name decisions outside policies

These were found by the inventory. They are open, ranked in §8, and **not changed here**:

| Site | Effect |
|---|---|
| `Api\DashboardRoleBasedController:608` | `users.role` ∈ {super_admin, admin, system_admin, project_manager} **grants** project-dashboard access within the tenant |
| `Api\SupportTicketController:116` | role names super_admin/admin may update any ticket of the tenant |
| `Api\ProjectController:112` | role names `SuperAdmin`/`Admin` bypass the team check for project metrics. These names are probably non-existent, so in practice it only denies. |
| `Api\LegacyRouteMonitoringController` ×4, `Api\ProjectManagerController` ×2 | role name required, so a restrictive gate |
| `RoleBasedAccessControlMiddleware` parameterless `rbac` | O-8 |
| `AuthController:90` | demo login, `local`/`testing` only (GAP-049) |
| `AuthenticationController` | builds a role list for the response; not a decision |
| `resources/views/documents/approvals.blade.php:53` | shows the approver-assignment control by role name. UI only: the server enforces the canonical `DocumentPolicy::assignApprover`. |

## 4. Phase D — G2: global sidebar configuration (design recorded)

Owner design (G2_DESIGN_APPROVED):
- **Global** sidebar configurations (`tenant_id` NULL, affecting every tenant) are administered only by **separately authorised Platform Operators**. These are the H2b platform-operator ledger plus explicit platform authority (D6), never a role name.
- **Tenant Owners cannot manage global configs.** This is already enforced: `SidebarConfigPolicy` denies every ability on a global config and requires a tenant Owner of the same tenant for tenant configs. It is pinned in `UatRecovery07eO17hH4Test::test_sidebar_configs_are_managed_by_the_canonical_owner_of_the_same_tenant_only`.
- **The feature stays unavailable and disabled.**
  - No migration creates `sidebar_configs` (SB-1), and nothing renders configs (`SidebarService` is unwired).
  - In this phase there is no new schema, no HTTP grant and no operator provisioning.
- A future slice needs its own Work ID: schema, a platform-operator ability (for example a dedicated `platform.*` code granted to nobody by default), and an audit trail.

## 5. Phase E — G3: H0 amendment (prepared, not executed)

`evidence/o17h-h0-g3-amendment.sql` holds exactly **one** additional aggregate SELECT (Q11). The 12 approved SELECTs in `o17h-h0-readonly-inventory.sql` stay byte-identical.
- **What it counts:** users with no `user_roles` row, excluding soft-deleted users, per legacy `users.role` bucket, with active counts.
- **Buckets:** fixed literals from a whitelist of the legacy values the code uses. Values are normalised with `LOWER(TRIM())`; NULL becomes `NULL`, blank becomes `EMPTY`, anything else becomes `OTHER`.
- **No names, e-mails, ids or raw values.**
- **Read-only:** the session is set read-only, the statement runs in `START TRANSACTION READ ONLY`, and the script ends with `ROLLBACK`.

Disposable MySQL 8.0.46 check with probe rows:
- `'Secret-Raw-Value'` → `OTHER`;
- `' PM '` → `pm`;
- `'  '` → `EMPTY`;
- a write inside the same read-only transaction is rejected (ER 1792).

Independent SQL review: §9. H0 and Q11 remain **not executed**. Executing them needs a separate Owner authorization.

## 6. Phase F — RB-1 (roll-forward-only)

| Check | Evidence |
|---|---|
| Revoked grants stay revoked after `production:rbac` twice | `UatRecovery07cO17hH2bTest::test_revoked_owner_grant_survives_two_reseeds_…`, `UatRecovery07dO17hH3Test::test_revoked_owner_grant_is_denied_at_the_route_after_two_reseeds` |
| Authorization-time check stays effective | 07c: a pivot row re-inserted directly does **not** authorize while the revocation is active; only that pair is affected |
| No automatic restoration | Seeders grant only through `RbacSeedGrants`, which filters active revocations. A revocation is cleared only by `regrant`. |
| Emergency regrant needs audit and explicit approval | 07c: `regrant` needs an Owner approver and a reason, supersedes atomically and writes an audit row. A non-Owner approver, a missing reason and the HTTP sync/CSV routes are all denied without side effects. |
| Schema rollback cannot destroy the state | 07d: the H2b migration `down()` refuses while revocations or operator records are active |
| **Code rollback cannot silently restore a dangerous state** | **New.** The production workflow's *automatic* code-only rollback refuses a target release that lacks `app/Support/Rbac/PermissionRevocations.php`, i.e. any release before revocation-aware RBAC.<br>Rolling back to such a release would restore the role-name `super_admin` bypass and a `production:rbac` that re-adds revoked grants. The workflow keeps maintenance mode (`RECOVERY_MODE=rbac_rollback_gate_required`) and the Owner-only emergency gate of 105 §7 applies.<br>Rollback to any revocation-aware release is unchanged.<br>`UatRecovery07gRb1RollbackSafetyTest` executes the real recovery script from `production.yml` against a temporary release tree. Mutation-tested: without the guard, the refusal test fails. |

Residual risk: a **manual** deploy of old code outside `production.yml` is not covered by any automation. It is governed by the roll-forward-only decision and the 105 §7 runbook.

## 7. Verification (final tree)

See §10 for the numbers.

## 8. Gate 3 blocker matrix

Every blocker in PR #422 §L and in reports 96–106, reconciled against the current code. Items already fixed are listed as fixed, not as open.

### 8.1 Fixed, with evidence

| ID | Evidence |
|---|---|
| O-17h (global `super_admin` bypass), CB-4 | `454545b41`; 07d middleware test; CI green |
| RBAC-ESC-1 (tenant role admin self-grant / self-promotion) | H2a/H2b; `07d::test_role_administrator_cannot_self_promote_to_owner_or_platform_operator` |
| O-17 Option B, CB-3, O-17i | `4c717349c`; `UatRecovery06` |
| O-18 Member/PM baseline (fresh install) | `103bc5c19`; CI green |
| SPLIT-PERCENT | `69bd6799b`; CI Recovery 233/233 on MySQL 8.0.46 |
| SEC-DEP (5 Symfony CVEs) | `38f51e3df`; audit clean; CI scans green |
| Recovery suite on real MySQL 8 (old P2 #7) | `recovery-mysql` job; 233/233 at `38f51e3df` and `0c24009c7` |
| Backup self-deadlock; Trivy gate skip | `c68604330`, `eccc1ea2d` |
| M4 NULL-share safety | this work (local), §2 |
| RB-1 | this work (local), §6 |
| DocumentPolicy / SidebarConfigPolicy role-name logic | H4 (`454545b41`) |
| P-1 (PM lacked `task.view`) | O-18 |

### 8.2 Open and reachable (ranked)

> **Update 2026-12-01:** CMP-1 (row 1) is repaired locally, together with the project-API defect PRJ-1; the review sweep found
> further cross-tenant defects (BSL-1 Critical, ILOG-1/WTPT-1/CWT-1/CR-1 High). The current ranking is in report 108 §8.
> The table below is the state of 2026-11-27.
>
> **Correction 2026-12-01 (report 110):** row 2 (BLK-1) was understated. The tenant was **not** forced on bulk user creation,
> and bulk update, bulk delete and bulk project creation also crossed companies (Critical). Rows 2 and 3 are since repaired
> locally.

| # | ID | Severity | Status (verified 2026-11-27) |
|---|---|---|---|
| 1 | **CMP-1** | **Critical** | **Re-confirmed at runtime on this tree.** A tenant-A **Project Member** reads a tenant-B component (`GET api/v1/components/{id}` and `…/projects/{B}/components`: 200). A tenant-A **PM** renames it (`PATCH`: 200, row changed). `Src\…\ComponentController` queries by id/project with no tenant scope, and `Src\…\Models\Component` has no tenant scope. **Gate 3 blocker.** Needs its own fix: tenant-scope every query through the project's tenant; 404 cross-tenant. |
| 2 | **BLK-1** | High | `BulkOperationsService::createUser` passes the whole row to `User::create`. The tenant is now forced, but `role` (legacy `users.role`), `is_active`, `status` and the `oidc_*`/`saml_*` identity bindings stay mass-assignable. Route `api/auth/bulk/users/create` needs `auth.bulk.manage` (held by `super_admin`; System Admin in dev seeds). Risk: SSO identity binding to another person; `users.role` feeding the parameterless gate and #3. Fix: an explicit allow-list. |
| 3 | DashboardRoleBased `users.role` grant | High | `Api\DashboardRoleBasedController:608` grants project-dashboard access from the legacy `users.role` column within the tenant. Fix: canonical `project.view` plus participation, under G1. |
| 4 | **O-8 / O-2** parameterless `rbac` gate | High (decision) | Role-name list. Seeded "Project Manager"/"Project Member" are rejected (O8-1) while legacy names pass. Two quarantined tests encode the expected behaviour. Business decision required. |
| 5 | **AUD-1** | Medium | Partially fixed: privileged-role assign/remove and role-permission sync/import are audited (`SecurityAudit`). **Still unaudited:** ordinary role assignment, role creation, permission creation, document update/delete. |
| 6 | SupportTicket staff by role name | Medium | `Api\SupportTicketController:116`, tenant-scoped. Fix: a canonical support code under G1. |
| 7 | DBG-1 | Medium (env) | `routes/debug_api.php` shadows 4 API routes when `APP_DEBUG` is on in local/testing (as in CI). Guarded by a pinning test; not fixed. Production must keep `APP_DEBUG=false` (§8.6). |
| 8 | RBAC-CLI-1 | Medium | `rbac:permission` on a **global** role accepts any tenant's Owner as approver (console only; attribution). |
| 9 | W-1, IMP-1, `POST api/task-assignments` (always 500), MDB-1, PRD-1, NTF-1 | Low | Availability or fail-closed defects, no escalation |
| 9a | Compensation module unusable (CMP-COMP-1) | Low | No migration creates `tasks_compensation`. `CompensationService::resolveActorId(): ?int` returns a ULID string, so it raises a TypeError. M4 readers are fixed anyway. |
| 9b | Approver control shown by role name in `documents/approvals.blade.php` | Low | UI only; the server is canonical |
| 10 | Status/role vocabulary mismatch (`pending`/`observer` vs model constants) | Low | Data quality |

### 8.3 Open but unreachable or guarded

| ID | Guard |
|---|---|
| 81 role-name policy abilities incl. `TaskPolicy::view` (G1) | 07e + 07f tripwires; mapping proposal §3 |
| DOC-DEAD-1 (unauthorized document controllers) | unrouted; 07e tripwire |
| Legacy unlocked assignment writers (review MEDIUM-2) | unrouted/unused; 08c tripwire; model NULL guards. **Proposal:** delete them under their own Work ID, or route them only through `TaskAssignmentShares`. |
| SB-1 / G2 global sidebar | feature unavailable (no table); policy denies global configs |
| SEED-1 (dev seeders `sync()` outside `RbacSeedGrants`) | not in `production:rbac`; authorization-time revocation still denies |
| Demo login (`AuthController`) | `local`/`testing` only |

### 8.4 Production inventory required

| Item | Instrument |
|---|---|
| H0 (12 SELECTs) and Q11 (G3) | `o17h-h0-readonly-inventory.sql`, `o17h-h0-g3-amendment.sql`. Execution needs a separate Owner authorization; Q11 needs independent SQL review (§9). |
| O-18 convergence | Production likely holds the 5 withheld Member codes (first `production:rbac` before the fix). Inventory first, then an approved dry-run revocation. |
| O16-1 | No "System Admin" role in production ⇒ nobody can appoint a PM (H0 Q10 counts PM-less projects) |
| M4 historical state | `task-assignments:shares report`: unrecorded shares, blocked tasks, duplicate `(task, user)` pairs, over-allocated tasks. Needed before any UNIQUE constraint. |

### 8.5 Business decision required

- **O-8 / O-2:** parameterless gate semantics. This releases the 2 quarantined tests.
- **O-17j:** `task.assign` for an assignee named at creation.
- **O-17k:** a project creator who is not the PM cannot add tasks.
- **G1 codes:** canonical codes for the 33 abilities without one; the G1 mapping must be confirmed before any policy is wired.
- **M4-a:** confirm the template multi-assignee rule (§2.2).
- **O-19:** review, plus G-2 coverage.
- **Governance:** converting `docs/audits/UAT-RECOVERY-01/` into governed packets.
- **S-1 / S-2:** whether each gets a Work ID.

### 8.6 Deployment-only prerequisites

- Run H0 (+ Q11 if approved) and review it **before** the deploy that removes the bypass. Otherwise the Owner may be locked out.
- `production:rbac` is not in `production.yml`. Decide whether and when it runs, and never on pre-H2b code.
- Production `APP_DEBUG=false` (DBG-1).
- Roll-forward-only: the RB-1 guard and the 105 §7 emergency gate.
- The CI MySQL service tag `mysql:8.0` is not digest-pinned. Pin it, or accept the risk.
- `MaintenanceController::backupDatabase` dumps without `--single-transaction`. Fix it, or keep web backups disabled.

## 9. Independent review

Fresh-context, read-only reviewer.

**Round 1: CHANGES_NEEDED.** No Critical or High findings.

| Finding | Severity | Disposition |
|---|---|---|
| MEDIUM-1: compensation readers treated NULL as 0 | Medium | **Fixed**, §2.1 |
| MEDIUM-2: dead unlocked writers remain | Medium | **Accepted with tripwire**; proposal §8.3 |
| LOW-1: no DB uniqueness on `(task, user)`; template multi-role | Low | Documented, §2.3 |
| LOW-2: no `updating` guard | Low | **Fixed** |
| LOW-3: deleting a legacy row is not audited | Low | Documented, §2.1 |
| 07f tripwire blind spots | Low | **Scope widened**; limits documented, §3 |
| Q11 whitelist gaps (`siteengineer`, `qc`, `lead`) | — | **Fixed**; `owner` added |

The reviewer also confirmed:
- every routed writer is covered;
- the unlocked writers are unrouted;
- authorization runs before the 409;
- `evenSplit` is exact;
- the command's dry-run default, Owner/tenant check, NULL re-check under lock and audit atomicity;
- the migration guard;
- RB-1 guard placement, and that the guard test sandboxes the release path;
- the M4 change to the 08 expectation is justified, not a weakening.

**Round 2: SQL_APPROVED.** The code fixes were verified. One leftover: the v1 assignment resource showed 0 hours for a NULL share. **Fixed** and asserted in 08c.

## 10. Results (final tree, 2026-11-27)

| Check | Result |
|---|---|
| Full Recovery, isolated official `mysql:8.0.46` (`scripts/ci/recovery-mysql`) | **249 listed, 249 executed, 0 skipped, 0 failed, 0 mapped to a baseline**; OK (249 tests, 8599 assertions); exit 0. 249 = 233 + 16 new (08c ×9, 06 ×1, 07f ×3, 07g ×3). |
| M4-related Recovery on MySQL 8.0.46 (08, 08b, 08c, 06, 04b) | 62/62 (before the review fixes). The final 249/249 run includes them. |
| Migration on MySQL 8 | `down()` refused with 1 recorded share (column and data kept); succeeded with only NULL shares; re-`up` OK |
| SQLite Feature | 2331 tests, 0 failures, 34 skipped (pre-existing) |
| SQLite Api (`tests/Feature/Api`) | 825 OK |
| SQLite Integration | 31/31 |
| SQLite Architecture (`tests/Architecture`) | 26 OK |
| SQLite Unit | 960 tests, 5 failures. All are the known pre-existing, environment-dependent `EvidenceFreshnessLiveCheckTest` cases. |
| Assignment-related SQLite set (67 files) | 764 tests OK after the fixture updates of §2.6 |
| PHPStan | exit 0 |
| SSOT test lint, SSOT baselines, docs-lint, owner-governance (+ gate ordering), MySQL-claim, domain ownership | all exit 0 |
| Code style | No new finding. Remaining findings in edited legacy files are identical to `HEAD`; new files are clean. |
| `composer audit` / `composer validate` | no advisories / valid |
| Tripwire mutation tests | 07f: 2/3 fail with an injected role-name check and variable ability. 07g: the refusal test fails without the workflow guard. |

### Changed files (uncommitted)

- **M4:**
  - app/Services/TaskAssignmentShares.php, TaskAssignmentShareException.php;
  - app/Console/Commands/TaskAssignmentSharesCommand.php (new);
  - app/Models/TaskAssignment.php, src/CoreProject/Models/TaskAssignment.php;
  - database/factories/TaskAssignmentFactory.php;
  - database/migrations/2026_11_26_100000_add_split_percent_to_task_assignments.php;
  - app/Http/Controllers/Api/TaskAssignmentController.php, app/Http/Controllers/Api/WorkTemplateController.php;
  - src/CoreProject/Controllers/TaskAssignmentController.php, src/CoreProject/Controllers/TaskController.php;
  - src/CoreProject/Services/TaskService.php, src/CoreProject/Resources/TaskAssignmentResource.php;
  - src/Compensation/Services/CompensationService.php, src/Compensation/Resources/TaskAssignmentResource.php;
  - tests: UatRecovery08cNullShareSafetyTest (new), UatRecovery08SplitPercentTest, UatRecovery06O17TaskCreationAuthorityTest;
  - fixtures: V1DashboardTaskAssignmentsCompatibilityTest, AudTenantScopeCoverageTest, TeamCollaborationTest.
- **RB-1:** .github/workflows/production.yml; UatRecovery07gRb1RollbackSafetyTest (new).
- **G1:** UatRecovery07fG1PolicyControlTest (new); evidence/g1-policy-ability-inventory.tsv, g1-role-name-decision-sites.tsv, g1-canonical-mapping-proposal.tsv.
- **G3:** evidence/o17h-h0-g3-amendment.sql.
- **Docs:** this report; OWNER-DECISION-REGISTER.md.

### Proposed commits (not created)

1. `fix(tasks): enforce M4 unrecorded-share safety`. Contains:
   - the M4 code and the reconciliation command;
   - the migration guard;
   - the reader fixes;
   - test 08c, the 06/08 test changes and the fixture updates.
2. `ci(deploy): refuse automatic rollback to pre-RBAC releases (RB-1)`. Contains:
   - production.yml;
   - test 07g.
3. `test(rbac): G1 policy-control tripwire`. Contains test 07f.
4. `docs(UAT-RECOVERY-01): Gate 3 preparation (107), G1 evidence, G3 amendment SQL, register`. Docs and evidence only.

Each needs Owner approval to commit; pushing needs separate approval.
