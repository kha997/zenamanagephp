# OWN-2026-024 BSL-1 — baseline tenant isolation (local repair)

Status: **implemented and verified locally; uncommitted.** No commit, push, merge, deploy, production access, H0, `production:rbac` against a real database, new permission grant or Gate self-approval.

Authorization: after the report of 108 the Owner chose, in chat on 2026-12-01, to repair BSL-1 first. Scope is BSL-1 only; ILOG-1, WTPT-1, CWT-1, CR-1 and the other items of 108 §8 are **not** changed.

## 1. What was wrong (probed on the unrepaired tree)

Evidence: `evidence/o17h-bsl1-red-run.txt`.

| Actor in company A | Against company B |
|---|---|
| Seeded Project Manager | **deleted** B's baseline (`DELETE api/v1/baselines/{id}`, 200); **changed** it (`PATCH`: the row was written, then the response failed with 500) |
| Seeded Project Member (read-only role) | **read B's baseline cost and dates** (`…/baselines/report`, 200) and B's project dates and progress (`…/variance`, 200) |
| A user with only `users.role = admin` and **no baseline permission** | on the legacy `api/…` routes: changed and deleted B's baselines, and A's own |

108 §8 recorded the delete and said no read leak was shown. That was incomplete: the probe project had both baseline types and some progress, so both reads happened to fail.

Root causes:

1. Every lookup in `Src BaselineController` / `BaselineService` was unscoped (`baselines` has no tenant column and nothing joined the project).
2. `HasRBACContext::hasPermission()` returned `true` unconditionally, so the controller's permission checks did nothing.
3. The legacy `api/baselines*` and `api/projects/{p}/baselines*` routes carry only the parameterless `rbac` gate, which accepts legacy `users.role` names (O-8). With (2), no baseline permission was needed at all.

## 2. Boundary and rule

- A baseline belongs to a company **through its live (non-deleted) project** (`app/Support/BaselineTenantBoundary.php`; permission and project checks shared with `ComponentTenantBoundary`).
- The company is `actor->tenant_id` only. A user without a company is refused.
- Authority is the real, revocable code: view for reads; create for the two create actions; edit for update and re-baseline (the codes the v1 routes already require); delete for delete.
- Permission is checked first (403), then the project or baseline is resolved inside the company (404, identical for a foreign and a missing id), both before validation and outside the `try` blocks. Nothing is written for a refused request.

## 3. Fixed surfaces

| Surface | Change |
|---|---|
| `api/v1/baselines/{id}` (get, put, patch, delete), `…/history`, `…/rebaseline`, `…/{id1}/compare/{id2}` | permission + boundary; compare needs **both** ids inside it |
| `api/v1/projects/{p}/baselines` (get, post), `…/from-current`, `…/report`, `…/current`, `…/variance` | permission + project boundary |
| Legacy `api/baselines*`, `api/projects/{p}/baselines*` (same controller) | same checks; a legacy role name alone now gets 403 |
| `BaselineController::rebaseline` | `linked_contract_id` must be a change request of the same company **and** project |
| `BaselineService::createBaselineFromProject`, `calculateProjectVariance`, `getProjectBaselineReport` | now require the caller's tenant id and refuse a project outside it |
| `Web ProjectController::storeBaseline` | passes the tenant id (behaviour unchanged) |
| `HasRBACContext` | the always-true `hasPermission()` is removed (this controller was its only user) |

No route, migration, permission or grant changed.

## 4. Behaviour changes

- Foreign, missing and deleted-project ids now answer **404** (previously 200 or 500).
- Legacy routes now need the `baseline.*` permission in addition to the legacy gate. In the seed, `super_admin`, Project Manager, `site_engineer` hold all four codes and Project Member holds view.
- Callers of the three service methods must pass a tenant id.

## 5. Tests

`tests/Feature/Recovery/UatRecovery09cBsl1BaselineTenantIsolationTest.php`, group `uat-recovery-09`, 14 tests. It covers all 26 method/route pairs (a test fails if a new one is routed without joining the tables), foreign-versus-missing equality, report and variance reads, legacy-role-only users, per-action permissions (with and without the route gate), revocation, a user without a company, deleted projects, linked change requests, protected PATCH fields, the service methods, and what already worked for the owning company.

| Run | Result |
|---|---|
| Final file against the unrepaired code | 14 tests: 1 error, 11 failures; the 2 passing tests pin route coverage and existing same-company behaviour |
| Final file against the repair (SQLite) | 14/14, 319 assertions |
| Mutation testing | 17/17 injected defects caught (first pass caught 15; two tests were strengthened); files restored, checksum verified |

Limits: `POST …/baselines` and `…/from-current` cannot write for anyone today (see §7), so for them only the 403/404 status proves isolation. `GET api/projects/{p}/baselines/report` is shadowed by the resource `show` route and answers 404 for the owner too.

## 6. Independent review

One fresh-context, read-only reviewer: **APPROVE** for tenant isolation and the API permission contract; **no Critical or High** found. It read code and the RED record; it ran nothing. It found no other request-reachable way to read or write another company's baselines or history. The test weaknesses it listed were largely closed afterwards (§5); that test-only change was not re-reviewed.

| ID | Severity | Finding (not changed) |
|---|---|---|
| **BSL-Q1** | Medium, **Owner decision** | The web "commit baseline" button (`POST app/projects/{p}/baseline`) requires only `project.update`, not `baseline.create`. Same company only. Revoking `baseline.create` therefore does not stop it. Requiring the code changes who sees the button and changes `ProjectBaselineTest`. Change-request apply likewise writes a contract baseline under `change-request.apply` alone; project pages and OPPM show baselines without `baseline.view`. |
| BSL-L1 | Low | Dead, unrouted `app/Http/Controllers/BaselineController.php` is unscoped; `ProjectService::getProjectDetail` and the Src change-request listener have no tenant check of their own (no routed caller found). |
| BSL-L2 | Low | The controller returns raw exception text to authorized users (for example SQL errors; `sort_by` is not allow-listed). |
| BSL-L3 | Low | `created_by` is read from a second token parser, not from the authorized actor. |

The change-request writers stay safe only if a change request cannot point at another company's project; the canonical API checks this, the v1 create does not (**CR-1**, open; the reviewer found no routed path from it to a baseline write).

## 7. Pre-existing functional defects (found, not repaired)

Several actions fail for the owning company too, before and after this change:

| Action | Cause |
|---|---|
| show, current, list (non-empty), update response | `BaselineResource::TYPES` is undefined. **Update writes the row and then answers 500.** |
| history | `Baseline::history()` does not exist (and `BaselineHistory` casts the ULID `baseline_id` to integer) |
| compare, report with both baseline types | float passed to an `int` parameter |
| variance when a baseline of the requested type exists | type errors / division by zero |
| re-baseline | `BaselineService::rebaseline()` does not exist |
| API create and from-current | `created_by` is null under Sanctum |
| legacy nested `…/projects/{p}/baselines/{b}` | the controller receives `{p}` as the baseline id |

Creating a baseline from the web page works. Repairing the API or retiring it is an Owner decision. Whoever repairs these must keep the boundary of §2.

## 8. Production

If a deployed environment ran the earlier code, this repair neither detects nor restores tampering, and a deleted baseline is gone from the table. Add to the read-only inventory (needs authorization): audit and access-log evidence of baseline requests whose actor's company differs from the project's; baselines whose `created_by` belongs to another company; gaps in a project's baseline version numbers.

## 9. Results (final tree, 2026-12-01)

Runtime files did not change after the runs below started. The only later edits are in test 09c (stronger assertions after review, then full URL literals for the route lint) and in documentation.

| Check | Result |
|---|---|
| Full Recovery, isolated official `mysql:8.0.46` (`scripts/ci/recovery-mysql`) | **281 listed, 281 executed, 0 skipped, 0 failed, 0 mapped to a baseline**; OK (281 tests, 23647 assertions). 281 = 267 + 14 new |
| Test 09c after the last URL-literal edit | 14/14, 319 assertions on MySQL 8.0.46 and on SQLite |
| Zena RBAC/tenant invariants | MySQL exit 0 (18/18 isolated files); SQLite exit 0 (1302 assertions, 1 skipped, 40 warnings from the missing local `.env`) |
| SQLite Feature | 2363 tests, 0 failures, 34 skipped (run before the test-only strengthening) |
| SQLite `tests/Feature/Api` / Security / Integration / Architecture | 825 / 2 / 31 / 26, all OK |
| SQLite Unit | 960 tests, 5 failures: the known, pre-existing `EvidenceFreshnessLiveCheckTest` cases. Backup test classes excluded locally, as before |
| PHPStan; `composer ssot:lint`; SSOT test lint and baselines; docs, owner-governance, gate-ordering, MySQL-claim, domain-ownership lints | all exit 0 (PHPStan first found 3 errors in the new code; fixed before the regression run. The route lint first flagged one test URL; fixed) |
| Code style | no new finding in changed files |
| `composer audit` / `validate` | no advisories / valid |
| Browser tests | none run |

## 10. Changed files and commit plan

New: `app/Support/BaselineTenantBoundary.php`, test 09c, this report, `evidence/o17h-bsl1-red-run.txt`. Modified: `Src BaselineController`, `Src BaselineService`, `HasRBACContext`, `Web ProjectController`; 108 and the decision register (status notes). None of the four modified runtime files carried earlier uncommitted work.

108 §10 gains one commit before the documentation commit: `fix(security): isolate baselines by project tenant (BSL-1)`, depending on commit 4 (shared boundary class). The documentation commit then also carries this report and its evidence. None created.
