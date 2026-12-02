# 108 — OWN-2026-024: CMP-1 and PRJ-1 tenant isolation repair

Work ID: OWN-2026-024. PR #422 (Draft), remote head `0c24009c7`.

**Gate 3 NOT approved. MERGE_NO_GO.** Local, uncommitted work only:
- no commit, push, merge or deploy;
- no production access, no H0, no `production:rbac`;
- no new permission grants.

The original checkout is untouched. This report records facts and proposals; it approves nothing.

**Owner decisions:**
- 2026-11-27: `CMP1_LOCAL_REPAIR_APPROVED` (fix CMP-1 before any checkpoint commit).
- 2026-11-30: repair of PRJ-1 in the same pass, local only (chosen in chat after the independent review).

## 1. Baseline

- Local and remote head: `0c24009c7`. Original checkout: `a0381f5e3`, 39 entries, unchanged.
- The 30-file Gate 3 preparation (report 107) was snapshotted before any runtime change (patch, file archives, status, SHA-256). The snapshot is kept outside the repository. Its patch and status hashes match the first snapshot taken on 2026-11-27.

## 2. Original exploit evidence

`evidence/o17h-cmp1-red-run.txt` (11 of 11 new tests RED) and `evidence/o17h-prj1-red-run.txt` (3 of 5 RED; the other two pin behaviour that already held).

| Surface | Before the repair |
|---|---|
| `GET api/v1/components/{id}`, project list and tree | seeded **Project Member** of tenant A read tenant B's components |
| `PATCH api/v1/components/{id}` | seeded **Project Manager** of A renamed B's component |
| `POST api/v1/projects/{B}/components` | A created a component inside B's project |
| `DELETE api/components/{id}` | a user with only legacy `users.role = admin`, no grant at all, **deleted B's component** (the response then crashed with 500) |
| Update validation | `route('component')` was always null: component names were probed across all tenants, and the cycle check never ran |
| `GET api/v1/projects` | seeded Project Member of A received **every company's projects and components** (PRJ-1) |
| `PATCH` / `DELETE api/v1/projects/{B}` | seeded Project Manager of A rewrote B's project; a `project.delete` holder hard-deleted B's empty project (PRJ-1) |

## 3. Boundary (one rule)

`App\Support\ComponentTenantBoundary`:
- a component is reachable only through a **live project owned by the actor's tenant**;
- a row stamped with a different `tenant_id` than its project is unreachable (fail closed); a NULL stamp is allowed;
- outside the boundary an object behaves like a missing one: 404 for a route object, the ordinary "invalid" 422 for a referenced id, absent from lists;
- authority is the real, revocable `component.read` / `create` / `update` / `delete`. Role names, `users.role`, headers, session values and platform-operator status grant nothing.

No global scope was added. The role-name `ComponentPolicy` is not wired.

## 4. Fixed surfaces

| Route / method | Repair |
|---|---|
| `GET api/v1/projects/{p}/components`, `/tree` | permission, project boundary; tree children constrained at every level to the project |
| `POST api/v1/projects/{p}/components` | permission and boundary in `authorize()` before validation; the route project is authoritative (a body `project_id` is ignored); parent must be in the same project; `tenant_id` recorded from the project |
| `GET`, `PATCH`, `DELETE api/v1/components/{id}` | permission and boundary before any detail or validation; parent same project, no cycles; name uniqueness per project |
| `api/components` (index, show, store, update, destroy) | all five check permission and boundary. `destroy` now completes correctly. The other four **never worked** and now answer **501** after the checks (§6) |
| `Src ComponentService` (create, update, delete, tree, list, recalculate, bulk progress, stats) | every method requires the tenant id; related loads stay in the project; protected columns are never taken from input; events carry the verified tenant, not `session('tenant_id')` |
| `Src Component::recalculateFromChildren`, `ComponentResource` | only same-project children |
| `POST api/v1/tasks`, `PUT api/v1/tasks/{id}`, `GET api/v1/tasks` `component_id` | tenant-bound, so a foreign id reads like a missing one |
| `GET api/v1/projects` | only the actor's tenant (list and totals) |
| `GET`, `PATCH`, `DELETE api/v1/projects/{id}` | actor's tenant; 404 before validation for foreign ids |
| Components embedded in project responses | only for `component.read`, inside the boundary, children only from the parent's project; `tasks.component` limited to the shown project |

Unrouted unscoped code is pinned unreachable by tests: `App\Http\Controllers\ComponentController`, the `component.access` middleware, `App\Services\ComponentService`, and the project `recalculate*` actions.

Already tenant-bound and unchanged: BOQ line-item linking, zena change-request links, document links, OPPM write, template apply, health/OPPM/export reads.

## 5. Tests

- `UatRecovery09Cmp1ComponentTenantIsolationTest` (13): the 15 points of the Owner's Gate 4, plus validation oracles, planted rows and unreachable legacy code.
- `UatRecovery09bPrj1ProjectTenantIsolationTest` (5): list, read/update/delete indistinguishable from missing, legitimate use, component embedding.
- **Mutation testing: 10 of 10 injected defects were caught** (tenant filter on projects, permission check, stamp check, project assert, reference rule; project list, update, delete scope, component permission, same-project child). Files restored byte-identical.

Test corrections made while writing them (no assertion was weakened): the service bulk call now uses the real argument shape (the first shape passed vacuously); delete cases use an actor that holds `component.delete`; the legacy-surface expectations say 501 for the four actions that never worked.

One architecture allowlist entry was removed because `ComponentService` no longer references the Src `Project` model (`ProjectModelReferenceAllowlistTest` and the inventory doc).

## 6. Behaviour changes for the Owner

1. `api/components` list, read, create and update answer 501 (were 500). Enable them or retire the routes: Owner decision.
2. The seeded tenant Owner role (`super_admin`) holds no `component.*` code. v1 already required the codes; the legacy delete used to accept a role name. Nothing was granted.
3. Components created through v1 now record `tenant_id`. Reports that filter on it (health, OPPM, BOQ and change-request linking) include them; **older NULL-stamped rows are still excluded**, so a project with both can compute cost-weighted progress from the new rows only. No backfill was made.
4. Project responses omit components for users without `component.read`.
5. A user without a tenant gets 403 on the project APIs; the project lookup no longer uses a header-derived tenant.
6. **Open question CMP-Q1:** any holder of `component.create`/`update` may change components of any project in their company; there is no project-relationship rule (unlike tasks, O-17). Confirm or define one.

## 7. Independent review

Fresh-context, read-only.
- **Round 1: CHANGES_NEEDED.** CMP-1 component surfaces held; two Critical findings in the v1 project API (PRJ-1), both then confirmed by runtime probe, plus a Medium (project show embedding planted rows).
- **Round 2: APPROVE for CMP-1 + PRJ-1.** No Critical or High remains on component or v1 project surfaces. The approval does **not** cover other `api/v1/projects/*` sub-routes (baselines, variance).

Remaining Low, not changed: the Src `Project` model has no soft-delete scope; project `tasks` eager loads have no tenant constraint; `Api\TaskController` loads `task.component` unconstrained (only matters for previously planted references); `integer` rules still reject ULID `component_id` (pre-existing, so the task update/filter tests cannot distinguish by themselves); template preview does not check a stamp mismatch; roll-ups include stamp-mismatched rows; a planted foreign child can block deleting its parent.

## 8. Remaining blockers (not fixed, outside the approved scope)

> **Update 2026-12-01:** BSL-1 has since been repaired locally (report 109). Its row below is kept as found; "no read leak shown" proved incomplete, because report and variance leaked another company's figures (109 §1).
>
> **Update 2026-12-01 (report 110):** ILOG-1, WTPT-1, CWT-1, CR-1, BLK-1 and DASH-1 are since repaired locally; several were
> more severe than traced here. O-8 / O-2 and TPL-1 remain open, and BLK-2 (export download) is repaired too.

Found by the review sweep. "Probed" means reproduced at runtime; "traced" means read through route, middleware, controller and model by the reviewer, not run.

| Rank | ID | Severity | Finding | Evidence |
|---|---|---|---|---|
| 1 | **BSL-1** | **Critical** | Baselines: unscoped lookups on `api/v1/baselines/*`, `…/projects/{p}/baselines`, variance, and legacy `api/baselines`. **A tenant-A seeded Project Manager deleted tenant B's baseline.** Reads returned 500 in the probe (no read leak shown). | Probed (delete) |
| 2 | ILOG-1 | High | `api/v1/interaction-logs`: foreign list, update, delete; admin check always true; parameterless gate | Traced |
| 3 | WTPT-1 | High | `api/v1/work-template/projects/{p}/tasks/*`: filtered only by the URL project | Traced |
| 4 | CWT-1 | High | Core work templates (`api/v1/work-templates`, `api/work-templates`): unscoped lookups | Traced (lookup) |
| 5 | CR-1 | High | v1 change-request create accepts a foreign project and returns its name and description | Traced |
| 6 | **BLK-1** | High | Bulk user create: `role`, `is_active`, `oidc_*` mass-assignable | 107 §8.2 |
| 7 | DASH-1 | High | `DashboardRoleBasedController` grants project access from `users.role` | 107 §8.2 |
| 8 | O-8 / O-2 | High (decision) | Parameterless `rbac` gate | 107 §8.2 |
| 9 | TPL-1 | Medium | Src templates unscoped (confirm whether the catalogue is global by design) | Traced |
| 10 | TASK-ORACLE-1 | Medium | v1 task update validation reveals foreign task/project state | Traced |
| 11 | AUD-1, DBG-1, RBAC-CLI-1 and the Low items of 107 §8 | Medium/Low | unchanged | 107 |

The sweep was not exhaustive (RBAC and notification rules only partly checked). A dedicated tenant-isolation audit under its own Work ID is recommended before Gate 3.

**Production inventory to add (read-only, needs authorization):** components whose parent is in another project or tenant, components whose `tenant_id` differs from their project, tasks referencing a component of another project, and audit evidence of cross-tenant component or project writes before this repair.

## 9. Results (final integrated tree, run 2026-11-30/12-01)

No runtime or test file changed after the run started.

| Check | Result |
|---|---|
| Full Recovery, isolated official `mysql:8.0.46` (`scripts/ci/recovery-mysql`) | **267 listed, 267 executed, 0 skipped, 0 failed, 0 mapped to a baseline**; OK (267 tests, 23328 assertions); exit 0. 267 = 249 + 18 new (13 + 5). No real `mysqldump` call. |
| Zena RBAC/tenant invariants, MySQL (`scripts/ci/zena-invariants-mysql`) | 18/18 isolated files, 0 failed |
| Zena RBAC/tenant invariants, SQLite (`scripts/ci/zena-invariants`) | exit 0; 1302 assertions, 1 skipped, 40 warnings. The warnings are `file_get_contents(.env)`: this local worktree has no `.env` (CI creates one). |
| CMP-1 + component API tests on MySQL 8.0.46 | 17/17 (before the PRJ-1 change; the final Recovery run covers the finished tests) |
| SQLite Feature | 2349 tests, 0 failures, 34 skipped (same skip count as before) |
| SQLite `tests/Feature/Api` / Security | 825 OK / 2 OK |
| SQLite Integration / Architecture | 31 OK / 26 OK |
| SQLite Unit | 960 tests, 5 failures: the known, pre-existing, environment-dependent `EvidenceFreshnessLiveCheckTest` cases. Backup test classes are excluded locally, as before. |
| Browser tests | None touches component or project APIs; not run locally |
| PHPStan; SSOT lint (`composer ssot:lint`, test lint, baselines); docs, owner-governance, gate-ordering, MySQL-claim, domain-ownership lints | all exit 0 |
| Code style | No new finding in changed files |
| `composer audit` / `validate` | no advisories / valid |
| Migration safety | CMP-1/PRJ-1 add no migration; the M4 rollback guard is covered by 08c in the Recovery run |

### Changed files for this repair (relative to the Gate 3 preparation snapshot)

- New: `app/Support/ComponentTenantBoundary.php`; tests 09 and 09b; this report; the two RED evidence files.
- Runtime: `app/Http/Controllers/Api/ComponentController.php`; `src/CoreProject/` Controllers (Component, Project, Task), Services/ComponentService, Models/Component, Resources/ComponentResource, Requests (StoreComponent, UpdateComponent, StoreTask, UpdateTask, UpdateProject).
- Guard and docs: `ProjectModelReferenceAllowlistTest`, `docs/architecture/project-model-reference-inventory.md`.
- Only `src/CoreProject/Controllers/TaskController.php` is shared with the Gate 3 preparation (M4 hunk in `update`, CMP-1 hunk in `index` validation).

## 10. Checkpoint commit plan (proposed; none created)

| # | Commit | Content | Depends on |
|---|---|---|---|
| 1 | `fix(tasks): enforce M4 unrecorded-share safety` | the M4 files of 107 §10, with only the M4 hunk of `Src TaskController` | — |
| 2 | `ci(deploy): refuse automatic rollback to pre-RBAC releases (RB-1)` | `production.yml`, test 07g | — |
| 3 | `test(rbac): G1 policy-control tripwire` | test 07f | — |
| 4 | `fix(security): isolate components by project tenant (CMP-1)` | boundary class, component controllers/service/model/resource/requests, task `component_id` rules, test 09, allowlist and inventory doc | 1 (shared `TaskController`) |
| 5 | `fix(security): bound the v1 project API by tenant (PRJ-1)` | `Src ProjectController`, `UpdateProjectRequest`, test 09b | 4 |
| 6 | `docs(UAT-RECOVERY-01): Gate 3 preparation and tenant isolation evidence` | reports 107 and 108, evidence, register | 1–5 |

The integrated tree is what was verified. Commits 1–3 together are the state verified in report 107. Each intermediate state must be checked (its tests plus the Recovery group) when the commits are created; if any is not coherent, merge it with its dependency instead.
