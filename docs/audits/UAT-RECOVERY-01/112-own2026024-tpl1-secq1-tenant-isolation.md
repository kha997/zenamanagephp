# OWN-2026-024 TPL-1 and SEC-Q1 — template catalogue and security report bound to the reader's company (local)

Status: **implemented and verified locally; committed as `b3273a47c` (TPL-1) and `36940f769` (SEC-Q1 + 09l test), documents `9943a9298`; pushed to PR #422 (Draft) on Owner instruction 2026-12-03.** Owner decision: `TPL1_SECQ1_LOCAL_REPAIR_APPROVED` (2026-12-03). No push, merge, deploy, production access, H0, `production:rbac` on any real database, new permission grant or real-data change. Gate 3 is not approved by this report.

Tree: `integration/uat-recovery-s1-s4d`, baseline `f4863b4e7c9c9d81cd2442b30f4d0db69e14ad0f` (PR 422 head, GitHub CI 37/37 green at that SHA) plus the change described here (originally an uncommitted diff, now the commits named above). The 13 commits up to the baseline are not re-run except where the final-tree suites below cover them.

## 1. Summary

| Item | Before | After |
|---|---|---|
| **TPL-1** `templates` (`Src\WorkTemplate`): `api/templates/{id}` show / update / delete / versions / apply and `api/v1/work-template/templates` index / store / show / update / delete | The table had **no company column**. Any authenticated user of any company could read, change and soft-delete every company's templates and see them listed. `api/templates/{id}` carried only the parameterless `rbac` gate: a user **without any template grant** could change a template (RED: `PUT /api/templates/{id}` → 200). Name uniqueness pointed at a column that does not exist (no effect on SQLite, SQL error on MySQL). | Templates belong to a company (new nullable `templates.tenant_id`, filled from the creator's company). Every action takes the company from the authenticated user and requires the real, unrevoked `template.view` / `create` / `edit` / `delete` / `apply` grant. A template of another company, or of none, answers exactly like a missing one (404, same body), and nothing is written. Names are unique inside one company. |
| **SEC-Q1** `api/auth/security/overview`, `metrics`, `export-report` (`auth.security.read`) | Counted users and `audit_logs` of **all companies**; figures cached under global keys, so one company's reading fed another's (RED: A's overview showed 8 users instead of 2, threat level `Critical` instead of `Minimal` once B had events). | Every count, rate, trend and the exported summary covers only the reader's company (`users.tenant_id`, `audit_logs.tenant_id`); cache keys carry the company; a `tenant_id` parameter is ignored; a reader without a company, or whose request context names another company, gets 403. Events without a company are counted for nobody. No platform-wide report is opened. |

## 2. Reachable paths checked

| Path | Before | Now |
|---|---|---|
| `GET/PUT/PATCH/DELETE api/templates/{id}`, `GET api/templates/{id}/versions`, `POST api/templates/{id}/apply` → `Src\WorkTemplate\Controllers\TemplateController` (registered before, and so shadowing, `ProjectTemplateController`'s `{template}` routes) | global `Template::find`; parameterless gate only | company + grant + scoped lookup (§3) |
| `GET/POST api/v1/work-template/templates`, `GET/PUT/PATCH/DELETE api/v1/work-template/templates/{template}` | `rbac:template.*` gate but global lookups and list | same as above |
| `api/v1/work-template/templates/{id}/{duplicate,export,versions,versions/{v}/activate,apply,preview,validate}`, `search/templates`, `system/statistics`, `templates/meta/*`, `templates/import` | routed to methods `TemplateController` does not have → error before any query | unchanged; pinned: never 2xx, nothing written. **Must not be implemented without the company binding.** |
| `POST api/templates`, `POST api/templates/apply`, `GET api/templates`, `GET api/templates/category/{c}` → `ProjectTemplateController` (`project_templates`) | mutations type-hint an un-imported `Request` → fail before running; reads list the seeded global project-template catalogue | unchanged (not tenant data; seeded by `ProjectTemplateSeeder`); mutations pinned never 2xx. **Owner option, §7.** |
| `TemplateService::applyTemplate` (service) | `findOrFail` by id | also refuses when the template's company is not the project's company |
| `ApplyTemplateRequest` (src and app) template lookup used in validation | global | scoped to the user's company. **Not a protection today:** the app copy is unused and the src copy reads `route('templateId')`, which is null on the only live apply route (`{id}`), so the lookup never runs (independent review finding 1). Kept as hardening only. |
| `api/zena/work-templates*`, `app/work-templates*`, `api/v1/work-templates*`, `api/work-templates*` (other template families) | already company-bound (`work_templates.tenant_id`; CWT-1, WTPT-1) | unchanged |
| `api/auth/security/{overview,metrics,export-report}` | all companies | reader's company only |
| `api/auth/security/{events/timeline,failed-logins,suspicious-activities,user-status,recommendations,alerts}` | call service methods that do not exist → 500, no data | now refuse a reader without a company (or whose context names another) **before** the service call (review finding 3); otherwise still 500; pinned never 200. **Must not be implemented without passing the reader's company.** |

## 3. Changes

- `database/migrations/2026_12_03_100000_add_tenant_id_to_templates_table.php` (new): nullable `tenant_id` + index `(tenant_id, deleted_at)`; backfill `tenant_id = creator's users.tenant_id`; a row whose creator is unknown, deleted or without a company stays NULL and is reachable by nobody. `down()` drops the index and column; no other data changes. Additive, reversible.
- `src/WorkTemplate/Controllers/TemplateController.php`: `refusal()` (401 unauthenticated; 403 without a company, when the request context names another company, or without the action's grant via `User::hasPermission`, which applies durable revocations), `companyOf()`, `ownTemplates()`; every lookup and the list use `ownTemplates()`; `store` passes the user's company.
- `src/WorkTemplate/Services/TemplateService.php`: `createTemplate(array $data, string $userId, string $tenantId)` sets the company with `forceFill` (not mass assignable) and fails closed on an empty company; `applyTemplate` refuses a template of another company than the project's.
- `src/WorkTemplate/Requests/CreateTemplateRequest.php`, `UpdateTemplateRequest.php`: `template_name` unique within the user's company among non-deleted templates (was `unique:templates,name`, a non-existent column). A global rule would have told one company the names of another's templates.
- `src/WorkTemplate/Requests/ApplyTemplateRequest.php`, `app/Http/Requests/ApplyTemplateRequest.php`: template lookup scoped to the user's company.
- `src/WorkTemplate/Models/Template.php`: docblock for `tenant_id` only.
- `app/Http/Controllers/Api/SecurityDashboardController.php`: `readerCompany()` / `notACompanyReader()`; every helper takes the company explicitly (no controller state, so a reused controller instance cannot carry one request's company into another); `users()` / `events()` filter by it; cache keys `name:company`.
- Same controller, after the independent review: the six endpoints without an implementation call `readerCompany()` first.
- `database/migrations/classifications.json`: the new migration classified `expand` (deploy gate GAP-115 M-1).
- `app/Services/SecurityMonitoringService.php`: `generateSecurityReport(int $days, string $tenantId)`; all four counts filtered; fails closed on an empty company (the controller previously passed `include_details` as a second argument that the method ignored).
- Tests: new `tests/Feature/Recovery/UatRecovery09lTpl1SecQ1TenantIsolationTest.php` (16 tests); `tests/Feature/TemplateControllerTest.php` fixtures now create templates in the test user's company (contract change: a template without a company is reachable by nobody).

## 4. Tests — RED / GREEN and mutation

Synthetic companies A and B (factory tenants, `example.test` users); canonical roles from the `production:rbac` seeding command run **inside the PHPUnit test database only**, as 09k does.

| 09l test | Proves |
|---|---|
| `test_a_foreign_template_looks_missing_on_every_route_and_nothing_is_written` | 10 read/update/delete/versions/apply calls on B's template from A: same 404 shape as an absent id; template tables and `audit_logs` unchanged |
| `test_the_list_shows_only_the_readers_company_whatever_the_request_says` | list, with `tenant_id`, `search`, `is_active` parameters: only A's |
| `test_a_new_template_belongs_to_the_creators_company_not_to_the_requested_one` | body `tenant_id` = B ignored; B cannot read it |
| `test_the_owner_keeps_full_use_of_their_own_templates` | owner reads, versions, updates, applies (tasks created) and deletes their own |
| `test_a_template_of_the_readers_company_cannot_be_applied_to_another_companys_project` | refused (422/403), nothing applied |
| `test_missing_and_revoked_template_grants_are_refused_and_nothing_changes` | never held, role removed, code durably revoked: 403 on both route families, nothing changes |
| `test_a_user_without_a_company_cannot_reach_any_template_through_the_header` | company-less user + `X-Tenant-ID: B`: refused, nothing leaks or changes |
| `test_a_template_without_an_owning_company_is_reachable_by_nobody` | NULL-company row: 404 for A and B, not deleted |
| `test_template_names_are_unique_inside_a_company_only` | B's name does not block A (no oracle); duplicate inside A → 422 |
| `test_the_service_refuses_to_apply_a_template_outside_its_company` | service-level guard; create without company throws |
| `test_template_routes_without_an_implementation_never_answer_200_nor_write` | 9 dead template routes pinned |
| `test_the_security_report_counts_only_the_readers_company` | exact A figures; unchanged after B's flood, B reading first (cache) and `tenant_id=B`; B sees B's |
| `test_events_without_a_company_are_not_counted_for_any_company` | NULL-company events ignored |
| `test_missing_and_revoked_security_grants_and_users_without_a_company_are_refused` | never held / role removed / revoked → 403; company-less with or without header → refused |
| `test_security_endpoints_without_an_implementation_never_answer_200` | 6 dead endpoints pinned |
| `test_the_controllers_hold_the_company_boundary_even_without_the_tenant_middleware` | both controllers called directly, bypassing middleware: header/context/query cannot choose a company |

- **RED** (baseline `f4863b4e7` + only the migration and this test, in a temporary worktree): **16 tests, 10 failing** (1 error, 9 failures); the 6 passing ones are regression pins. `evidence/own024-tpl1-secq1-red-run.txt`.
- **GREEN** on this tree: 16/16 (222 assertions), plus `TemplateControllerTest`, `Unit/TemplateTest`, `Api/AuthSensitiveRoutesProtectionTest` (136 tests, 0 failures).
- **Mutation:** 21 injected guard removals (unscoped list/show/update/delete/apply/versions, company from header, grant check dropped, role-name bypass, body company on create, NULL-company rows visible, service apply guard, global name rule, unscoped user/event counts, shared cache, unscoped report, company from query string, company-less reader, NULL-company events in dashboard and report): **21/21 caught**. Same evidence file.

## 5. Final-tree verification

See §8.

## 6. Independent review

See §9.

## 7. Open items and Owner options (not decided here)

| ID | Item | Note |
|---|---|---|
| TPL-Q1 | `ProjectTemplateController` (`project_templates`): a global, seeded project-template catalogue readable by every signed-in user; its create/apply/update/delete never run (un-imported `Request`; update/delete shadowed). | Keep global read-only, retire, or make per company. Becomes Critical if the import is "fixed" without a company column. |
| TPL-Q2 | Dead v1 template routes (duplicate, export, version create/activate, apply, preview, validate, search, statistics, import). | Retire or implement with the company binding. |
| TPL-INV | Production inventory (read-only, separate authorization): number of `templates` rows whose creator has no company or was deleted — after this migration they are reachable by nobody. | Pre-release check. |
| SEC-Q2 | Six security endpoints without a service implementation; a platform-wide security report for Platform Operators. | Design separately with a dedicated grant (Owner: not opened in this round). |
| TPL-L1 | `ApplyTemplateRequest` `phase_mapping.*.project_phase_id` uses a company-unbound `exists` rule: a foreign phase id and a non-existent one give different 422 messages (existence oracle on ULIDs); request validation runs before the grant check (422 instead of 403, own-company data only). | Low, pre-existing (review finding 2); not changed here. |
| SEC-I1 | `last_security_scan` cache key is shared by all companies (a timestamp, no company data). | Info (review finding 4). |
| SEC-Q3 | Security events written with `tenant_id = NULL` (e.g. failed logins before a user is known) are now counted for no company. | Whether such events should be attributed to a company is a design question. |

## 8. Final-tree verification results

Run on the final working tree (baseline `f4863b4e7` + 16 changed/new files), 2026-12-03, after the review follow-ups.

| Check | Result |
|---|---|
| Recovery suite on MySQL 8.0.46 (`scripts/ci/recovery-mysql`, docker tmpfs, local only) | **365 listed, 365 executed, 0 failed, 0 skipped** (349 before + 16 of 09l) |
| `TemplateControllerTest`, `Unit/TemplateTest`, `Api/AuthSensitiveRoutesProtectionTest` on MySQL 8.0.46 | 123 tests, 0 failures (name rule now valid on MySQL) |
| TPL-1 migration on MySQL 8.0.46 | fresh 0; rollback 0 (column gone); 4 synthetic rows → re-up 0; backfill: A-creator → A, B-creator → B, company-less creator → NULL, no creator → NULL; rollback with rows 0 (rows kept, column gone); re-up 0 |
| SQLite `tests/Feature` (all directories) | 3260 tests, 0 failures, 34 skipped |
| SQLite `tests/Feature/Api` / `tests/Architecture` / `tests/Integration` / `tests/Feature/Security` | 825 / 26 / 31 / 2, 0 failures |
| SQLite tenant-related filter (`TenantIsolation|Isolation|UatRecovery09|Tenant`) | 579 tests, 0 failures, 4 skipped |
| SQLite `tests/Unit` | 960 tests, 5 failures — all `EvidenceFreshnessLiveCheckTest`, the known pre-existing set (unchanged since the baseline) |
| PHPStan | no errors |
| deptrac | 0 violations (3 skipped, pre-existing; no skip added) |
| ssot:lint, docs-lint, owner-governance-lint, mysql-claim lint, duplicate imports | pass |
| composer audit / validate; npm audit | no advisories; valid; 0 vulnerabilities (`ws` override kept) |
| Browser tests | none relevant: no view or Dusk test calls `api/templates*`, `api/v1/work-template/*` or `api/auth/security/*`; Dusk not run locally |

## 9. Independent review result

`INDEPENDENT_REVIEW` by a separate, read-only agent session (not the implementer), on `f4863b4e7` + this uncommitted diff, 2026-12-03: **approved — no Critical, High or Medium finding.** It re-derived the route list, traced every live path to `templates` / `template_versions` and the security figures, checked the MySQL 8 backfill SQL (`UPDATE … SET tenant_id = (SELECT users.tenant_id FROM users WHERE users.id = templates.created_by LIMIT 1)`, no error 1093) and rollback, and re-ran 09l 16/16, `TemplateControllerTest` 15/15, `AuthSensitiveRoutesProtectionTest` 97/97, `Unit/TemplateTest` 11/11, `WorkTemplateRouteMountingLawTest` 2/2 on SQLite. It did not reproduce the RED or mutation runs.

| # | Severity | Finding | Disposition |
|---|---|---|---|
| 1 | Low | `ApplyTemplateRequest` scoping is inert (unused app copy; src copy reads a parameter the live route does not have); overstated in the brief | report corrected (§2); kept as hardening |
| 2 | Low, pre-existing | phase-id existence oracle in `ApplyTemplateRequest`; validation before grant check | open, TPL-L1 (§7) |
| 3 | Low, latent | six unimplemented security endpoints did not bind the company | **fixed** (company check before the service call; covered by the direct-controller test) |
| 4 | Info | shared `last_security_scan` key | open, SEC-I1 |
| 5 | Info | `up()` skips when the column exists but `down()` drops it; no FK to `tenants` | accepted (theoretical; nullable column without FK by design) |

The review was bound to the working tree at that time; the post-review changes are finding 3, the migration classification, and two PHPStan `nullsafe.neverNull` corrections (`?->` → `->` before `??`) in the new code. All are covered by the final-tree run in §8.
