# OWN-2026-024 BLK-2 security closure — export/download inventory, TNT-HDR-1, independent review (local)

Status: **implemented and verified locally; uncommitted.** Owner decision: `BLK2_SECURITY_REVIEW_AND_COMPLETION_APPROVED — LOCAL_ONLY` (2026-12-02). No commit, push, merge, deploy, production access, H0, new permission grant, migration, route change or real-data change.

Tree: `integration/uat-recovery-s1-s4d`, HEAD `0c24009c769dc97a8f392a3649aead4208988223` (PR 422 head) plus the uncommitted work of 107–110 and this report. Backup taken before any edit: `~/zenamanage-backups/2026-12-02-own024-preblk2closure/` (`head.txt`, `status.txt` 93 lines, `tracked.patch`, `untracked.tgz`), made like the earlier `2026-12-01-own024-*` backups.

## 1. Summary

| Item | Result |
|---|---|
| BLK-2 patch of 110 | **independently reviewed** (§6); one further gap found and fixed: a company folder replaced by a link to another company's folder was served |
| **TNT-HDR-1 (new, found here)** | `tenant.isolation` placed a user **without a company** (`users.tenant_id` NULL) in whatever company `X-Tenant-ID` named. Probed with synthetic data: such a user holding a role read company B's project list (`/api/zena/projects`, `/api/projects`) and exported B's projects. **Fixed** at the middleware: the header may only confirm the user's own company |
| Same-class export gaps | `ExportController` file names collided within a second across companies; its `download_url` named an unserved (or, on a public disk, unauthenticated) path; the bulk exporter's queries ignored the company and its `download_url` named a route that does not exist and leaked the server path. **Fixed** |
| Dead exporters / downloads | not revived; each pinned by a test that it never answers 200 (§2, §5) |
| Tests | new 09k (16 tests) with RED/GREEN; 21 injected boundary defects: **19 caught**, 2 explained (§4) |
| MySQL 8.0.46 full Recovery | **349 listed, 349 executed, 0 failed, 0 skipped** (§8) |

## 2. Inventory of HTTP-reachable export and download paths

Route list from `php artisan route:list` on this tree (1316 routes) plus a read of every route file that is loaded. "Company" = where the company is decided; "ownership proof" = why the file or rows are the caller's.

| Path | Registered | Gate | Company decided | Storage | Public URL | Who can use it | Ownership proof | Status |
|---|---|---|---|---|---|---|---|---|
| `GET api/auth/bulk/download/{filename}` → `BulkOperationsController::downloadFile` | yes | `auth:sanctum`, `tenant.isolation`, `rbac`, `rbac:auth.bulk.manage` | controller: `$request->user()->tenant_id` → `BulkExportFiles::resolve` | `storage/app/exports/bulk/{company}/` | none (not under `public/`) | holders of `auth.bulk.manage` (seeded: company Owner) | the file is a regular file in the **real** folder of the caller's company (symlinked file or folder refused); plain name only | **fixed** (110 + §3) |
| `GET api/auth/bulk/export/{users,projects,tasks}` → `ImportExportService` | yes | same | service: `Auth::user()->tenant_id`; `filters.tenant_id` ignored; tasks also by project company | same company folder, random name | none; `download_url` = the route above | same | rows filtered by the caller's company | **fixed**; **blocked**: spreadsheet library absent → 400 before any row is read |
| `GET api/auth/bulk/template/{type}` | yes | same | same | same | same | same | empty template | **blocked** (400, library absent) |
| `api/v1/bulk/download/{filename}` | **no** (`routes/legacy/api_v1.php` is not loaded) | — | — | — | — | nobody (404) | — | pinned not-200 |
| `POST api/tasks/bulk/export`, `POST api/projects/bulk/export` → `ExportController` | yes | `auth:sanctum`, `tenant.isolation`, `rbac` (parameterless gate, O-8) | controller: the user's own company, which must equal the middleware context, else 403 | default disk `exports/` (local: `storage/app/exports`), random name | **none**: `download_url` is now `null` (no route serves this folder) | anyone passing the parameterless gate | rows filtered by company and projected by `ExportTenantProjectionService` (existing tests) | **fixed** (company binding, collisions, URL); **open**: no authenticated download exists (§7) |
| `Web TaskBulkController::downloadExport`, `Web ProjectBulkController::downloadExport` | **no** | — | — | read shared `exports/` by name | — | nobody | none | pinned unrouted (unsafe if ever routed) |
| `Web DocumentManagementController::download` | **no** | — | — | globs `documents/{tasks,projects}/*/<name>` of every company | — | nobody | none | pinned unrouted (unsafe if ever routed) |
| `ReportingController::downloadReport` (`api/reports/download/{filename}`) | **no** (commented out; class absent) | — | — | — | — | nobody | — | pinned unrouted |
| `api/integrations/storage/{upload/*, s3/{path}, gcs/{path}, s3/url/{path}, gcs/url/{path}}` → `CloudStorageController` | yes | `auth:sanctum`, `tenant.isolation`, `rbac` | **none** (any object path, no company prefix) | S3 / GCS | signed URLs | — | none | **dead**: the controller type-hints a `Request` class it never imports, every action fails before running; pinned: never 200, nothing signed, written or deleted. **Owner option CST-Q1** |
| `api/performance/cdn/url/{path}`, `api/performance/cache/key/{key}` | yes | same | — | — | — | — | — | **dead**: methods do not exist; pinned |
| `api/drawings/{drawing}/download` | yes | — | — | — | — | — | — | dead: method does not exist |
| `api/v1/interaction-logs/export` | yes | — | — | — | — | — | — | dead (110 §6); covered by 09d |

Id-bound exports and downloads (record looked up by id, file or stream built server-side, no client file name): documents (`api/documents/{id}/download`, `api/v1/documents/{id}/download`: company-filtered lookup + `download` policy), treasury evidence attachments, contract / BOQ / certificate / CRM-quote PDFs, payroll and P&L exports, treasury report export, `operator/reports/export`, work-instance export and bundle, template package and v1 template export, permission-matrix export, dashboard-customization export (own user), portal quote PDF (portal auth), security report (inline JSON, see §7). A read of each lookup shows a company filter on the authenticated user's company; **these were not re-audited in depth here** and are not part of BLK-2.

## 3. Changes (this session)

| File | Change |
|---|---|
| `app/Http/Middleware/TenantIsolationMiddleware.php` | TNT-HDR-1: a non-empty `X-Tenant-ID` must equal the user's company; a user without a company sending it gets 403 `TENANT_INVALID` (without it: 400 `TENANT_REQUIRED`, unchanged) |
| `app/Support/BulkExportFiles.php` | refuse a company folder whose real path is not exactly `realpath(exports/bulk)/{company}`; `downloadUrl()` |
| `app/Http/Controllers/Api/BulkOperationsController.php` | export/template answers carry `filename` and the real download route; the absolute server path (`filepath`) is no longer returned |
| `app/Services/ImportExportService.php` | exports scoped to the actor's company (users, projects; tasks by task and project company); refuse without a company actor or without the spreadsheet library **before** reading rows; `exportToExcel` protected and correctly typed |
| `app/Http/Controllers/Api/ExportController.php` | company = user's own, cross-checked with the middleware context (else 403, nothing written); random file names; `download_url` null |
| `tests/Feature/Recovery/UatRecovery09kBlk2ExportDownloadClosureTest.php` | new (§4) |
| `tests/Feature/Recovery/UatRecovery09dIlog1InteractionLogIsolationTest.php` | reviewer Low #2: the approval-refusal assertion pins the exact refusal message (was a substring that matched only by letter case) |
| `scripts/ssot/allow_orphan_routes.txt` | three `NEGATIVE_PROBE_LEGACY_SURFACE` entries for 09k's legacy-path probes (same mechanism as 07b) |

## 4. Tests

The 14 required cases, synthetic companies A and B (09j = 110's tests, 09k = new):

| # | Case | Test |
|---|---|---|
| 1 | A downloads own file | 09j `test_a_company_downloads_its_own_export_only`; 09k download-URL test |
| 2 | A denied B's file | 09j same; 09k renamed/recased |
| 3 | renamed / recased B name | 09k `test_a_renamed_or_recased_foreign_name_is_still_missing` |
| 4 | shared-folder file | 09j `test_the_shared_export_folder_is_not_served`; 09k same-second test |
| 5 | outside the export folder | 09j `test_a_file_name_is_never_a_path`; 09k `test_files_outside_the_export_folders_are_unreachable`, `test_a_folder_inside_the_company_folder_is_not_a_file` |
| 6 | symlink | 09j (file, helper); 09k `test_a_symlinked_file_or_company_folder_is_refused_over_http` (file and whole folder, over HTTP) |
| 7 | spoofed tenant header | 09j (user with a company); 09k company-less user on download, export and two project lists |
| 8 | missing permission | 09k `test_missing_and_revoked_permission_are_refused` (Project Member → 403) |
| 9 | revoked permission | same test: role removed → 403; code durably revoked in `role_permission_revocations` → 403 |
| 10 | no leakage | foreign = missing response shape (09j, 09k); no server path in export answers; export errors carry no path or foreign id |
| 11 | same-second exports | 09k `test_two_exports_in_the_same_second_do_not_overwrite_each_other` (frozen clock, A and B) |
| 12 | download URL works | 09k `test_the_bulk_export_download_url_serves_exactly_the_written_file_and_hides_server_paths` (byte-identical; 404 for B) |
| 13 | no cross-company data | 09k filters test (users, projects, tasks, stale task) and `test_each_layer_holds_on_its_own_without_the_middleware_context` |
| 14 | legacy endpoints | 09k `test_legacy_download_paths_never_answer_200`, `test_cloud_storage_routes_stay_dead_and_touch_nothing`, library-less export → 400 |

| Run | Result |
|---|---|
| RED: 09k (first 13-test version) against the pre-closure runtime, files restored from the backup, then put back and sha1-verified (`evidence/o17h-blk2c-red-run.txt`) | **5 failed**, 8 passed (the 8 pin behaviour 110 already fixed or dead paths) |
| TNT-HDR-1 probe (`evidence/o17h-blk2c-tnt-hdr-probe.txt`) | company-less `super_admin`: 200 + B's project on `/api/zena/projects` and `/api/projects`; company-less Project Manager: 200 + B's project on `/api/zena/projects` |
| Mutation testing (`evidence/o17h-blk2c-mutation.txt`), 21 defects injected one at a time, each file restored and sha1-verified | pass 1: 13/20 caught; tests strengthened (direct layer tests, folder-as-file, library refusal 400); pass 2: **18/20**; pass 3 (reviewer Medium): M21 caught. Survivors: **M08** (download reads the header company) is unreachable — the middleware now refuses any header that is not the user's company before the controller runs; **M20** (drop the `..` check) is equivalent — the name pattern already refuses every name with a separator or a leading dot |
| GREEN (SQLite): 09j + 09k + 09d | 6 + 16 + 12 = 34 tests OK; on MySQL inside the full Recovery run (§8) |

## 5. Still blocked (not changed)

| Item | Why it stays |
|---|---|
| Bulk export / import / template | the spreadsheet library (`phpoffice/phpspreadsheet`) is not installed; no library may be added. Export is now scoped and refuses before reading rows |
| `ExportController` download | no authenticated route serves its files; files stay server-side (§7 OPT-1) |
| `ExportController` `format=excel` | tasks: 200 with a count and no file; projects: CSV content in a `.excel` file. Both are pinned as known-incomplete by `LegacyCsvExportSafetyTest` (GAP-010b) and were not changed |
| Cloud storage, CDN URL, cache key, drawing download, interaction-log export | dead routes; not revived |
| Error messages | `BulkOperationsController` and `ExportController` append `$e->getMessage()` to failure answers (pre-existing; could carry SQL/driver text) |

## 6. Independent review

`INDEPENDENT_REVIEW` by a separate, read-only agent (not the implementer), on the full BLK-2 patch (110's part and this session's), the TNT-HDR-1 change, the route inventory, the ILOG test tightening of 09d and a lighter pass over 09e–09i.

**First pass: `approved`**, no Critical or High.

| Finding | Disposition |
|---|---|
| Medium: the import-template refusal was never exercised (the test called a non-existent route) | **fixed**: real route `template/{type}`, asserts 400 "not available"; mutation M21 caught |
| Low: 09d approval test passed only by letter case | **fixed**: exact refusal message |
| Low: inventory guard matched only four parameter names | **fixed**: any parameter whose name contains file, path, name or key; it found `cache/key/{key}` (dead) |
| Low: `Web DocumentManagementController::download` and interaction-log export missing from the inventory | **added**; the controller is pinned unrouted |
| Low: error messages append exception text | recorded (§5), pre-existing |
| Low: `AuthSensitiveRoutesProtectionTest` writes to real storage | recorded; tests clean up by company id |
| TNT-HDR-1 behaviour change | reviewer found no legitimate flow relying on it (operator dev-login needs a company; JS senders send the user's own company); remaining header readers (`rbac` existence fallback, unused `TenancyService` helper, cache key) set no company context |
| ILOG (09d) | not vacuous: exact 404s, foreign = missing shape, table snapshots, positive controls; approve pinned at service level |
| 09e–09i | nothing vacuous found |

Re-check of the changed hunks after the fixes, bound to file hashes: **§9**.

Not reviewed by anyone in this round: depth of company scoping of the id-bound downloads (§2), `SecureUploadService` signed URLs, debug route files, the other ~90 uncommitted files outside BLK-2 and ILOG (reviewed in 107–110).

## 7. Owner options (not decided here)

| ID | Question | Recommendation |
|---|---|---|
| **CST-Q1** | Cloud-storage API (`api/integrations/storage/*`): it has no company binding at all. Repair (company prefix on every object, then re-enable) or retire the routes? | Retire unless a business flow needs it; it is unused and dead today |
| **OPT-1** | Task/project CSV/JSON exports produce files nobody can download. Add an authenticated download (needs its own permission decision), return the file in the response, or stop writing files? | Return the file in the response (no stored file, no new permission) — a separate task |
| **SEC-Q1** | `api/auth/security/export-report` counts failed logins, suspicious requests, uploads and admin actions of **all companies** for any holder of `auth.security.read`. Counts only, no rows. Platform-only or per company? | Per company, unless only Platform Operators hold the code |
| TNT-HDR-1 production check | if a deployed environment has users without a company holding a role, they could have read other companies' data | add to the read-only production inventory of 110 §8: users with `tenant_id` NULL and any role, and access-log entries with `X-Tenant-ID` from such users |

## 8. Results (final tree)

Local environment notes: the worktree has no `.env`; runs used a throw-away `APP_KEY` (without it 72 Recovery tests on MySQL and 762 SQLite Feature tests fail with `MissingAppKeyException` before running — an environment defect, not a test result; those runs are discarded). PHP ran with the two locally broken optional extensions (imagick, memcached) left out of the scan directory, because their start-up warnings corrupt the MySQL script's config probe.

| Check | Result |
|---|---|
| Full Recovery, isolated official `mysql:8.0.46` (`scripts/ci/recovery-mysql`), after all runtime changes | **349 listed, 349 executed, 0 skipped, 0 failed, 0 mapped to a baseline**; OK (349 tests, 24682 assertions); exit 0. 349 = 333 + 16 new (09k) |
| Same, **final reviewed tree** (hashes of §9 re-verified after the run) | **349 listed, 349 executed, 0 skipped, 0 failed, 0 mapped**; OK (349 tests, 24682 assertions); exit 0 |
| SQLite Feature (includes `tests/Architecture`, `tests/Feature/Api`, Security, Recovery) | **2445 tests, 0 failures, 0 errors, 34 skipped** (the pre-existing 34) |
| SQLite Integration | 31/31 OK |
| SQLite Unit | 960 tests, 5 failures — the known, pre-existing `EvidenceFreshnessLiveCheckTest` cases (same as 107–110) |
| PHPStan | exit 0 (two findings in this session's edits fixed: a needless nullsafe, a missing collection type) |
| `composer ssot:lint`, SSOT baselines, docs-lint, owner-governance lint, MySQL-claim lint, domain-ownership lint, `git diff --check` | all exit 0 (09k's URL literals adjusted for the orphan-route lint; three negative probes allow-listed) |
| Code style (php-cs-fixer) | clean on every file changed here |
| `composer audit` / `composer validate` | no advisories / valid |

## 9. Final review binding and commit plan

**Re-check (`INDEPENDENT_REVIEW`, same independent reviewer, read-only): `approved`**, bound to the SHA-256 hashes in `evidence/o17h-blk2c-review-binding.txt` — ten files plus `FULL_CODE_DIFF` `bde7748e4e90a0ee799650ca6348fc7d72ebb6ebfca95f6ebd5b3bc62d0802ec` (all code changes of the tree against HEAD, docs excluded). The reviewer recomputed every hash. It checked the hunks changed after the first approval (Medium #1, Lows #2–#4, lint-only URL literals, the two PHPStan edits) and found them correct. New Low, pre-existing: `GET api/auth/bulk/template/{type}` validates `type` from the input, so the path alone answers 422 (usability only).

**Any change to a bound file after this point voids the approval and needs a new re-check.** Documentation is outside the binding.

### Commit plan (proposed; none created)

Each commit must be a coherent, verifiable state: at creation, run its own tests plus the Recovery group on that intermediate state; if one is not coherent, fold it into the commit it depends on. The integrated tree is what was verified.

| # | Commit | Content | Depends on |
|---|---|---|---|
| 1 | `fix(tasks): enforce M4 unrecorded-share safety` | the M4 files of 107 §10, with only the M4 hunk of `Src TaskController` | — |
| 2 | `ci(deploy): refuse automatic rollback to pre-RBAC releases (RB-1)` | `.github/workflows/production.yml`, test 07g | — |
| 3 | `test(rbac): G1 policy-control tripwire` | test 07f **as of the G1 state** (its DASH-1 inventory hunk goes to commit 7) | — |
| 4 | `fix(security): isolate components by project tenant (CMP-1)` | per 108 §10 | 1 |
| 5 | `fix(security): bound the v1 project API by tenant (PRJ-1)` | per 108 §10 | 4 |
| 6 | `fix(security): isolate baselines by project tenant (BSL-1)` | per 109 §10 | 4 |
| 7 | `fix(security): bound interaction logs, template tasks, core work templates, change-request create, bulk create/update/delete and role dashboards by company (ILOG-1, WTPT-1, CWT-1, CR-1, BLK-1, DASH-1)` | per 110 §10 except the BLK-2 files; `tests/Traits/RecoveryTenantFixtures.php`; tests 09d (with the exact-message tightening), 09e–09i; `BulkOperationsService`; the changed `BulkOperations*` tests; 07f DASH-1 hunk | 4 |
| 8 | `fix(security): serve exports only from the caller's company and stop X-Tenant-ID from choosing a company (BLK-2, TNT-HDR-1)` | `app/Support/BulkExportFiles.php`, `Api BulkOperationsController` (export/template/download hunks — the file has no other changes), `ImportExportService`, `Api ExportController`, `TenantIsolationMiddleware`, tests 09j and 09k, `AuthSensitiveRoutesProtectionTest`, `scripts/ssot/allow_orphan_routes.txt` | 7 (fixtures trait) |
| 9 | `docs(UAT-RECOVERY-01): Gate 3 preparation, tenant isolation and BLK-2 closure evidence` | reports 107–111, all `evidence/` files of 107–111, the decision register, `docs/architecture/project-model-reference-inventory.md` | 1–8 |

Splitting 7 into one commit per finding is possible (each depends only on 4 and the fixtures trait); 8 must stay one commit — 09k tests BLK-2 and TNT-HDR-1 together. **No commit until the Owner/coordinator confirms this plan**; nothing is pushed.
