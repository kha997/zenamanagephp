# OWN-2026-024 High findings — ILOG-1, WTPT-1, CWT-1, CR-1, BLK-1, DASH-1, BLK-2 (local repair)

Status: **implemented locally; uncommitted.** No commit, push, merge, deploy, production access, H0, `production:rbac` against a real database, new permission grant, migration, route change or Gate self-approval.

> Note (2026-12-02): the BLK-2 repair of this report was independently reviewed, extended (symlinked company folder, exporter scoping, TNT-HDR-1) and re-verified in `111-own2026024-blk2-security-closure.md`; §5's "not independently reviewed" and §6's export items are superseded there.

Authorization: after the report of 109 the Owner chose in chat on 2026-12-01 to repair the High group. A runtime probe then showed BLK-1 to be far larger than recorded; the Owner chose in chat the same day to repair the whole bulk create/edit/delete group. After the independent review confirmed BLK-2 (cross-company download of exports), the Owner chose in chat on 2026-12-02 to repair it too ("Sửa luôn BLK-2"). **O-8 / O-2 (the parameterless `rbac` gate) is a business decision and is not changed.**

## 1. What was wrong (probed on the unrepaired tree)

Evidence: `evidence/o17h-high-probe.txt`, `evidence/o17h-high-red-run.txt`. A and B are two synthetic companies.

| ID | Severity as probed | Who in A | Against B |
|---|---|---|---|
| **BLK-1** | **Critical** | the company Owner (`auth.bulk.manage`) | created a user in B with `users.role = super_admin` and an SSO subject binding; **changed the password and email of B's Owner**; **deleted** that account; created a project in B |
| **ILOG-1** | **Critical** | a user passing the parameterless gate (legacy role name; also the seeded `super_admin`) | listed B's interaction logs; **added, changed and deleted** them. The "creator or admin" and approval checks always answered yes |
| **WTPT-1** | **Critical** | seeded **Project Manager** | **read and changed** B's template tasks and progress |
| **CWT-1** | High | PM / legacy role name | renamed and **hard-deleted** B's core work templates (the response then failed with 500); an error message returned B's template data; the legacy routes needed no template permission |
| **CR-1** | High | legacy role name + `change_request.create` (the seeded PM alone is stopped by the gate) | created a change request against B's project |
| **BLK-2** | High | the company Owner | downloaded B's project export through `api/auth/bulk/download/{name}` (any file in the shared export folder; the exporters name files by timestamp) |
| **DASH-1** | High | `users.role` values | project context answered any same-company project with its budget; `system_admin` / project-list and task/RFI figures covered projects the user takes no part in. No cross-company read was shown |

The probe ran on SQLite. On MySQL two of the **reads** above fail for everybody for unrelated reasons (§6): template-task responses for a task that has a phase, and the dashboard project list. The writes and the other reads do not depend on that.

Correction to earlier reports: 107 §8.2 states that bulk user creation already forced the tenant. **It did not**: a request-supplied `tenant_id` was used.

## 2. Rules applied

| Area | Rule |
|---|---|
| Company | always the authenticated actor's; never a request value |
| Foreign / deleted-project ids | answered like missing ids (404; 422 for a project, task or phase id in a request body), nothing written. Dashboard status codes are the exception (§4) |
| ILOG-1 (`app/Support/InteractionLogTenantBoundary.php`) | a log belongs to a company through its live project; a row stamped with another company is unreachable. Update/delete: creator or `interaction_log.approve`. Approve: that code |
| WTPT-1 | the URL project must be the company's live project; `phase_id` must belong to it |
| CWT-1 | templates scoped by `tenant_id` and not soft-deleted; every action needs its `template.*` code (also on legacy routes); names unique per company |
| CR-1 | `project_id` must be a live project of the company |
| BLK-1 | field allow-lists; no email/password/tenant/role/SSO writes through bulk update; accounts with a privileged role need canonical Owner authority; no self-delete or self-deactivation; Platform Operator accounts untouched; bulk user delete no longer reads a cache keyed by bare ids |
| BLK-2 (`app/Support/BulkExportFiles.php`) | the download route serves only files of the caller's own company folder `storage/app/exports/bulk/{company}/`; a name is a plain name (no path, no hidden file), a symlink leaving the folder is refused, anything else is a 404 like a missing file; the bulk exporter writes there with a random part in the name. The shared `exports/` folder is never served |
| DASH-1 (`app/Support/DashboardProjectScope.php`) | `project.view` **and** (current PM or active participant); canonical Owner authority sees the whole company; `users.role` only selects widgets |

## 3. Behaviour changes to accept before release

1. **Interaction logs:** only the creator or an `interaction_log.approve` holder changes or deletes a log. In the seed that code belongs to Project Manager only, **not** to `super_admin` (see ILOG-Q1). The list without `project_id` answers 422 (was 500). Who may read and create inside a company is unchanged.
2. **Core work templates:** legacy routes now need `template.*`. `site_engineer` holds create/edit but not view.
3. **Bulk users:** email and password can no longer be changed in bulk; disallowed fields refuse the row (create ignores them). Projects created in bulk get no PM from the row; bulk project edit refuses `tenant_id`, `created_by`, `id`. The service requires an authenticated user (the existing bulk service tests now sign in).
4. **Export downloads:** only files written by the bulk exporter into the company folder can be downloaded; the task and project exporters (`api/tasks/bulk/export`, `api/projects/bulk/export`) keep writing to the shared folder and are no longer reachable through this route (their `download_url` pointed at a path that is not served anyway).
5. **Dashboard:** users without `project.view`, non-participants, and `users.role = system_admin` without Owner authority see fewer projects. Design lead, QC and other roles no longer get company-wide task/RFI figures.

## 4. Tests

New, group `uat-recovery-09`: 09d (ILOG-1), 09e (WTPT-1), 09f (CWT-1), 09g (CR-1), 09h (BLK-1), 09i (DASH-1), 09j (BLK-2), shared fixtures `tests/Traits/RecoveryTenantFixtures.php`. 09d–09f carry a route-coverage test.

| Run | Result |
|---|---|
| Final 09d–09i against the runtime as committed (`evidence/o17h-high-red-run.txt`) | 46 tests: **36 failed**, 10 passed (route coverage and behaviour that already worked); runtime restored and checksum-verified |
| 09j (BLK-2, 6 tests) against the unfixed route | 3 of the 5 tests it had then failed (the download served the shared folder and another company's file); the other two pin the new helper |
| Mutation testing of BLK-2 (8 injected defects) | 7 caught after one test was added; the survivor (trusting the request's company header) is blocked earlier by the tenant middleware, which answers non-200 for a foreign header |
| Mutation testing (76 injected defects across all six repairs) | first pass 71 caught; the 5 survivors were weak interaction-log service and deleted-project tests, strengthened; **76/76 caught**, run again on the final tests |
| First MySQL 8 run | **7 of the new tests failed** although SQLite passed: a fixture ordering by a column the role pivot does not have, and the pre-existing missing-column and phase-response defects of §6. Tests corrected; no runtime file changed for this |

Existing tests changed, and why:

| Test | Change |
|---|---|
| `BulkOperationsTest`, `BulkOperationsNoAuthTest` | sign in the test user: the service no longer acts anonymously (the "no auth" file name is now historical) |
| `BulkOperationsSimpleTest`, `BulkOperationsNoAuthTest` tenant-isolation case | **inverted**: it pinned creating a user in another company |
| `DashboardApiTest`, `DashboardRoleBasedServiceTest` | fixtures grant the canonical `project.view` |
| `AuthSensitiveRoutesProtectionTest` | the planted download file moves into the company folder |
| `UatRecovery07fG1PolicyControlTest` | the role-name inventory shrinks by the two removed `users.role` project grants |

Dashboard status codes for another company's project stay as GAP-052 and the integration suite pin them (403, 404 on switch, empty context). A first version answered 422; it was reverted rather than rewriting those contracts.

## 5. Independent review

One fresh-context, read-only reviewer: **APPROVE for the six surfaces as scoped**; no Critical or High left in the repaired create, update, delete and read paths. It ran nothing. Its verdict was CHANGES_NEEDED only if the whole bulk controller counted as in scope, because of BLK-2, which is now repaired.

| Reviewer finding | Disposition |
|---|---|
| **High — BLK-2:** `GET api/auth/bulk/download/{filename}` serves any file in the shared export folder; the file name of another company's export is a timestamp | **Confirmed at runtime** (company A's Owner downloaded company B's project export, 200). Pre-existing; **fixed after the Owner's approval** (§2); **the BLK-2 repair was not independently reviewed** |
| Medium: an integration test contradicted a first version of DASH-1 | already reverted (§4) |
| Medium: a client-approved log keeps approval when edited | pre-existing; currently latent because approval itself always fails (§6); ILOG-Q2 |
| Low: interaction-log update revealed whether a task id exists | **fixed**, test added |
| Low: dashboard alerts are not filtered by project; bulk task status still caches by bare task ids (existence oracle, no write); bulk operation status has no company binding | recorded, not changed |
| Low: several tests could pass vacuously | **tightened**; the follow-up exposed the missing-column defects of §6. These last test changes were not re-reviewed |

## 6. Found, not repaired

| Item | Detail |
|---|---|
| Exports (after BLK-2) | `api/projects/bulk/export` and `api/tasks/bulk/export` still write timestamp-named files into the shared folder (two exports in the same second overwrite each other; nothing serves them now); the bulk exporter cannot run (no spreadsheet library), its queries are unscoped by company and **must be scoped before the library is ever added**; its `download_url` names `api/v1/bulk/download`, a path that does not exist (the route is `api/auth/bulk/download`) |
| Interaction logs | approve, export, client-visible and task-list routes name methods that do not exist (500); `api/projects/{p}/interaction-logs` fails on an integer cast; **approving a log through the service fails for everybody** (invalid event name, rolled back); editing the text of a client-approved log would keep the approval |
| **MySQL-only failures SQLite hides** | any template-task response for a task with a phase answers 500 (a SUM string where an int is declared); the dashboard project list selects `progress_percentage` and `budget`, which do not exist (500); the project-manager overview counts overdue tasks by a missing `due_date`. SQLite reads an unknown quoted column as text, so CI's SQLite suites cannot catch this class |
| Template tasks | `search/tasks` and both statistics routes answer 500; toggle answered 500 in the probe; a phase planted earlier from another project is still eager-loaded by name |
| Core work templates | the table lacks columns the code expects: list with rows, show, create, duplicate answer 500; update and delete **write and then answer 500**; delete is a hard delete that cascades to versions. **Repair or retire** is an Owner decision; `api/zena/work-templates` is the working API |
| `Src` template catalogue | `templates` has no company column (TPL-1, open) |
| Bulk | export and import cannot run (spreadsheet library not installed) and **export has no company filter** — it must be scoped before the library is ever added; `assign-users-to-projects` writes nothing but reveals whether a user id exists; `manager_id` in bulk project edit is not checked; bulk create echoes the submitted row, password included, in its error list |
| Dashboard | the service's own overview names a model that does not exist (two legacy roles); task figures filter a `category` column and RFI figures a `discipline` column that do not exist (error on MySQL, empty on SQLite) for design lead, QC and site engineer; alerts are the user's own notifications and are not filtered by project; another company's project id answers differently from a missing one (existence only, pinned by GAP-052); other dashboard surfaces (`api/v1/dashboard/widgets/{id}/data`, project-manager statistics) were not reviewed for project-level visibility |
| Bulk (other) | two Owners removing each other in concurrent requests is not guarded; `test_can_bulk_create_tasks` in the two excluded performance-group files fails before and after this change |

## 7. Owner questions and open authorizations

| ID | Question |
|---|---|
| **ILOG-Q1** | Should the company Owner (and others) hold `interaction_log.*`? Today the seeded Owner may read and create through the gate but only change their own logs |
| **O-8 / O-2** | Unchanged: seeded Project Manager and Member are rejected by the parameterless gate on interaction logs, v1 change requests and others, while legacy role names pass |
| **CWT-Q1** | Repair or retire the core work-template API |
| **ILOG-Q2** | Should editing a client-approved log clear the approval? |

## 8. Production

If a deployed environment ran the earlier code, this repair neither detects nor restores tampering. Add to the read-only inventory (needs authorization): users created or changed by bulk requests, especially across companies, with `users.role`, `oidc_*` or `saml_*` set; password or email changes without a matching reset; users and projects soft-deleted by bulk requests; interaction logs whose company differs from their project's; access-log entries for `api/auth/bulk/download` requests (a download of another company's export would have been served); change requests whose company differs from their project's; access-log entries for work-template and template-task requests against another company's ids. **If BLK-1 was reachable in production, treat it as a possible account-takeover incident.**

## 9. Results

Final full run after the last runtime change (BLK-2).

| Check | Result |
|---|---|
| Full Recovery, isolated official `mysql:8.0.46` (`scripts/ci/recovery-mysql`), final tree incl. BLK-2 | **333 listed, 333 executed, 0 skipped, 0 failed, 0 mapped to a baseline**. 333 = 281 + 52 new. (A first run before BLK-2 found 7 failures in the new tests; see §4) |
| Recovery on SQLite | 327 tests before BLK-2: 0 failures, 1 skipped (the MySQL-only concurrency test); 09j alone 6/6 |
| Zena RBAC/tenant invariants | MySQL 18/18 isolated files, exit 0; SQLite exit 0 (1302 assertions, 1 skipped, 40 warnings from the missing local `.env`) |
| SQLite Feature (includes Recovery and the export tests), final tree | 2415 tests, 0 failures, 34 skipped |
| SQLite `tests/Feature/Api` / Security / Integration / Architecture | 825 / 2 / 31 / 26, all OK |
| SQLite Unit | 960 tests, 5 failures: the known, pre-existing `EvidenceFreshnessLiveCheckTest` cases |
| Excluded performance group, two bulk files | 18 tests, 2 failures (`test_can_bulk_create_tasks`), identical before and after (§6). Backup test classes excluded locally, as before. Browser tests not run |
| PHPStan; `composer ssot:lint`; SSOT test lint and baselines; docs, owner-governance, gate-ordering, MySQL-claim, domain-ownership lints; `git diff --check` | all exit 0 |
| Code style | no new finding in any changed file |
| `composer audit` / `validate` | no advisories / valid |

## 10. Changed files and commit plan

New runtime: `app/Support/InteractionLogTenantBoundary.php`, `app/Support/DashboardProjectScope.php`. Modified runtime (none carried earlier uncommitted work): `BulkOperationsService`, `DashboardRoleBasedService`, `RoleBasedWidgetDataCalculator`, `Api DashboardRoleBasedController`, `Src InteractionLogs` controller/request/service, `Src WorkTemplate` `ProjectTaskController` and its two requests, `Src CoreProject` `WorkTemplateController` and its store/update requests, `StoreChangeRequestRequest`.

New tests: 09d–09i and `tests/Traits/RecoveryTenantFixtures.php`. Changed tests: `BulkOperationsTest`, `BulkOperationsNoAuthTest`, `BulkOperationsSimpleTest`, `DashboardApiTest`, `DashboardRoleBasedServiceTest`, `UatRecovery07fG1PolicyControlTest` (this one also carries earlier uncommitted Gate 3 work).

BLK-2 files: `app/Support/BulkExportFiles.php` (new), `Api BulkOperationsController`, `ImportExportService`, test 09j, `AuthSensitiveRoutesProtectionTest`.

Documentation: this report, `evidence/o17h-high-probe.txt`, `evidence/o17h-high-red-run.txt`, notes in 107 and 108, the decision register.

Commit plan: 108 §10 plus 109 §10 give commits 1–5 and the BSL-1 commit. Add, after BSL-1 and before the documentation commit, **`fix(security): bound interaction logs, template tasks, core work templates, change-request create, bulk operations and role dashboards by company (ILOG-1, WTPT-1, CWT-1, CR-1, BLK-1, DASH-1)`**, or one commit per finding (each is independent of the others and depends only on `ComponentTenantBoundary` from commit 4). The documentation commit also carries this report and its evidence. None created.
