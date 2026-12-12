# OWN-2026-024 — Gate 3 essential authorization and practical UAT (2026-12-04)

**Status:** implemented and verified locally; **uncommitted**.

**Owner directive:** "OWNER GATE 3 DECISION IMPLEMENTATION", baseline `502975c80` (PR #422 head, Draft, MERGE_NO_GO).

**Limits:** no commit, push, merge, deploy, H0 or `production:rbac` on any real database. No production data access, and no Gate 3 self-approval. **Gate 3 is not approved by this report.**

The decision record is in `OWNER-DECISION-REGISTER.md`, "Decision record — Gate 3 essential authorization (2026-12-04)".

## 1. Trees

| Change | Worktree / local branch | Content |
|---|---|---|
| **A: essential patch** | `.claude/worktrees/gate3-essential-auth` / `local/own024-gate3-essential-auth` | M4-a, O-17j, O-17k, plus the register, reports 113 and 114, and evidence |
| **B: O16-1**, separately reviewable | `.claude/worktrees/o16-1-owner-pm` / `local/own024-o16-1-owner-pm-appointment` | Tenant Owner appoints or replaces the PM |

Both branches start at `502975c80`, and neither is pushed. The original checkout `uat-recovery-s1-s4d` is unchanged, apart from the earlier uncommitted reports 113 and register, which A carries forward.

## 2. Decision-to-code matrix

| Decision | Code | Tests |
|---|---|---|
| **M4-a**: deterministic equal 100 %; reviewer/watcher explicit 0 %; NULL never zero | `TaskAssignmentShares::orderedPrimaryAssignees()` (lowest user id first, unique). Used by `Api\WorkTemplateController` before `evenSplit()`, so the remainder **and** `tasks.assigned_to` follow the same first assignee. Reviewer/watcher rows: explicit `0.0` (unchanged). NULL refused by the M4 model guard (unchanged). | `UatRecovery10…::test_M4a_the_even_split_order_is_the_lowest_user_id_first_whatever_the_input_order`, `::test_M4a_template_primary_assignees_split_100_deterministically_and_secondary_rows_are_explicit_zero`; unchanged `UatRecovery06…::test_template_with_several_primary_assignees_records_shares_totalling_exactly_100` |
| **O-17j**: assignees at creation need `task.assign`; no role-name or Owner bypass | `TaskCreationAuthority::assignmentDenialReason()` / `namesAssignees()` (canonical `User::hasPermission`, revocation-aware). Wired into: `Api\TaskController@store` (`api/zena/tasks`, `api/tasks`, and through it `app/tasks`, the schedule page and CAPA), v1 `StoreTaskRequest` (`assignments`), `BulkOperationsController@bulkCreateTasks` (whole request) **and** `BulkOperationsService` (per row: bulk create and import), `Api\WorkTemplateController` apply when assignment rows would be written (`api/zena/projects|components/{id}/apply-template`, `app/projects/{p}/work-templates/apply`; dry run exempt, it writes nothing), `Src\CoreProject\WorkTemplateController` (`default_assignee_id`, preview exempt). A refusal is a 403 decided before anything is written, with one exception (review A-1). Import and the bulk service decide per row: a row naming an assignee is refused, while unassigned rows in the same request are still created and the request answers 200. | `UatRecovery10…` 9 O-17j tests: refused on every route and nothing written; holder assigns; revoked grant; role name / legacy `users.role`; bulk; bulk service directly; template apply; core template; web forms pinned |
| **O-17k**: creator gets no implicit authority | Unchanged `TaskCreationAuthority::denialReason()` (PM or active participant) | `UatRecovery10…::test_O17k_creating_a_project_gives_its_creator_no_task_creation_authority` (new, pins it); existing `UatRecovery04b…`, `UatRecovery06…` |
| **O16-1**: Owner appoints/replaces PM in the same tenant; O-16a kept; no System Admin authority; O-16 reconciled; no production grant | Change B: `ProjectPmAssignment::canChange()` also accepts `RbacProtection::hasOwnerAuthority()` (active + Owner role + real, unrevoked `admin.company.manage`), still with `project.update` and the same tenant. Self-appointment denial unchanged. **No seed, grant or permission change.** `project.assign_manager` stays System Admin only (O-16). | `UatRecovery10bO161OwnerPmAppointmentTest` (8): appoint + audit, replace, self-appointment refused, cross-tenant, revoked `admin.company.manage` / `project.update` / inactive, legacy `users.role`, no new grant (re-running `production:rbac` adds no row), web edit page shows the PM field to the Owner only; existing `UatRecovery04dPmAssignmentTest` 16/16 unchanged |
| **O-8 / O-2**: phased migration, no blanket rewrite | No route changed. Plan in §5. | — |

## 3. Changed paths

**Change A**
- **Runtime**
  - `app/Support/TaskCreationAuthority.php`
  - `app/Services/TaskAssignmentShares.php`
  - `app/Services/BulkOperationsService.php`
  - `app/Http/Controllers/Api/TaskController.php`
  - `app/Http/Controllers/Api/BulkOperationsController.php`
  - `app/Http/Controllers/Api/WorkTemplateController.php`
  - `src/CoreProject/Requests/StoreTaskRequest.php`
  - `src/CoreProject/Controllers/WorkTemplateController.php`
- **New test:** `tests/Feature/Recovery/UatRecovery10Gate3EssentialAuthTest.php` (13 tests).
- **Fixture amendments (O-17j)**
  - An explicit `task.assign` was added to the acting fixture:
    - `tests/Feature/Api/InspectionTemplateRuntimeTest.php`
    - `tests/Feature/Api/TaskCreatedPipelineTest.php`
    - `tests/Feature/Api/WorkTemplateBaselineSeederTest.php`
    - `tests/Feature/Api/WorkTemplateMvpApiTest.php`
    - `tests/Feature/Web/ProjectWorkTemplateApplyTest.php`, which also gets the `task.assign` catalogue row because it does not run `PermissionSeeder`
    - `tests/Feature/WorkTemplates/WorkTemplateAuthoringPageTest.php`
  - No assertion was changed or removed.
  - Each of the 16 tests that changed from 201 to 403 had an actor holding `task.create` and `template.apply` but not `task.assign`. That is exactly the case the Owner decided must now be refused.
- **Docs**
  - `docs/audits/UAT-RECOVERY-01/OWNER-DECISION-REGISTER.md`
  - `113-…`
  - `114-…` (this report)
  - `evidence/own024-gate3-red-and-mutation.txt`

**Change B**
- `app/Support/ProjectPmAssignment.php`
- `resources/views/projects/edit.blade.php` (comment only)
- `tests/Feature/Recovery/UatRecovery10bO161OwnerPmAppointmentTest.php` (new)

## 4. O16-1: risk and grant impact

**Grant impact: none.**
- No permission code is created, granted or revoked.
- `production:rbac` produces the same grants as before; the test re-runs it and counts rows.
- `project.assign_manager` stays System Admin only (O-16), and production has no System Admin role.

**Who gains authority.** Every active user who holds the Owner role (`super_admin`) **and** the real `admin.company.manage` grant, which in production is only the Owner role. Inside their own tenant, such a user can:
- appoint a PM for a project that has none;
- replace or clear the current PM.

Today such a project can never receive a PM (O16-1). After this change, the Owner closes that gap.

**Limits**
- The Owner still needs `project.update`.
- The new PM must belong to the same tenant.
- `ProjectPmAssignment` refuses self-appointment for everyone, the Owner included (O-16a). **Qualified (review B-1, B-2):**
  - **B-1 (Medium, pre-existing at baseline):** the bulk project update checks only the `pm_id` key. The mass-assignable alias `manager_id` writes `pm_id` without any PM rule, so a holder of `auth.bulk.manage` can make themself PM. No production role holds that code today.
  - **B-2 / A-3 (Low, pre-existing):** a project creator, the Owner included, can name themself PM at creation and so gain full task authority. CRM opportunity conversion sets the opportunity owner as PM without a PM-change audit row.
- Every change is audited as `project.manager.changed` with before and after values.

**Risks**
1. **The authority is coupled to `admin.company.manage`.** Withdrawing PM appointment from an Owner means revoking company administration. If a separate switch is wanted, the alternative is to grant `project.assign_manager` to the Owner role. That is a grant, and the Owner has not approved it.
2. **The Owner can replace a PM against that PM's will.** This is the intended design, and it is audited.
3. **The dependency on the role name `super_admin`.** This is the same canonical Owner-authority definition already approved in H2b (D5). It is never the name alone: the real, revocable grant is also required.

**Rollback:** revert the one-line change. No data or schema is involved.

## 5. O-8 / O-2 per-route-group migration plan (not implemented)

**What the gate does today.** 298 routes are guarded only by the parameterless `rbac` gate. 101 more routes combine it with a permission code. The gate checks:
- one of 12 role names;
- or the legacy `users.role` text (O-2).

Two canonical roles are refused because of their names: "Project Manager" and "Project Member". UAT confirmed this: `POST api/tasks` refuses a seeded PM with `RBAC_ACCESS_DENIED`.

**Every phase includes**
- RED tests:
  - the seeded PM and Member are allowed by the code;
  - a legacy `users.role` value alone is refused;
  - a revoked grant is refused;
  - another company gets "missing";
  - nothing is written after a refusal.
- A ratchet test fixes the number of parameterless-only routes at 298. The number may only go down.

| Phase | Route groups (count) | Proposed gate | Needs an Owner decision |
|---|---|---|---|
| **1: everyday work, UAT-critical** | `api/tasks` (7), `api/task-assignments` (5), `api/dashboard/{tasks,assignments,users}` (6), `api/v1/interaction-logs` (7), `api/projects/{id}/…` (15), `api/v1/notifications` (10) | Existing codes: `task.view/update/assign/delete`, `interaction_log.read/create/approve` (ILOG-Q1), `project.view`, `baseline.view`, `notification.view` | ILOG-Q1 (Owner grants), and a manage code for notification rules (new) |
| **2: dashboards** | `api/v1/dashboard` (58), `api/dashboard/*` (≈25), `api/dashboards` (5), `api/analytics` (3), `api/v1/project-manager` / `api/project-manager` (4) | `project.view` plus per-widget data codes; a `dashboard.*` code family only if needed | Whether a new `dashboard.*` family is created |
| **3: retire or move to platform** | `api/integrations/storage` (8, CST-Q1), `api/templates` (12, TPL-Q1/Q2), `api/work-templates` (9, CWT-Q1), `api/components` (5, CMP-Q1), `api/baselines` (4, BSL-Q1), `api/admin/sidebar-configs` (9, G2: disabled), `api/performance/*` (25), `api/realtime` (9), `api/v1/accessibility` (9), third-party and calendar integrations (17) | Retire, or put behind `platform.*` (Platform Operators, H2a) | CST-Q1, TPL-Q1/Q2, CWT-Q1, CMP-Q1, BSL-Q1, G2 |
| **4: people and support** | `api/users` (7), `api/dashboard/users-v2` (6), `api/dashboard/simple` (5), `api/support` (7), `api/drawings` (9), `api/documents-simple` (5) | `user.view/manage`, a support code (G1), drawing codes, `document.*` (H4) | G1 codes for support and drawings |
| **5: O-2 closure** | Gate internals | Remove `users.role` from `User::hasAnyRole` in the gate. When the ratchet reaches 0, make the parameterless gate fail closed. | Q11 (G3) read-only inventory first, so no legitimate user is locked out |

## 6. Practical UAT: one connected 8-step workflow

**Environment**
- A local server (`php artisan serve`, `127.0.0.1:8099`) on change A, using a **disposable SQLite** database in the session scratchpad. The database was deleted afterwards.
- Synthetic data: two companies (A and B), plus Owner A, PM A, Staff A, Owner B and PM B.
- Test passwords were generated and never reused.
- Grants: `production:rbac` on that disposable database only.
- Mail went to the log driver. No real email, SMS or provider call was made.

**Method**
- UI steps were driven in a real browser.
- API steps used each actor's own Sanctum token.
- Every step's result was checked in the database.
- API-only workarounds are **not** counted as UI success.

| # | Step (actor) | Route | Result | Evidence |
|---|---|---|---|---|
| 1 | Create project (Owner A) | `POST app/projects` (form) | **UI_PASS** | Project in tenant A; the PM list showed only company-A users |
| 2 | Appoint PM (Owner A) | PM field of the create form | **UI_PASS** (at creation) | `pm_id` = PM A; audit row `project.manager.changed` (null → PM A, actor Owner A) |
| 2b | Replace the PM later | `app/projects/{p}/edit` | **UI_BLOCKED** on change A (no field: O16-1). Change B adds the field for the Owner, verified by a test, not in this live run. | — |
| 3 | Add staff to the project (Owner A) | No UI: "Nhóm" lists tenant users only, with the role column "—" | **UI_BLOCKED**. **API_PASS**: `POST api/v1/rbac/roles` (scope project), then `POST api/v1/rbac/assignments/projects/{p}/users/{u}/roles` → 201 | `project_user_roles` row. Owner B: 422, nothing written. PM A without `role.assign`: 403. |
| 4 | Create task (PM A) | `POST app/tasks` (form) | **UI_PASS** | Task in project/tenant A; audit `zena.task.created` (actor PM A) |
| 5 | Assign staff (PM A) | No UI: the create, edit and show pages have no assignee control, and the web create form drops an assignee | **UI_BLOCKED**. **API_PASS**: `POST api/v1/task-assignments` (100 %) → 201 | `task_assignments` row (100 %, `assigned_by` PM A). Owner A (no `task.assign`): 403. Staff: 403. PM B: 404. **Gaps:** no audit row for the assignment; `tasks.assigned_to` stays empty, so the staff member's "Hôm nay / Việc của tôi" stays empty (the task is visible in the task list and on the project) |
| 6 | Update progress (Staff A) | `PUT app/tasks/{t}` (edit form) | **UI_PASS** | `progress_percent` 40, `in_progress`. PM B and Owner B: 404, unchanged. |
| 7 | Attach document (Staff A) | `POST app/documents` (form) | **UI_PASS only with a synthetic file. WORKFLOW_BLOCKED for real PDFs** | A real PDF generated by macOS is refused: "File contains potentially malicious executable content". See UPL-1 below. The synthetic file was stored under the project and is not visible to Owner B. The form links the document to the project, not to a task. |
| 8 | Generate report (Owner A) | `GET operator/reports`, `POST operator/reports/export` (CSV) | **UI_PASS** | CSV contains the task with 40 % progress. Staff and PM are refused (no `report.view`). Owner B's export contains no company-A row, even when given A's project id. |

The file in step 7 was chosen programmatically because the browser tool cannot open a native file picker. The real submit button sent the form.

**UPL-1 (new, pre-existing, High business impact).** `EnhancedMimeValidationService::validateSecurity` lower-cases the first 1 KB of a file. It then refuses the file if `pe`, `mz` or `elf` appear **anywhere** in that text. PDF structure keywords such as `/Type` and `/Page` contain `pe`, so ordinary PDFs are refused.

**Outcome: WORKFLOW_BLOCKED for a business user working only in the UI.**
- Steps 3 and 5 have no UI.
- Step 7 refuses ordinary PDFs.
- Steps 1, 2, 4, 6 and 8 pass in the UI.
- Every refusal held, with no cross-company read or write.

## 7. Verification (final trees, 2026-12-04)

### RED, GREEN and mutation

**RED.** The final test files were run on the untouched baseline in a temporary worktree, which was removed afterwards.
- `UatRecovery10`: 8 of 13 fail (M4-a ordering and 7 O-17j cases).
- `UatRecovery10b`: 3 of 8 fail (Owner appoint, Owner replace, web PM field).
- The remaining tests are guards that hold on both trees.

**GREEN.** 13/13 and 8/8.

**Mutation.** 17 of 17 injected changes are caught. 15 were caught at once. The other 2 were defence-in-depth layers hidden behind middleware or controllers: the per-row bulk service check (J4) and `project.update` in the rule (O4). Both were caught after direct tests were added.

Details: `evidence/own024-gate3-red-and-mutation.txt`.

**A note on the M4-a integration test.** On SQLite it also passes on the baseline, because there the database happened to return rows in id order. The unit test and mutations A1 and A2 are what prove the ordering.

### MySQL 8.0.46

| Tree | Recovery suite | Assertions |
|---|---|---|
| Change A | 378 listed, 378 executed, 0 failed, 0 skipped | 25 031 |
| Change B | 373 listed, 373 executed, 0 failed, 0 skipped | 24 986 |

`UatRecovery10` and `UatRecovery06` were re-run on MySQL after the post-review edits: 13/13 and 25/25.

### SQLite (change A)

| Suite | Result |
|---|---|
| Feature (includes Feature/Security and Recovery) | 3 273 tests, 0 failures, 34 skipped |
| Recovery | 377 tests, 1 skipped (MySQL-only) |
| Integration | 31 |
| Architecture | 26 |
| Unit | 5 failures, all the known `EvidenceFreshnessLiveCheckTest` failures (unchanged, live GitHub check) |

**Change B:** the Feature subset (Project / PM / Manager / RBAC / Owner) ran 355 tests with 0 failures.

### Static checks

| Check | Change A | Change B |
|---|---|---|
| PHPStan | clean, after one redundant `array_values()` was removed | clean |
| deptrac | 0 violations (3 pre-existing skips) | 0 violations |
| php-cs-fixer | clean on all changed files | clean |

Also run on change A: docs-lint, mysql-claim, SSOT baselines and owner-governance-lint all pass. `check-gate3-before-ready.sh` needs a PR context and runs in CI only.

### Dependency audits

- `composer audit`: clean.
- `npm audit`: 0 vulnerabilities. The `ws` override is kept.

### Disposable resources

The MySQL container, the UAT database and the synthetic credentials were deleted after the runs.

## 8. Gate 3 readiness

**Essential authorization: ready, locally.**
- M4-a, O-17j and O-17k are implemented, tested, mutation-checked, independently reviewed and green on MySQL 8.0.46.
- O16-1 is prepared as a separate change and approved by the reviewer, on condition that B-1 is filed.

**Practical UAT: not ready (WORKFLOW_BLOCKED).** A business user cannot complete the 8 steps in the UI:
1. There is no UI to add staff to a project (step 3).
2. There is no UI to assign a task (step 5).
3. Ordinary PDFs are refused (UPL-1, step 7).

There is also a visibility gap: an assignment does not appear under "Việc của tôi".

**Recommendation.** Do **not** approve Gate 3 for practical UAT yet. Fix in separate tasks:
- UPL-1;
- participant management UI (O-17g);
- task assignment UI, including `assigned_to` and the assignment audit;
- B-1.

Then repeat this UAT.

## 9. Independent review (`INDEPENDENT_REVIEW`)

A separate, read-only agent session (not the implementer) reviewed both changes on 2026-12-04 and bound its verdicts to SHA-256 hashes of the reviewed files. The full report is kept in the session notes. It traced every mutating route and every task or assignment insert.

| Change | Verdict | Findings |
|---|---|---|
| A: essential patch | **approved** | 0 Critical, 0 High, 0 Medium, 4 Low, 4 Info |
| B: O16-1 | **approved, on condition that B-1 is filed as its own defect** | 1 Medium (B-1, pre-existing), 2 Low, 1 Info |

The reviewer's answers to the brief:
- Every routed creation path that can write an assignee or assignment row checks `task.assign` first.
- The M4-a order is deterministic.
- The dry-run and preview exemptions are sound.
- The 6 fixture changes do not weaken any test.
- The Owner authority does not cross tenants and gives no self-appointment through `ProjectPmAssignment`.
- A role name alone, or a revoked grant, gives nothing.
- The holders of `project.assign_manager` are unchanged.

**Handled after the review:**
- **A-1:** §2 corrected.
- **A-2:** the template test now asserts that a dry run without `task.assign` writes nothing.
- **A-3, B-1, B-2:** §4 qualified.
- **B-3:** stale docblock in `ProjectsPmLessReport` updated.
- **B-1** is filed as an open defect: bulk project update must route `manager_id` through `ProjectPmAssignment` or refuse it.

**Not handled (Low):**
- **A-4:** unrouted controllers that create tasks without the new check. A tripwire is proposed.

**Re-review scope.** Changes made after the review hashes, which a re-review should cover:
- `Api/WorkTemplateController.php`: one redundant `array_values()` removed (PHPStan).
- The new test file: one assertion added.
- `ProjectsPmLessReport.php`: docblock only.
- Report 114.
