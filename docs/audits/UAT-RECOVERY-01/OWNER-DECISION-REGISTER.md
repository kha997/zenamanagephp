# UAT-RECOVERY-01 — Owner Decision Register (canonical)

Single index of Owner decision IDs for the UAT-RECOVERY-01 program (S1–S4d). Entries cite the report that holds the evidence. Reports and evidence files are **never renumbered or overwritten**; corrections are made here as errata. Decisions are recorded as given by the Owner in chat; nothing here is agent-approved.

| ID | Subject | Status | Evidence |
|---|---|---|---|
| O-1 | Canonical role pivot (`user_roles`; ledger projection) | Applied; deviation acknowledged ("Xác nhận") | 10-recovery-02 report |
| O-2 | Legacy `users.role` / `admin`⇄System Admin aliasing | Open (parameterless-gate work deferred) | 00 §11, 20 report |
| O-3 | Project data visibility (tenant-visible reads kept) | Applied as proposed (no change); replaced for opening and changing one project by the Owner decisions "Chọn Giới hạn" and "Giới hạn sửa" (2026-12-25, Part 27) | 00 §11 |
| O-4 | Task update/complete authority | Applied via S4 (refined by O-10) | 30 report |
| O-5 | Permission grants for the 34 + related | Largely overtaken by merged upstream GAP-098 (see O-19); remaining alias drift + Member grants stay OWNER_DECISION_REQUIRED | 10 report |
| O-6 | Design-discipline roles | Deferred | 00 §11 |
| O-7 | System Admin exception (no bypass; only `role.assign`) | Applied | 10 report |
| O-8 | Parameterless `rbac` gate meaning | Unchanged; per-route-group mapping only (O-8′) | 20 report |
| O-9 | Amend pinned route assertions for S3b | Approved + applied | 20 report §N |
| O-10 | "Full task authority" derivation (no inference from `task.delete`) | Approved + applied | 40 report |
| O-11 | `pm_id` persistence (bounded) | Approved + applied | 40 report |
| O-12 | Task lifecycle / completion rules | Deferred (design only) | 40, 50 reports |
| O-13 | Same boundary on every task mutation | Approved + applied | 40 report |
| O-14 | Administrative "manage any task" capability; fixture option A (S4) | Fixture option A approved; admin capability still open | 30, 40 reports |
| O-15 | PM appointment: independent authority (A-minimal) | Approved ("Duyệt A-minimal") + applied (S4d) | 50 §G, 60 report |
| **O-16** | **Recipients of `project.assign_manager`: System Admin only (Option 1)** | **Approved + applied** | 60 report (O-16 section) |
| **O-16a** | **Self-appointment: System Admin (and any actor) may NOT appoint itself as PM; may appoint another eligible same-tenant user** | **Approved (Owner final decision) — enforced in `ProjectPmAssignment::allows()`; tests unchanged** | 60 report, `UatRecovery04dPmAssignmentTest` |
| **O-17** | **Task creation authority (was: any `task.create`/`template.apply` holder in any tenant project)** | **DECIDED 2026-11-24 — Option B ("APPROVED_FOR_BOUNDED_LOCAL_IMPLEMENTATION"); local patch O17_LOCAL_PATCH_VERIFIED; commit and push authorized under the pre-push gate (O-17i decided there); open: O-17h, O-17j, O-17k** | 50 report §E; `98-o17-task-creation-decision-package.md`; `99-o17-implementation-report.md` |
| **CB-3** | **Bulk task creation trusted request `tenant_id` and an unvalidated `project_id` (cross-tenant write, no audit)** | **Fix approved with O-17 (O-17e); fixed in the local patch, uncommitted** | 98 §2; 99 §4 |
| **CB-4** | **Role named `super_admin` passed every `rbac:` gate with zero permissions; creation routes without in-controller checks created tasks** | **Fixed for every task-creation entry point (local patch, uncommitted); middleware itself unchanged (O-17h open)** | 98 §2; 99 §4 |
| **O-17h** | **Role named `super_admin` passes every `rbac:<arg>` route gate regardless of grants (middleware short-circuit); `rbac:admin` on 80 host-wide routes is not a permission (only `super_admin` passes); role-name fallbacks in reachable policies** | **Work ID OWN-2026-024; Option B APPROVED 2026-11-24 ("O17H_OPTION_B_APPROVED", authority H0 preparation + H1 tests only). Gate 1 approved (verbatim); Gate 2 CONDITIONALLY APPROVED 2026-11-24 (D1–D7, verbatim). H0 procedure prepared, NOT executed (D7 conditions). H2a ACCEPTED by the Owner; H2b implemented LOCALLY (Owner: H2B_LOCAL_IMPLEMENTATION_APPROVED): additive migration (revocations, operator ledger, grant_source), durable revocation enforced at seed and authorization time, canonical Owner-authority rules on every role-grant surface, server-only Platform Operators, kill-switch/confirmation/audit on 8 destructive routes — O17H_H2B_LOCAL_VERIFIED (SQLite full suites + isolated MariaDB 10.4; MySQL 8 NOT verified), uncommitted. H2b ACCEPTED; H3 implemented LOCALLY 2026-11-25 (Owner: H3_LOCAL_IMPLEMENTATION_APPROVED): middleware `isSuperAdmin()` short-circuit REMOVED, 120 bypass-dependent tests migrated to explicit minimal grants (1 bypass-asserting assertion superseded, Owner review), fail-closed pre-migration guards, rollback refused while revocations/operators are active — O17H_H3_LOCAL_VERIFIED (SQLite full suites + isolated MariaDB 10.4; MySQL 8 NOT verified; Dusk not run), uncommitted; 2 RED (H4 policy shortcuts) quarantined. H3 ACCEPTED; production ROLL-FORWARD-ONLY (Owner, 2026-11-25). H4 implemented LOCALLY 2026-11-25 (Owner: H4_LOCAL_IMPLEMENTATION_APPROVED): DocumentPolicy + SidebarConfigPolicy role-name/users.role shortcuts removed (canonical grants, tenant-bound, Owner authority for deletion/approver assignment), unguarded api/documents-simple destroy/index/store now authorized, navigation visibility revocation/ledger-aware; quarantine EMPTY — O17H_H4_LOCAL_VERIFIED (SQLite full suites + isolated MariaDB 10.4; MySQL 8 NOT verified; Dusk not run), uncommitted. Gate 9 local checkpoint commits NOT created: slices not cleanly separable (105 §9). Open for the Owner: G1 unreachable role-name policies, G2 global sidebar configs, G3 H0 users.role amendment, G4 commit plan, superseded assertions (105 §4); H0 before deploy. Separate blockers: BLK-1, AUD-1, O8-1, O16-1, CMP-1 (new), RBAC-ESC-1 (new) — not fixed** | `100-o17h-super-admin-bypass-assessment.md`; `101-o17h-h0-h1-design.md`; `102-o17h-h2a-review.md`; `103-o17h-h2b-review.md`; `104-o17h-h3-review.md`; `105-o17h-h4-review.md`; `docs/owner-decisions/OWN-2026-024/`; `evidence/o17h-*` |
| **DBG-1** | **`routes/debug_api.php` (loaded after `routes/api.php` in local/testing when `app.debug` is on, as in CI) replaces 4 API routes: `GET api/documents` (real: `rbac:document.view`), `POST api/documents` (real: `rbac:document.create`), `GET api/documents-simple` (real: policy `viewAny`), `GET api/test`. The stubs keep login and the parameterless `rbac` gate but drop the document permission gate and policy; CI tests of these routes exercise the stub. Never loaded in production.** | **UNRESOLVED.** Guarded only (2026-11-26): `tests/Feature/Architecture/DebugRoutesDoNotShadowApiRoutesTest` pins exactly these 4 collisions and fails on any new or removed one. The guard does not fix the shadowing; removing or renaming the debug stubs needs a separate Owner decision. | 105 §8/§11; PR #422 description |
| **O-18** | **Seeder-order non-determinism: `DatabaseSeeder` grants Project Member 11 `*.view` codes only from the 2nd run on (15 → 26); first-seed (fresh install) state differs from twice-seeded environments** | **DECIDED 2026-11-24 — Option D (26-code deterministic Member set) + Project Manager included; IMPLEMENTED in commit `103bc5c19` (PR #422, Draft), CI 35/35 green** (`97-o18-implementation-report.md`); still open: existing environments not converged | 70 integration-precheck report §A; `80-o18-permission-impact-matrix.md`; `95-o18-decision-package.md` (corrected seed counts on this base: 20 → 31) |
| **O-19** | **S1 catalog superseded by upstream GAP-098/GAP-079/GAP-030 during integration:** S1's catalog-only set and `role.assign` grant were NOT carried into the PR (zero permission delta vs `main`); 5 falsified S1/CHAR assertions retired | **Technical reconciliation recorded for Owner review** (no grant/revoke) | `85-retired-assertions.md`, PR description |
| **SPLIT-PERCENT** | **`task_assignments.split_percent` never created by a migration (MySQL 42S22 on every assignment write; SQLite silently summed 0, so the 100 % rule never held)** | **Repair approved ("SECURITY_AND_ASSIGNMENT_REPAIR_LOCAL_APPROVED") and pushed ("Approve push") as `69bd6799b`; CI at `38f51e3df` 37/37, Recovery on MySQL 8.0.46 233/233, 0 skipped** | `106-own2026024-split-percent-and-dependency-report.md` §2, §4 |
| **M4** | **Meaning of a NULL (unrecorded) assignment share** | **DECIDED 2026-11-27 ("M4_APPROVED"): NULL = unrecorded, never zero; no automatic backfill; no new unrecorded shares; allocation fails closed (409) while any remain; audited reconciliation `task-assignments:shares`; rollback refuses with recorded shares. Implemented LOCALLY (uncommitted)** | 106 §5; `107-own2026024-gate3-preparation.md` §2 |
| **M4-a** | **Template applies with several primary assignees: equal split (remainder on one), reviewer/watcher rows 0 %** | **Implemented as the only NULL-free, ≤100 % reading; OWNER CONFIRMATION REQUESTED. DECIDED 2026-12-04 (deterministic equal split) and implemented in PR #422 by `075a1f306` — see the 2026-12-09 reconciliation** | 107 §2.2 |
| **G1** (O17H-H4-G1) | **Canonical rules for the 81 unreachable role-name policy abilities incl. `TaskPolicy::view`** | **CONDITIONALLY APPROVED 2026-11-27: inventory + tripwires (07e, new 07f) + mapping proposal (48 mapped to existing codes, 33 without a code); no policy wired, no new grant** | 107 §3; `evidence/g1-*.tsv` |
| **G2** (O17H-H4-G2) | **Who manages global sidebar configs** | **DESIGN APPROVED 2026-11-27: separately authorised Platform Operators only; tenant Owners never; feature stays disabled (no schema/grant/provisioning in this phase)** | 107 §4 |
| **G3** (O17H-H4-G3) | **H0 amendment: `users.role` distribution of users without canonical roles** | **PREPARATION APPROVED 2026-11-27: one aggregate SELECT (Q11) prepared, whitelisted buckets, NOT executed; independent SQL review in 107** | `evidence/o17h-h0-g3-amendment.sql`; 107 §5 |
| **RB-1** | **Code rollback could restore the role-name bypass and re-add revoked grants** | **APPROVED 2026-11-27 (roll-forward-only): runtime guarantees verified; production workflow now refuses automatic rollback to a pre-revocation-aware release (local, uncommitted)** | 107 §6 |
| **CMP-1** | **Cross-tenant read/write/delete of project components** | **Repair approved 2026-11-27 ("CMP1_LOCAL_REPAIR_APPROVED"); implemented and verified LOCALLY (uncommitted)** | `108-own2026024-cmp1-prj1-tenant-isolation.md`; `evidence/o17h-cmp1-red-run.txt` |
| **PRJ-1** | **v1 project API listed every company's projects/components; cross-tenant update and delete** | **Found by independent review 2026-11-30; repair approved in chat the same day; verified LOCALLY (uncommitted)** | 108 §2, §4; `evidence/o17h-prj1-red-run.txt` |
| **CMP-Q1** | **Component writes are tenant-wide for `component.create`/`update` holders (no project-relationship rule); legacy `api/components` read/write answers 501** | **OPEN — Owner decision** | 108 §6 |
| **BSL-1** | **Baseline APIs were cross-tenant: read, change and delete; legacy routes needed no baseline permission** | **Repair chosen in chat 2026-12-01; implemented and verified LOCALLY (uncommitted)** | `109-own2026024-bsl1-baseline-tenant-isolation.md`; `evidence/o17h-bsl1-red-run.txt` |
| **BSL-Q1** | **Web "commit baseline" needs only `project.update`, not `baseline.create`; several baseline API actions never worked (repair or retire)** | **OPEN — Owner decision** | 109 §6, §7 |
| **ILOG-1, WTPT-1, CWT-1, CR-1** | **Further cross-tenant defects (probed: ILOG-1 and WTPT-1 Critical)** | **Repair chosen in chat 2026-12-01 ("Sửa nhóm lỗi High"); implemented and verified LOCALLY (uncommitted)** | `110-own2026024-high-tenant-isolation.md`; `evidence/o17h-high-probe.txt`; `evidence/o17h-high-red-run.txt` |
| **BLK-1** | **Bulk user create, update, delete and bulk project create/update crossed companies (Critical); bulk rows mass-assigned identity fields** | **Whole group approved in chat 2026-12-01; implemented and verified LOCALLY (uncommitted)** | 110 |
| **DASH-1** | **Legacy `users.role` opened project dashboards** | **Repair chosen in chat 2026-12-01; implemented and verified LOCALLY (uncommitted)** | 110 §2, §3 |
| **BLK-2** | **Cross-company download of bulk exports (High, confirmed)** | **Repair approved in chat 2026-12-02 ("Sửa luôn BLK-2"); closure approved 2026-12-02 (`BLK2_SECURITY_REVIEW_AND_COMPLETION_APPROVED — LOCAL_ONLY`); implemented, independently reviewed and verified LOCALLY (uncommitted)** | 110 §2, §5; 111 |
| **TNT-HDR-1** | **A user without a company was placed in the company named by `X-Tenant-ID` (read other companies' projects and exports)** | **Found and fixed LOCALLY under the BLK-2 closure (uncommitted); production check proposed** | 111 §1, §7 |
| **CST-Q1, OPT-1, SEC-Q1** | **Cloud-storage API repair or retire; how task/project exports are delivered; security report across companies** | **OPEN — Owner decision** | 111 §7 |
| **ILOG-Q1, ILOG-Q2, CWT-Q1** | **Interaction-log grants; approval after edit; repair or retire core work templates** | **ILOG-Q1 DECIDED 2026-12-10: option A** (see "Decision record — O-8 phase 1"); ILOG-Q2 and CWT-Q1 still OPEN | 110 §7 |
| **SEC-DEP** | **5 Composer advisories in `symfony/http-kernel`, `symfony/mailer`, `symfony/routing`** | **Resolved by patch upgrade to v7.4.24 (+ `http-foundation` v7.4.24) in `38f51e3df`, `composer.lock` only; `composer audit` clean; Security CI unchanged** | 106 §3 |
| **SEC-DEP-2** | **18 Composer advisories made CI "Security Vulnerability Scan" fail on every branch: `nesbot/carbon` (2 medium, quadratic-time `isoFormat`/`translatedFormat` and `CarbonInterval::fromString`), `guzzlehttp/guzzle` (2 medium, 3 low), `predis/predis` (2 medium, reported 2026-10-08 and 2026-11-03), `laravel/framework` (6 medium, reported 2026-12-09) and `league/commonmark` (3, reported 2026-11-24/25)** | **Owner instruction 2026-12-10 "làm tiếp các việc còn mở" (relayed, item 2). Patched on local branch `local/own024-dep-advisories`, `composer.lock` only, `composer.json` unchanged: `85ad026e0` carbon 3.14.2→3.15.2, guzzle 7.15.5→7.17.5, predis 3.6.1→3.8.0; then, after independent review found 9 advisories still open (the first audit had used a stale advisory cache), laravel/framework 12.75.0→12.77.0 and league/commonmark 2.10.3→2.10.12 with their patch/minor dependencies. `composer audit --locked --no-cache`: no advisories. Not pushed (needs Owner OK)** | this row; review `ci-fix-and-deps-review.md` |
| **SEC-DEP-3** | **2 new Composer advisories made CI "Security Vulnerability Scan" fail on `0c56c4718` (it passed on `0c7d3151d`): `predis/predis` low (GHSA-wv76-v8xg-gx83, quadratic RESP3 set parsing, reported 2026-12-14, fixed in 3.8.1) and `laravel/pint` medium (GHSA-x3fj-vxgr-g763, arbitrary file write outside the project, fixed only in 1.32.2, which needs PHP ^8.3 while the project pins PHP 8.2.29)** | **Owner instruction (relayed 2026-12-14): diagnose and, if needed, upgrade on a local branch with full validation and independent review. Branch `local/own024-dep-advisories-3`: predis 3.8.0→3.8.1 (`composer.lock`); `laravel/pint` removed from `require-dev`. It is a development-only formatter that no workflow, script or config runs; some older documents still mention it (style is enforced by php-cs-fixer, GAP-080), so removing it avoids both ignoring the advisory and raising the PHP version. `composer audit --locked` (no cache): no advisories; npm audit (`npm ci`): 0 vulnerabilities. Pushed 2026-12-15 on Owner "Đồng ý đẩy lên" (relayed) as `38b8a7dc5`; CI Security Vulnerability Scan then passed. The one remaining red check there, Code Quality Analysis (php-cs-fixer `ordered_imports` in `WorkloadPageController.php`, from S0.6), was fixed by `ea6056d9c`, independently reviewed and pushed on a second "Đồng ý đẩy lên"** | this row |
| **SEC-DEP-4** | **27 new Composer advisories in 7 Symfony packages, published by Symfony on 2026-12-16 (about 08:12–08:28Z), after S0.12's CI had passed, made CI "Security Vulnerability Scan" fail on `f3f4a978c` (run 49806331015) although `composer.json`/`composer.lock` had not changed since `a461cd6f7`: `symfony/http-foundation` (8: 3 high), `symfony/http-kernel` (6: 1 high), `symfony/mime` (5: 3 high), `symfony/psr-http-message-bridge` (2: 1 critical), `symfony/routing` (3), `symfony/mailer` (2), `symfony/error-handler` (1); fixed in 7.4.27 on this project's 7.4 line. Two later advisories were added to this row by separate Owner decisions: `guzzlehttp/guzzle` 7.17.5 (high, GHSA-jxpx-53gf-mvvw, 2026-12-17T00:48Z) and npm `vite` 8.3.4 (critical, dev server, GHSA-p4f5-76q4-ffq7, 2026-12-16T17:26Z)** | **Owner instruction (relayed 2026-12-16), verbatim: "Làm SEC-DEP-4". Same approach as SEC-DEP-3: a patch-level `composer update` of only those 7 packages (no `--with-dependencies`; the resolver needed nothing else). Each moves to v7.4.27 (six from v7.4.26, `psr-http-message-bridge` from v7.4.8). `composer.json` is unchanged and no other package moves. `composer audit --locked` (no cache, 2026-12-16): no advisories, all 27 gone. Then `guzzlehttp/guzzle` 7.17.5 (high) was reported to the Owner; Owner decision (relayed 2026-12-17), verbatim: "Vá luôn Guzzle": `composer update guzzlehttp/guzzle -W` moves it to 7.19.1 and `guzzlehttp/psr7` 2.13.7 → 2.13.8 (required by the resolver); `composer.lock` now differs from base in exactly 9 packages. Then npm `vite` 8.3.4 (critical, dev-server remote code execution, dev-only tool) was reported to the Owner; Owner decision (relayed 2026-12-17), verbatim: "Vá luôn Vite": only `package-lock.json` changes, `package.json` unchanged (`^8.3.4` already allows 8.3.7): `vite` 8.3.4 → 8.3.7 plus what it strictly requires (`rolldown` and its platform bindings 1.2.14 → 1.2.19, `@rolldown/pluginutils`, `@oxc-project/types`, `postcss` 8.5.31 → 8.5.35, `source-map-js` 1.3.0) and optional WebAssembly-only entries that are never installed on macOS/Linux; no package removed. Final audits on the final tree (no cache, 2026-12-17T03:50Z): `composer audit` no advisories; `npm audit` 0 (also `--omit=dev` and `--package-lock-only`). Frontend build with vite 8.3.7 OK. Full local validation once on all three together passed (SQLite Feature 2751, Integration 31, API 825, Perf 29, Hygiene 3, MySQL Recovery 655/655, parity, Dusk 26/26, PHPStan, SSOT; Unit only the 5 known EvidenceFreshnessLiveCheckTest failures). Evidence: `evidence/own024-sec-dep-4-composer-audit.txt`. INDEPENDENT_REVIEW before commit, bound to the base `f3f4a978c` plus the SHA-256 of each changed file (notes folder, `sec-dep-4-review.md`). Not pushed; a push needs the Owner's separate approval** | this row |
| **TPL-1** | **Work-template catalogue `templates` had no company: any user of any company read, changed and deleted every company's templates; `api/templates/{id}` needed no template grant** | **Repair approved 2026-12-03 (`TPL1_SECQ1_LOCAL_REPAIR_APPROVED`); implemented and verified LOCALLY on top of `f4863b4e7` (uncommitted); additive migration `templates.tenant_id`** | `112-own2026024-tpl1-secq1-tenant-isolation.md`; `evidence/own024-tpl1-secq1-red-run.txt` |
| **SEC-Q1** | **Security dashboard and report (`api/auth/security/*`) counted users and events of all companies** | **Decided 2026-12-03 as per company (`TPL1_SECQ1_LOCAL_REPAIR_APPROVED`); implemented and verified LOCALLY (uncommitted). A platform-wide report is not opened (separate Platform Operator design)** | 112 |
| **TPL-Q1, TPL-Q2, SEC-Q2, SEC-Q3** | **Global project-template catalogue; dead v1 template routes; unimplemented security endpoints / platform report; company-less security events** | **OPEN — Owner decision** | 112 §7 |
| **DOC-TASK-1** | **Link a document to a task from the web screens; the task page shows its documents** | **DECIDED 2026-12-08 ("Đồng ý đề xuất"): a separate work item after Design Pilot v0.1; default rule — whoever can see a task can see its documents; no new permission. Backlog story S2.5 (done, on PR #422; Part 21)** | Decision record below; `116-own2026024-pilot-followups.md`; `docs/roadmap/backlog.yaml` S2.5 |
| **LEG-RT-1** | **Legacy routes crossed companies: `GET /app/tasks/{task}/documents` and `/history` resolved another company's task (existence oracle; fields hidden only by a crash); `GET`/`PUT`/`DELETE /projects/{project}` let a user of company B read, rename and (with `project.delete`) delete company A's project** | **Fixed and pushed to PR #422 (`edbdc43ed`, `355978916`; independent review approved; CI 37/37). 2026-12-09 ("Thực tế mặc dù đã deploy nhưng chưa ai dùng."): no production log check for past exploitation. OPEN RISK until a release ships the fix: the deployed version still has these leaks; a separately approved release task must ship the fix before any real user or company is onboarded** | Decision record below; commits `edbdc43ed`, `355978916` |

## Status reconciliation — 2026-12-03 (PR #422 head `f4863b4e7`)

The Status column above records each decision **as it stood when it was written** and is kept as history. Rows that say "LOCALLY (uncommitted)" were later committed and pushed. This table gives the **current** state; it does not change any decision.

| Item(s) | Current state | Commit on `integration/uat-recovery-s1-s4d` |
|---|---|---|
| M4 (unrecorded-share safety) | committed, pushed | `03c1724d7` (+ `3485a9416` layering refactor) |
| RB-1 | committed, pushed | `7af4047dd` |
| G1 tripwire | committed, pushed | `7fc9bf19b` |
| CMP-1 | committed, pushed | `92fef323b` |
| PRJ-1 | committed, pushed | `8889023cb` |
| BSL-1 | committed, pushed | `122ecf0d6` |
| ILOG-1, WTPT-1, CWT-1, CR-1, BLK-1, DASH-1 | committed, pushed | `d0deacbf7` |
| BLK-2, TNT-HDR-1 | committed, pushed | `bb0d51500` (+ test contract `58c70a2de`) |
| Gate 3 preparation and evidence documents (107–111) | committed, pushed | `6e074979c` |
| Laravel CVE-2026-142612 | committed, pushed | `f25d10f8d` (`composer.lock` only) |
| npm `ws` GHSA-37g9-w4hg-h9qr | committed, pushed; `overrides` entry to be removed once `engine.io-client` allows `ws` >= 8.23.1 (watched, not removed) | `f4863b4e7` |
| TPL-1, SEC-Q1 | committed, pushed 2026-12-03 (Owner: "Yes, push"); GitHub CI on the new head recorded separately | `b3273a47c`, `36940f769` (documents `9943a9298` and this update) |

At `f4863b4e7` GitHub CI was 8/8 workflows and 37/37 checks green, including the Recovery suite on MySQL 8.0.46 (349/349). The PR is Draft; nothing is merged or deployed; Gate 3, H0 and `production:rbac` on production remain Owner/release matters. Still open: O-8/O-2, M4-a, O-17j/k, CST-Q1, OPT-1, CWT-Q1, ILOG-Q1/Q2, CMP-Q1, BSL-Q1, TPL-Q1/Q2, SEC-Q2/Q3, the 33 abilities without a code (G1), and the production inventories (TNT-HDR-1, M4 NULL shares, H0 + Q11, RB-1, TPL-INV).

## Status reconciliation — 2026-12-04 (PR #422 head `502975c80`)

Adds to the 2026-12-03 reconciliation above, which is kept unchanged as history. Every row below was checked against `git log origin/main..origin/integration/uat-recovery-s1-s4d`. The PR is still Draft, and nothing is merged or deployed.

| Item(s) | Status Column above says | Current state | Commit |
|---|---|---|---|
| O-17 (Option B), CB-3, task-creation part of CB-4, O-17i | "local patch, uncommitted" | committed and pushed | `4c717349c` (+ browser fixture `c94ff67c0`) |
| O-17h H1–H4 (incl. CB-4 middleware short-circuit removal) | "uncommitted" | committed and pushed as one commit (Plan C) | `454545b41` (+ `5ef16fc30`) |
| DBG-1 | UNRESOLVED, guarded | still unresolved; the guard is committed | `7ffdf9048` |
| SPLIT-PERCENT, SEC-DEP (Symfony) | pushed | unchanged | `69bd6799b`, `38f51e3df` |
| TPL-1, SEC-Q1 | "LOCALLY (uncommitted)" (rows above); the row "CST-Q1, OPT-1, SEC-Q1 … OPEN" predates the SEC-Q1 decision | committed and pushed; **SEC-Q1 is decided** (per company), and only CST-Q1 and OPT-1 of that row stay open | `b3273a47c`, `36940f769`; documents `9943a9298`, `4252035ef`; style `502975c80` |

**Exact-head CI at `502975c80`:** 8/8 workflows and 37/37 checks passed. The UAT Recovery suite on MySQL 8.0.46 listed and executed 365 tests (24 971 assertions), with 0 failed and 0 skipped. This evidence was accepted by the Owner on 2026-12-04 without a CI-only documentation commit.

**Still open:**
- **Owner decisions:** O-8/O-2, M4-a, O-17j/k, CST-Q1, OPT-1, CWT-Q1, ILOG-Q1/Q2, CMP-Q1, BSL-Q1, TPL-Q1/Q2, SEC-Q2/Q3, G1 (33 abilities without a code), O-14 (admin capability), O-18 convergence, and governance packets.
- **Production prerequisites:** H0 + Q11, TNT-HDR-1, M4 NULL shares, RB-1, TPL-INV and O16-1.
- **Decision pack:** `113-own2026024-gate3-owner-decision-pack.md`.

## Status reconciliation — 2026-12-09 (QĐ-1: branch A integrated)

Owner 2026-12-09, verbatim: "Đồng ý QĐ-1" (report 117 §4.1). Branch A (`local/own024-gate3-essential-auth`), which had been kept out of PR #422 since 2026-12-04, is now applied to the PR line by cherry-pick (`-x`, original SHAs recorded in each commit message). The rows and records above stay as history; this table gives the current state.

| Item | Owner decision | Current state | Commit on the PR line (original) |
|---|---|---|---|
| **M4-a** | DECIDED 2026-12-04: deterministic equal division of 100 % among primary assignees; reviewer/watcher explicit 0 %; NULL never treated as zero | Implemented: primary assignees ordered by user id before the split | `075a1f306` (`171c7718c`) |
| **O-17j** | DECIDED 2026-12-04: naming assignees, or writing assignment rows, at task creation needs `task.assign` as well as `task.create`; no role-name or Owner bypass | Implemented on every creation path that names an assignee or writes assignment rows: `api/zena/tasks`, `api/tasks` (and through them the web create form), v1 assignments, bulk create and import, work-template apply, core-template default assignee. A refusal writes nothing. Paths added after 2026-12-04 were checked: the web create form passes no assignee; the task "Người phụ trách" page is a reassignment behind `task.assign` | `075a1f306` (`171c7718c`) |
| **O-17k** | DECIDED 2026-12-04: the project creator gets no implicit task-creation authority (PM or active participant required) | Behaviour unchanged, now pinned by a test. With F-A, a creator adds tasks only after another authorised user appoints them PM or adds them as a participant | `075a1f306` (`171c7718c`) |
| Gate 3 essential-authorization decision record, reports 113 and 114, RED/mutation evidence | — | Now part of the PR line | `979f384f8` (`3c331df31`) |
| **O-8 / O-2** | DECIDED 2026-12-04 (direction): phased move to canonical permission codes; no `users.role` authority | Superseded on 2026-12-09/10: phase 1 implemented, see "Decision record — O-8 phase 1" | — |

No permission or grant was added. PR #422 stays Draft and MERGE_NO_GO; Gate 3 is not approved.

## Erratum — O-16 identifier collision
- The 50-recovery-04c report (§D, §M) used **O-16** for the task-creation authorization question (created by any `task.create`/`template.apply` holder in any project of the tenant). Later, the Owner issued decision **"O-16" = grant `project.assign_manager` to System Admin only**, implemented in S4d (code comments, tests, 60 report).
- Resolution (no renumbering of established evidence): the **grant decision keeps O-16** (it is the identifier the Owner issued and that code/tests/report already cite). The **task-creation issue is re-identified as O-17**. Wherever the 50 report says "O-16" about task creation, read **O-17**. The 50 report is intentionally left byte-identical.
- O-17 remains open; no runtime change exists for it. `task.create` enforcement and tenant-scoped project binding (S4c CB-1/CB-2) are unaffected.
- *(Superseded 2026-11-24: O-17 decided — see "Decision record — O-17" below.)*

## Decision record — O-16a (2026-11-21)
Owner: "KEEP SYSTEM ADMIN SELF-APPOINTMENT PROHIBITED." (1) System Admin may appoint another eligible user as PM within the authorised tenant; (2) System Admin must not appoint itself; (3) existing O-15/O-16 security tests are preserved unmodified; (4) no escalation through `users.role`, `project.update` or an administrator bypass.
Implementation status: already in the working tree (self-appointment guard in `app/Support/ProjectPmAssignment.php::allows()`); verified by `UatRecovery04dPmAssignmentTest::test_O16_a_holder_cannot_self_appoint_as_pm_but_can_appoint_someone_else` plus the unchanged 04b/04c tests (`test_pm_authority_cannot_be_taken_by_editing_pm_id`, `test_O15_system_admin_cannot_reacquire_task_authority_by_claiming_unmanaged_projects`, `test_a_system_admin_cannot_self_claim_an_unassigned_project`).
## Decision record — O-17 (2026-11-24)
Owner, in chat: "DECISION: APPROVED_FOR_BOUNDED_LOCAL_IMPLEMENTATION" for O-17 Option B together with CB-3/CB-4. Contract: task creation requires (1) the same tenant as the project, (2) canonical `task.create` (template application: also canonical `template.apply`) through real RBAC grants, and (3) the project's current PM (`pm_id`) or an active `project_user_roles` participant. "No implicit System Admin or super_admin bypass." "No authority derived only from users.role." O-17g: keep the System Admin membership API; PM-managed participation deferred to S5. Limits: no commit/push/merge/deploy, no grants/revocations, no migration, no middleware rewrite, no O-18 or split_percent change.

Implementation status: local patch, uncommitted, verified on SQLite and isolated MariaDB 10.4 (`99-o17-implementation-report.md`); MySQL 8 not verified. Sub-decisions still requiring the Owner: O-17h (middleware `super_admin` short-circuit for non-creation routes), O-17i (relationship rule for change-request apply), O-17j (`task.assign` for an assignee named at creation), O-17k (project creators must name themselves PM or be added as participants), and the O-17d template-assignee deviation (99 §9).

**Pre-push gate (2026-11-24).** Owner, in chat: "O17_APPROVED_FOR_CONDITIONAL_COMMIT_AND_PUSH".
- **O-17i decided.** Change-request apply creates a task, so the actor must hold `change-request.apply` and `task.create`, belong to the project's tenant, and be the project's PM or an active participant.
- **RED.** The gate's case (a non-participant holding `change-request.apply`, on another project in the same tenant) was allowed by the pre-gate patch.
- **Fix.** The full contract is now enforced through `TaskCreationAuthority`, with no new exception.
- **Template-assignee 422 confirmed.** The Owner listed "Template assignee outside project: 422" as approved behaviour.
- **Still not approved for this commit:** O-17h, O-17j and O-17k.
- See 99 §11.

## Decision record — O-18 (2026-11-24)
Owner, in chat: "Option D (26 codes)". The decision is the one proposed in `95-o18-decision-package.md` §5.

**The approved Project Member set** has 26 codes and must be the same on every seed run:
- The 20 codes a first seed grants today.
- Plus `task.view`, `site_diary.view`, `design-item.view`, `material.read`, `material-receipt.view` and `material.view`.

**Withheld from Project Member:**
- `crm.view`, `contract.view`, `boq.view` and `vendor.view`, which are commercially sensitive.
- `event-record.view`, until the activity feed is filtered by module permission.

**Status (as first recorded, superseded below):**
- Decision recorded only. No seeder, permission, grant/revoke, seed-order or test change had been made.
- Implementation was to meet implementation criteria I-1..I-5 and regression criteria R-1..R-8 in `95-o18-decision-package.md` §8, under its own Owner authorization.

**Status update (2026-11-24):**
- The Owner authorized local implementation ("Implement O-18 Option D locally") and then "Commit and push".
- Implemented in commit `103bc5c19` on `integration/uat-recovery-s1-s4d` (PR #422, still Draft). Seed order is unchanged; the six codes are granted by `ZenaProjectManagerRolePermissionSeeder`.
- CI on `103bc5c19`: 35 of 35 checks pass.
- Not merged, not deployed. No staging or production permissions were read or changed.
- PR #422 stays MERGE_NO_GO for the open items below and the other PR merge blockers.

**P-1 decided (2026-11-24).** Owner: "YES — INCLUDE PROJECT MANAGER". Project Manager gets the same six codes and keeps its other grants. The patch implementing this was verified locally the same day and committed as `103bc5c19`; see `97-o18-implementation-report.md`.

Following the Owner's instruction, re-seeding is now additive: grants an administrator added by hand are never deleted.

**Still open within O-18:**
- The convergence approach for existing environments (§7). Re-running the seeder or `production:rbac` does **not** remove the five withheld codes from an environment that already holds them.
  - Production is likely in that state, because `production:rbac` granted them to Members on its first run before this patch.
- Read-only access to the production grant inventory.
- Whether S-1 and S-2 get their own Work IDs.

**Effect on existing environments:**
- Environments seeded more than once currently hold 31 codes. They keep them until an approved convergence step revokes the 5 withheld codes, with a dry run and audit.
- Nothing is revoked automatically.

## Decision record — Gate 3 essential authorization (2026-12-04)

The Owner issued "OWNER GATE 3 DECISION IMPLEMENTATION" in chat for Work ID OWN-2026-024, baseline `502975c80`.

**Limits:** no commit, push, merge, deploy, H0, `production:rbac`, production data access, or self-approval of Gate 3. The decisions below are quoted from the Owner and are not agent-approved. The rows earlier in this register stay as history.

| ID | Owner decision (verbatim in substance) | Reconciliation with report 113 and the code (2026-12-04) |
|---|---|---|
| **O-8 / O-2** | Phased migration to canonical, revocable permission codes. No legacy `users.role` authority. No blanket replacement of the 298 routes. | Matches 113 §2.1 option B. Only a per-route-group plan is prepared (`114` §5); no route is changed in this round. |
| **M4-a** | Deterministic equal division of 100 % among primary assignees. Reviewer/watcher = explicit 0 %. Never treat NULL as zero. | Matches 113 §2.2 option A. **Gap found:** the remainder went to "the first" primary assignee in database row order. When assignees are selected by project role, that order is not defined (no `ORDER BY`), so the division was not deterministic. Fixed by ordering primary assignees by user id (`114` §2). |
| **O-17j** | Creating a task with assignees requires `task.assign` in addition to `task.create`. No role-name or Owner bypass. | Matches 113 §2.3 option A. Scope is every creation path that names an assignee or writes an assignment row: direct, v1, bulk, import, template applies and change-request apply. Watchers are not assignments. |
| **O-17k** | The project creator gets no implicit task-creation authority. PM status or active project participation is required under the existing O-17 rules. | Matches 113 §2.4 option A. This is already the behaviour; it is now pinned by an explicit test. |
| **O16-1** | Design approved for the tenant Owner to appoint or replace a PM inside the same tenant. The existing self-appointment denial is preserved. No implicit global System Admin authority. Explicitly reconcile with the original O-16. No production grant. | **Narrower than 113 §2.13 option A**, which proposed *granting* `project.assign_manager` to the Owner role. That grant is **not** approved and is not made. The prepared design uses the existing canonical, revocable **Owner authority** (`RbacProtection::hasOwnerAuthority`: active user, Owner role and the real grant `admin.company.manage`) together with `project.update` and the same tenant, so no new grant is needed. O-16 stays as it was: the recipients of `project.assign_manager` remain System Admin only. It is prepared as a separate change (`114` §4), not part of the essential patch. |

## Decision record — F-2 Option B and PM security integration (2026-12-04)
**Owner decisions (verbatim identifiers):**
- O16-1: the design is approved. The tenant Owner may appoint or replace the PM of a project in their own tenant. The self-appointment denial stays, and there is no new grant.
- F-2 Option B, `F2_F3_F3B_CONDITIONAL_INTEGRATION_APPROVED`, followed by the instruction to integrate B, B-1, L-1, F-2, F-3 and F-3b:
  1. Cấm người chuyển đổi CRM tự bổ nhiệm mình làm PM thông qua thao tác chuyển đổi.
  2. Không cấm người đó trở thành PM nếu được người khác có thẩm quyền bổ nhiệm hợp lệ.
  3. Giữ nguyên quyền chuyển đổi CRM đã được cấp; không tự mở rộng quyền `project.assign_manager`.
  4. Áp dụng kiểm tra danh tính nhất quán trên MySQL và SQLite, kể cả trường hợp ULID khác chữ hoa/thường.
  5. Kiểm thử RED/GREEN, tenant isolation, quyền đã thu hồi và audit.
  6. F-3b: không cho phép tạo mới dự án với `pm_id` sai định dạng chữ hoa/thường so với ID đã lưu.
- Superseded: the earlier note that F-2 was "pinned as current behaviour", which left the converter able to become PM. Option B replaces it. O-16 is unchanged: `project.assign_manager` stays System Admin only.

**Integration status:** PM security integration on `integration/uat-recovery-s1-s4d` (PR #422, Draft). Each change is applied once, with its original commits and SHAs preserved. Change A (M4-a, O-17j/k) is **not** included.

| Change | Commits | Content | Independent review |
|---|---|---|---|
| B: O16-1 | `3b147d681` | Owner authority in `ProjectPmAssignment::canChange` | approved; B-1 had to be filed |
| B-1 | `a141ecefa` | bulk `manager_id` alias routed through the PM rule | approved |
| L-1 | `073060969` | test: the per-row savepoint undoes a PM change whose audit fails | covered by the integration review |
| F-3 | `e1f81487f` | the PM rule compares the resolved stored id, so a case-changed ULID cannot self-appoint | approved |
| F-3b | `4a2bf848a`, `356141780` | creation refuses a case-changed `pm_id`; edits stay with the PM rule | approved after the R-1 fix |
| F-2 | `60e6a84e5`, `788ec6ca8` | CRM conversion audits the first PM and never makes the converter the PM (Option B) | approved |

**Still open:**
- PR #422 stays MERGE_NO_GO, and these changes are not Gate 3 acceptance.
- The pre-existing review follow-ups:
  - F-1: an unrouted `ProjectBulkController::bulkAssign`;
  - F-4: bulk project update requires only `auth.bulk.manage` for the other fields.
- The open items listed in the 2026-12-03 reconciliation.

The evidence and the integration review are in the OWN-2026-024 handover; CI is recorded against the pushed head.

## Decision record — F-A: no self-appointment at manual project creation (2026-12-04)
**Background.** The integration review of `423541466` found F-A (Medium, pre-existing): a person creating a project by hand could name themself as its PM. This worked on the API (`/api/zena/projects`, `/api/projects`) and on the web create form (`/app/projects`).

**Owner decision (verbatim), to be fixed before Gate 3:**
1. Sửa riêng đường tạo dự án thủ công để không ai tự bổ nhiệm mình làm PM.
2. Dùng cùng cơ chế xác minh danh tính đã áp dụng tại F-3/F-3b.
3. Giữ khả năng người có thẩm quyền bổ nhiệm một PM khác trong cùng tenant.
4. Test RED/GREEN: tự bổ nhiệm, ID khác chữ hoa/thường, khác tenant, quyền bị thu hồi và kiểm toán.
5. Chứng minh không tạo dự án hoặc ghi audit bổ nhiệm sai khi request bị từ chối.
6. Chạy Recovery MySQL 8, SQLite và kiểm toán độc lập bản vá.
7. Đề xuất commit riêng sau khi xác minh.

**Fix.**
- `ProjectFormRequest` refuses a creation `pm_id` whose resolved stored id is the caller's own id (422).
- `ProjectService::resolvePmId` refuses the same for any caller that bypasses the form request.
- Both compare on the resolved stored id, as in F-3/F-3b.
- Naming another same-tenant user is unchanged.

**Superseded assertion.** `UatRecovery04bTaskSurfaceTest` asserted that the creator could name themself as PM through the web form. That assertion was changed because of this decision, not to make a test pass. The web path now names another PM, and the self case is shown to create nothing. The task-management flow test now has another authorised user appoint the PM. Its purpose is unchanged.

**Consequence for the Owner (relates to O-17k, still open).** Under O-17, a user may create tasks in a project only as its PM or as an active participant. Creating a project does not make the creator either of these. So a creator can no longer create tasks in a project they just made until another authorised user either appoints them as PM (the appointment is audited) or adds them as a participant. Whether adding a participant is audited has not been verified here.

**Owner re-confirmation:** `FA_PROJECT_CREATION_SELF_APPOINTMENT_REPAIR_APPROVED`. The creator may not name themself as PM, and that includes the Owner and System Admin. The rule applies to the API and the web form, including ULIDs that differ only in letter case. The creator may still become PM when someone else with authority appoints them, and that appointment is audited.

**Status:** local commits on their own branch. Not pushed. Not Gate 3 acceptance.
- `ff3268b07`: the fix.
- A follow-up commit for review findings L-1, L-2 and L-3:
  - L-1: a test that an edit leaves the current PM unchanged;
  - L-2: the service compares the creator as a resolved stored id;
  - L-3: a corrected code comment, and this consequence note.

## Decision record — DOC-TASK-1: documents linked to tasks (2026-12-08)
**Background.** The Design Pilot v0.1 UAT (report 115, step 7) and the pilot follow-ups (report 116) found that the web document form links a document to a project, never to a task. The API link contract already exists (backlog S2.2: `documents.linked_entity_type` / `linked_entity_id`, `POST|DELETE /api/zena/documents/{id}/link`), but no web screen uses it.

**Proposal put to the Owner (2026-12-08, business language).** Make it a separate work item after Design Pilot v0.1. Default rule: whoever can see a task can see its documents. Benefit: site teams find the right drawing per task. Cost: about one medium work item. Risk: low when done separately. No production effect; reversible.

**Owner decision (verbatim, relayed by the coordinating session):** "Đồng ý đề xuất".

**Recorded consequences.**
- Backlog story `S2.5` (EPIC-2 Document Center) is opened with status `accepted`; it is built on its own local branch, apart from the open-items work and from PR #422 until the Owner approves a push.
- No new permission or grant: linking uses the existing document rules; the only visibility added is the Owner's default rule above.

**Start gate — Design Pilot v0.1 complete: PASSED (assessed 2026-12-08).**
- All eight UAT steps pass in the UI (report 115 §3); independent review PASS at `937a53bda`; CI 37/37 with UAT Recovery on MySQL 8.0.46 (handover, 2026-12-05).
- Every limit listed in report 115 §4 is closed: MySQL verified in CI; review findings H-1, M-1, L-2–L-4 fixed; creator hidden from the PM select and default role shown by label (report 116); dead `App\Services\EnhancedMimeValidationService` removed (`5fcef2ef3`, pushed with PR head `975152276`, CI 37/37). The remaining limit — documents linked to tasks — is this item.
- No separate Owner acceptance step was defined for the pilot; none is claimed here.

## Decision record — LEG-RT-1: legacy-route company leaks; past exploitation and open release risk (2026-12-09)
**Finding.** At the Owner's request ("Kiểm tra ngay", 2026-12-09) the legacy route `/app/tasks/{task}/documents` was checked:
- **Task sub-routes:** it and `/app/tasks/{task}/history` looked the task up with no company filter. A signed-in user of company B resolved company A's task. The response was a 500 that hid the fields, but its error text told a foreign task id apart from an unknown one.
- **Project routes:** the independent review then found that `GET`/`PUT`/`DELETE /projects/{project}` (legacy JSON closures in `routes/web.php`) loaded the project through implicit route-model binding, which runs before `tenant.isolation` sets the company. Reproduced: company B read and renamed company A's project, and deleted it when holding `project.delete`.

**Fix.** Both now resolve the record in the signed-in user's company by its exact stored id, else 404:
- `edbdc43ed`: the task sub-routes, plus the API document link, which now stores the target's own id;
- `355978916`: the project closures.

Tests: `UatRecovery16LegacyTaskSubroutesTenantTest`, `UatRecovery16bLegacyProjectRoutesTenantTest`.

Results:
- MySQL 8.0.46 Recovery 551/551, 0 skipped;
- independent review approved at `355978916f4e520cbd93a76c671846a27efb49b3`;
- pushed to PR #422 on the Owner's "Đồng ý đẩy lên"; CI 37/37.

The sweep found no other registered route of this class: the 15 other implicitly-bound routes check the company, the owner or a policy.

**Owner statement on past exploitation (verbatim, relayed by the coordinating session, 2026-12-09):** "Thực tế mặc dù đã deploy nhưng chưa ai dùng." (The system is deployed, but nobody has used it yet.)

**Recorded consequences.**
- No production log check for past exploitation of LEG-RT-1 is needed, on the Owner's statement that the deployed system has no real users. No production system was accessed for this record.
- **Open risk:** the currently deployed version still contains the LEG-RT-1 leaks, both the `/projects/{project}` closures and the task sub-routes. It stays exposed until a release ships the fix. PR #422 is Draft, and Gate 3 remains `MERGE_NO_GO`.
- **Condition:** before any real user or company is onboarded, a separately accepted release task, with Reserved-Matter approval, must ship these fixes to production. This record does not authorise a release, a deploy or any production action.

## Decision record — O-8 phase 1: dashboard, work logs and notifications (2026-12-09 / 2026-12-10)

**Owner words (verbatim, relayed by the coordinating session).** 2026-12-09: "Làm tiếp" (start O-8 phase 1 without granting anything new; stop for a decision if a canonical role would lose access it needs). 2026-12-10, on the one decision that came back: "Chọn A". Push of the dashboard part: "Đồng ý đẩy lên". 2026-12-10, on Finance (review finding F1): "Đồng ý A1".

**Part 1 — dashboard task assignments (`83658731a`, on PR #422).** Twelve routes (`api/dashboard/...` and `api/v1/dashboard/...`: a task's assignments, a user's assignments and statistics, assignment create/update/delete) moved from the parameterless role-name gate to `task.view` (reads) and `task.assign` (writes). No grant was needed: every canonical role that passed before holds `task.view`.

**The decision (2026-12-10, option A, also closes ILOG-Q1 as A).** Moving work logs and notifications to codes without grants would have cut off the Owner (no `interaction_log.*`) and site_engineer (no `interaction_log.*`, no `notification.read`), who until then passed by role NAME. Option A grants first, then converts. Exactly these grants are added to `production:rbac` (`BASELINE_GRANTS`, additive; a deliberate revocation is never restored):

| Role | Added | Not added (deliberately) |
|---|---|---|
| `super_admin` (Owner) | `interaction_log.read`, `interaction_log.approve` | `interaction_log.create` |
| `site_engineer` | `interaction_log.read`, `interaction_log.create`, `notification.read` | `interaction_log.approve` |
| `Finance` (decision A1) | `notification.read` | every `interaction_log.*` code |

**Finance correction (decision A1, 2026-12-10).** The first version of this record said Finance was "unchanged". That was measured on SQLite only and is wrong for MySQL, the production engine: there the parameterless gate compares role names case-insensitively (`utf8mb4_unicode_ci`), so the canonical `Finance` role passed it as `finance` and reached both the work logs and its own notification inbox. Independent review found this (F1). The Owner chose A1: Finance gets `notification.read` only, so its own inbox keeps working, and Finance **loses the work logs on purpose** (no `interaction_log.*` code).

**Part 2 — route gates (this record's commit).**
- Work logs: `api/v1/interaction-logs` list/show/export, `api/projects/{id}/interaction-logs` (+ `client-visible`), `api/tasks/{id}/interaction-logs` need `interaction_log.read`; create needs `interaction_log.create`; approve needs `interaction_log.approve`. Update/delete need `interaction_log.read` at the gate, and the controller still allows only the creator or an `interaction_log.approve` holder (ILOG-1).
- Notifications: the `api/v1/notifications` inbox (list, unread count, mark one or all read, statistics, show) and `api/dashboard/notifications` need `notification.read`; every inbox action is limited to the caller's own notifications. Creating or editing a notification for somebody else needs `notification.create`, deleting one `notification.delete` (Owner only).

**Who can do what afterwards.**
- Project Manager and Project Member (no grant added; they already held the codes): these routes now open for them, where the role-name gate refused them before. Project Manager: reads, writes and approves work logs (and so changes or deletes any log of its company), and uses its own notification inbox. Project Member: reads and writes work logs, changes or deletes only its own, and uses its own inbox. Neither can create, edit or delete a notification for somebody else.
- Owner: reads every work log of its company, approves, and changes or deletes any of them; it no longer writes new logs itself (option A is "xem và duyệt"; before it could add logs only through the role-name gate).
- site_engineer: reads and writes work logs, changes only its own, reads its own notifications. It can no longer create, edit or delete a notification addressed to somebody else; that ability came only from the role-name gate.
- Finance (decision A1): keeps its own notification inbox (list, unread count, mark read); loses the work logs on purpose, as described above. Before this change it reached both only through the case-insensitive role-name match on MySQL.
- An account with only a legacy `users.role` value no longer opens these routes (O-8 direction: no `users.role` authority). `users.role` itself is not dropped (needs the Q11 production inventory).

**Not changed, recorded as open.** `GET/PUT/DELETE api/v1/notifications/{id}` and `.../statistics` answer 500 to anybody past the gate (they call service methods that do not exist or with the wrong arguments). `POST api/v1/notifications` accepts any `user_id`, including another company's user, for whoever holds `notification.create` (today only the Owner); in practice it is unusable today because its validation expects an integer `user_id` while user ids are ULIDs (answers 422) (review F3). A role whose `interaction_log.create` is revoked but keeps `interaction_log.read` can still edit or delete the logs it wrote earlier, because update/delete are gated by `interaction_log.read` plus the creator-or-approver rule (review F4). A site_engineer calling `approve` now gets 403 instead of the previous 500 (review F5). `api/v1/notification-rules` (broken, 500), the realtime notification routes and `users-v2` are outside phase 1.

**Evidence.** `UatRecovery17bO8Phase1DashboardAssignmentGatesTest`, `UatRecovery17cO8Phase1WorkLogNotificationGatesTest` (RED 11/11 before the change; for A1, RED 2/11 before the Finance grant, then GREEN), the production grant-count pins (Finance 15 → 16, no `interaction_log.*` for Finance), and `UatRecovery09dIlog1InteractionLogIsolationTest` updated for ILOG-Q1 = A.

**Boundaries.** Repository change only: no production or real data was read or changed, and nothing here runs `production:rbac` anywhere. The grants reach an environment only when a separately approved release runs `production:rbac` there. PR #422 stays Draft and MERGE_NO_GO; Gate 3 is not approved.

**Part 3 — phase 1b: task and task-assignment routes (2026-12-11, `26714c945`, local only; independent review approved at `cccb8e24d`).** Authority: Owner instruction 2026-12-10 "làm tiếp các việc còn mở" (relayed) within the O-8 decision; no grant. 13 route+method pairs leave the role-name gate:
- `api/tasks` list/show and `api/projects/{projectId}/tasks`, `api/task-assignments` list/show: `task.view` (all five canonical roles hold it).
- `POST api/tasks`: `task.create` (the controller already required it).
- Edit and delete of a task: `task.view` at the gate. `TaskPolicy` still decides: any assignee may edit its own task (so a site_engineer or Finance assignee keeps that), delete needs the project PM holding `task.update` or a `task.delete` holder.
- Assignment create/change/remove: `task.assign` (`TaskPolicy::assign` already required the project PM holding it).

Probed on MySQL 8.0.46 before the change: no canonical role loses an action that works today. Project Manager and Project Member, refused by name before, now reach these routes with the codes they hold. A legacy `users.role` value alone no longer opens them. Evidence: `UatRecovery17dO8Phase1bTaskRoutesGatesTest` (RED 8/9 before). Not converted, pending an Owner decision because Finance and/or site_engineer would lose working access: `GET api/projects`, `GET api/projects/{project}` (Finance has no `project.view`), `POST api/tasks/bulk/export`, `POST api/projects/bulk/export` (Finance and site_engineer export today; `work.export` is Owner and Project Manager only).

**Part 4 — B1: project reads and bulk export (Owner decision QĐ-O8-1c, 2026-12-11, verbatim "Chọn B1", relayed; local only).** The four routes held back in Part 3 leave the role-name gate:
- `GET api/projects` and `GET api/projects/{project}`: `project.view`. **Grant:** Finance gets `project.view` (16 → 17 codes), so it keeps reading projects. site_engineer, Project Manager and Project Member already hold it. This is the only grant.
- `POST api/tasks/bulk/export` and `POST api/projects/bulk/export`: `work.export`, held by the Owner (super_admin) and Project Manager. **Finance and site_engineer lose bulk export, on purpose** (Owner's choice). Project Member, refused by name before, stays refused (no `work.export`). The other export path, `GET api/auth/bulk/export/*`, also needs `auth.bulk.manage`, which neither Finance nor site_engineer holds.
- `ProjectController@show` still limits one project to its team members, unchanged.
- A legacy `users.role` value alone no longer opens these four routes (O-8).

Evidence: `UatRecovery17eO8B1ProjectReadExportGatesTest` (RED: 5 of its first 7 tests failed before the change; an 8th, added afterwards, guards the other export path and passes before and after). Pins updated on purpose:
- grant counts in `UatRecovery07` and `07c` (Finance 17);
- `RouteNameCollisionInvariantTest` (`projects.show` carries `rbac:project.view`);
- `UatRecovery03b` (its list of routes still on the parameterless gate).
`UatRecovery01` D2, `03` and `03b` used `GET api/projects` as their example of the parameterless gate. They now use `GET api/v1/accessibility/help`, chosen by measurement: legacy accounts 200, database-only roles 403. `GET api/projects/statistics` and `/dropdown` were not usable: `api/projects/{project}` is registered first and catches them (pre-existing). `UatRecovery04b` reads the project list as System Admin, which holds `project.view`. Other test fixtures that reached these routes by role name now hold the code the route needs, through a test-owned role, and keep every assertion. This was found by the independent review at `19a536b88` (changes_requested, F1–F3):
- `work.export`: `LegacyCsvExportSafetyTest`, `ExportTenantIsolationTest` (its `dd()` on a non-200 response is removed; the `assertOk()` after it stays).
- `project.view`: `ProjectApiTest`, `ProjectTest`, `TwoTenantIsolationEvidenceTest`, `TenantRequiredEnvelopeTest`, `TenantIsolationProjectsTest` (mysql-parity).

**Part 4a — F5, project list scope (Owner decision QĐ-O8-F5, 2026-12-11, verbatim "Chọn C1", relayed).** The independent review of B1 (F5, Low) found that `GET api/projects` was never limited to a user's own projects: it lists every project of the company, with task names. Finance, site_engineer and the Owner already saw this list. Since B1, Project Manager and Project Member see it too; opening one project still needs team membership (`ProjectController@show`).
- Decision: keep B1 as built. This is an **accepted interim exposure**: same-company project and task names only, never another company's.
- Follow-up: `docs/roadmap/backlog.yaml` S0.4. The list will show only the projects a user belongs to; the Owner still sees all. Not started; it is proposed as the next item once B1 is pushed. Repository change only; nothing reaches an environment until a separately approved release runs `production:rbac`. PR #422 stays Draft and MERGE_NO_GO.

**Part 5 — S0.4: the project list API shows only the user's projects (Owner decision 2026-12-12, verbatim "Chọn S0.4-A", relayed; local only).** This closes the interim exposure accepted in Part 4a, which was about this API list.
- **Scope, stated plainly:** only the project list API changes, `GET api/projects` and its alias `GET api/zena/projects` (same controller method). The app's own pages are **unchanged**: the Projects page `/app/projects` still lists every project of the company to every signed-in user, and the Tasks page `/app/tasks` still shows tasks with project names from every project. Limiting those pages was a separate Owner decision (found by the independent review, F1); see Part 6 (S0.5, "Chọn W1").
- The API list now shows only the projects the user leads (PM) or takes part in (active participation; a removed one no longer counts), and only with `project.view`.
- The company Owner (canonical Owner authority: role super_admin **and** `admin.company.manage`, never the role name alone) still sees every project of its company. Another company's projects are never listed.
- It applies to every role: in this API list, Finance and site_engineer now see only their own projects. No page of the app calls this API (checked), so no Finance feature depends on its full list, and nothing is granted.
- The rule is the existing `DashboardProjectScope`, the same one the role dashboards use. Opening one project (`ProjectController@show`) is unchanged; it still needs team membership, even for the Owner (pre-existing, review note F9).

Evidence: `UatRecovery17fS04ProjectListScopeTest` (RED 4/5 before; the Owner case already passed).

Fixtures updated because they listed projects they did not belong to; each now leads or joins them, with no assertion weakened:
- `UatRecovery04b`;
- `ProjectTest`;
- `Api/ProjectApiTest`;
- `TwoTenantIsolationEvidenceTest`.

Test-strength fix: the "nothing leaked" checks in `UatRecovery17d`/`17e` compared raw JSON text. Vietnamese names are `\u`-escaped in JSON, so those checks could not fail. They now compare decoded JSON, each with a positive control.

Also fixed: a CI flake in `UatRecovery17TaskUpdateAssignAuthorityTest`, seen on `ff29d3454`. The task factory's random progress hit 100% with status in_progress, so validation refused the update (422). Reproduced, then pinned at 40%. 13 other test files in `tests/Feature/Recovery` create tasks with the same random-progress pattern; they are a follow-up if any of them updates such a task through validation.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 6 — S0.5: the app's Projects and Tasks pages show only the user's projects (Owner decision 2026-12-12, verbatim "Chọn W1", relayed; local only).** It applies S0.4's rule to these two pages only.
- `/app/projects` lists only the projects the user leads (PM) or takes part in (active participation). `/app/tasks` lists only tasks of those projects, and the project names it shows follow the same rule. The rule is the same `DashboardProjectScope` as S0.4 and the dashboards.
- The company Owner (canonical Owner authority: super_admin **and** `admin.company.manage`) still sees every live project of its company and its tasks; tasks of a soft-deleted project no longer appear on `/app/tasks` (review F4). Another company's data never appears.
- Both pages now need `project.view`; before, they needed only a signed-in user of the company. All five canonical roles hold `project.view` (Finance since B1), so no canonical role loses the pages. A legacy `users.role` value alone no longer opens them (O-8). A refused browser visit is sent back with an error message.
- No grant.
- **Assigned tasks (Owner decision 2026-12-12, verbatim "Chọn T1", relayed).** The independent review (F2, reproduced on MySQL) found that, with W1 alone, some assignees would lose their own task from `/app/tasks`:
  - a former PM who is still the assignee after a PM hand-over;
  - a user given a secondary assignment through `Api\TaskAssignmentController@store`, which checks only the company.
  With T1, `/app/tasks` also lists any task assigned to the user, by `tasks.assigned_to`, `tasks.assignee_id` or a `task_assignments` row with role `assignee` (not reviewer or observer, as in `TaskPolicy`), even in a project the user no longer leads or takes part in. Through T1 a user also still sees its own task in a soft-deleted project, which the Owner's list does not show (final review N-4). Only that task appears, not the project's other tasks. The Projects page is not widened by T1. Evidence: `UatRecovery17g` T1 test (RED before T1: the former PM's own task was missing).
- **Not covered by W1 (review F1):** these still show other projects of the company to any user who reaches them. Limiting them would be a separate Owner decision (suggested S0.6):
  - `/app/dashboard` (the 5 most recently updated projects);
  - `/app/workload` (open tasks with project names);
  - `/operator/schedule` (project selector, and tasks with `?project_id=`);
  - `/operator/search`;
  - `/app/calendar`.
  Opening any project by its address (`/app/projects/{project}`, rule O-3) is also unchanged, on purpose.

Evidence: `UatRecovery17gS05AppProjectsTasksPagesScopeTest` (RED 5/6 before; the Owner case already passed).

Tests updated on purpose:
- `UatRecovery01` `test_CHAR_same_tenant_non_member_can_read_project_and_task_list` pinned the old O-3 behaviour. It now asserts the W1 rule: the non-member, holding `project.view`, still opens the project page (unchanged) but no longer sees that project's tasks in the Tasks list. Its name is kept because `00-decision-package.md` cites it.
- Fixtures that opened these pages without `project.view` now hold it through a test-owned role, and lead the project where they check a task on the page:
  - `AccessibilityTest`;
  - `RouteOwnershipReconciliationTest`;
  - `WorkloadPageTest`;
  - `BlockerUiTest`;
  - `OperatorPlatformUiTest`.
- `ButtonAuthorizationTest`: its six legacy-role personas hold `project.view` through a test-owned role.
- `OperatorNavigationTest`: its "baseline route" example moves from `app.tasks` to `app.calendar`, because `app.projects` and `app.tasks` left `OperatorNavigationComposer::KNOWN_BASELINE_ROUTES` (they now carry `rbac:project.view`, so the menu shows them only to holders of that code).
- No assertion was weakened.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 7 — S0.6: the same rule on Dashboard, Calendar, Operator schedule, Operator search and Workload (Owner instruction 2026-12-12, verbatim "Làm S0.6"; Workload by Owner decision "Chọn WL-1"; relayed; local only).** Rule as in S0.5: the company Owner (canonical Owner authority) sees every project of its company. Everyone else sees only the projects it leads or takes part in, plus tasks really assigned to it (T1, `task_assignments` role `assignee`). Another company never appears. No grant. Pages:
- `/app/dashboard`: the "recent projects" list and the activity feed. The feed keeps events with no project; the Owner OK'd limiting it. The plain counts (projects, tasks, team) stay company-wide, as the Owner accepted.
- `/app/calendar`: tasks follow the S0.5 Tasks-page rule, including T1. The shared helper `App\Support\VisibleTaskScope` is now used by `/app/tasks` and `/app/calendar`.
- `/operator/schedule`: the project selector lists only visible projects. Asking for another project by `?project_id=` shows none of its tasks.
- `/operator/search`: results for projects, RFIs, submittals, change requests, contracts, NCRs and site diaries come only from visible projects. Records without a project are unchanged, and materials and vendors (company catalogues) are unchanged. Finance holds no contract permission, so no role needed a wider search.
- `/app/workload` (Owner decision "Chọn WL-1"): the Owner and holders of `task.assign` (Project Managers, who allocate work) keep the whole-company view, so they can see who is overloaded across projects. **Accepted residual:** PMs see task names from projects they are not on. Member, Finance and site_engineer see only work of their own projects plus work really assigned to them. Design items follow the same rule (own project, or assigned to the user). The people list still names every company user.

Unchanged on purpose: opening a project by its address (`/app/projects/{project}`, O-3); the full activity log page; My Work, which already shows only the user's own assigned work.

Not covered, all pre-existing; found by the independent review of S0.6 (F3/F4), recorded as backlog items, not started:
- S0.9: pages that still show other projects' data to non-Owners:
  - `/operator/site-diaries`;
  - `/operator/design-items`;
  - `/app/documents/create`, which lists every task name in the company;
  - the project drop-downs on `/app/documents` and `/app/tasks/create`;
  - for a PM in no project, `/app/documents/approvals` and `/operator/change-requests/create`.
- S0.10: the schedule's write routes. Deleting needs `task.delete`, held only by `super_admin`, company-wide, so a `super_admin` without Owner authority can still delete tasks in projects it cannot see. Creating does not need `project.view`. The schedule's read side is closed by S0.6.
Precision (review F5): on MySQL every searched project-bound table requires a project, so "records without a project are unchanged" applies in practice only to activity events.

Evidence: `UatRecovery17hS06PagesScopeTest`. It was RED before on every page for non-Owner roles. On Workload, the Owner and PM rows already passed, as WL-1 intends. Fixture updated: `OperatorPlatformUiTest` (the schedule user holds `project.view`).

Recorded, not started:
- backlog S0.8: the search page does not check per-type permissions. For example, someone without `contract.view` can still find contract titles of their projects. This was found during S0.6 and predates it.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 8 — S0.7, S0.8 and S0.9 (Owner instruction 2026-12-15, verbatim "làm luôn cả 3 việc bạn vừa đề cập", relayed; local only).** No grant; nobody gains a view.
- **S0.7 (bug).** `POST api/v1/tasks` with an assignment that leaves out `role` failed with a 500 and saved nothing, because `TaskService::createTaskAssignments` wrote `role` null into a NOT NULL column. It now stores `assignee`, the column default and every other writer's default; an explicit role is kept and an unknown one is still refused (422). The error response also echoed the SQL statement; with the bug gone this path no longer reaches it, but the generic 500 message of that controller still includes the exception text (pre-existing, not changed here). The update path (`PUT api/v1/tasks/{task}`) cannot carry assignments: `UpdateTaskRequest` has no rule for them, so `validated()` drops them. Evidence: `UatRecovery17iS07AssignmentRoleDefaultTest` (RED 3/4 before: NOT NULL constraint).
- **S0.8 (search permissions).** `/operator/search` now shows a result type only to holders of the code that type's own page requires: `project.view`, `rfi.view`, `submittal.view`, `change-request.view`, `contract.view`, `material.view`, `vendor.view`, `site_diary.view`, and `inspection.view` for NCRs (their results open the inspection NCR page). The check is `User::hasPermission`, as the route gate, so revocations apply. With the canonical grants: the Owner keeps every type; Project Manager keeps projects, change requests, materials and site diaries; Project Member keeps projects, materials and site diaries; Finance and site_engineer keep projects only. **What each role stops seeing are titles of records whose page it cannot open today**, so no role loses anything it can use, and no Owner decision was needed. The S0.6 project scope is unchanged. Evidence: `UatRecovery17jS08SearchPermissionTest` (RED 4/4 before), including a check that, for every role and for the 7 types with a list page (RFI, submittal, change request, contract, material, vendor, site diary), the type is shown exactly when its page opens; projects and NCRs are covered by the expected-results table.
- **S0.9 (remaining pages).** The S0.5 rule (Owner sees the company; others only projects they lead or take part in) now also applies to:
  - `/operator/site-diaries`: the list and its project filter;
  - `/operator/design-items`: items of the user's projects, or assigned to the user (the S0.6 Workload rule);
  - `/app/documents`: documents of the user's projects, plus documents it uploaded or is the designated approver of; the project filter likewise. This list was not named in the S0.9 backlog entry (only its filter was) but showed every document of the company to anyone signed in, so it follows the same rule;
  - `/app/documents/approvals`: documents of the user's projects plus those it is the designated approver of (GAP-033 lets the PM pick a `document.approve` holder on the project's team list, `project_team_members`, which is separate from participation, so such an approver outside the participants keeps its work); the project filter likewise;
  - the project lists on `/app/documents/create` (and its task list), `/app/tasks/create` and `/operator/change-requests/create`.
  Side effect: the scope counts only live projects, so on site diaries and design items the Owner no longer sees records of a soft-deleted project (as on `/app/tasks` since S0.5).
  Evidence: `UatRecovery17kS09RemainingPagesScopeTest` (RED 6/6 before).
  Fixtures updated, no assertion changed: `DocumentApprovalsPageTest` (the approver takes part in the project and holds `project.view`), `FieldPagesMobileLayoutTest` (the engineer leads the project and holds `project.view`), `OperatorSiteOpsUiTest` (holds `vendor.view` for the vendor search case), `UatRecovery17h` search test (holds the result types' view codes through a test-owned role, since it pins project scope only).
- **Still open, recorded, not started:** opening a site diary, design item or document by its address is unchanged (as O-3 for projects). The create forms for site diaries and design items, and the schedule's writes, were then S0.10 (Part 9).

Pushed 2026-12-15 on Owner "Đồng ý đẩy lên" (relayed) as `d7e7bb93b`; CI 37/37. The Owner was told that PMs no longer see, on Duyệt tài liệu, pending documents of projects they do not manage, join or approve (review R-1).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 9 — S0.10: the schedule's writes and the site-diary / design-item create forms (Owner instruction 2026-12-15, verbatim "Làm S0.10", relayed; local only).** No grant; nobody gains a view.
- **Edit and delete on `/operator/schedule/tasks/{id}`** act only on a task the user may see: a task of a project it leads or takes part in, or a task assigned to it (`VisibleTaskScope`, the `/app/tasks` rule including T1). A hidden task is answered like a missing one ("Không tìm thấy công việc."). Before, the edit was already limited by `TaskPolicy::update` (assignee or the project's PM), but deleting needed only `task.delete`, which the role super_admin holds company-wide, so a super_admin without Owner authority could delete tasks in projects it cannot see. The Owner (canonical Owner authority) still deletes anywhere in its company, never in another.
- **Create on the schedule is unchanged.** It reaches `Api\TaskController::store`, whose O-17 rule already allows only the project's PM or an active participant holding `task.create`. The backlog entry also said "creating needs `project.view`"; that was **not** added, because it would make this one creation route stricter than the four others (`api/zena/tasks`, `api/tasks`, `api/v1/tasks`, `/app/tasks`) for the same act, and every canonical role holding `task.create` already holds `project.view`. A guard test pins the O-17 limit on this route.
- **`/operator/site-diaries/create` and `/operator/design-items/create`** list only the user's projects (the Owner: the whole company); the diary form's autofill (weather, manpower, equipment from the last diary) comes only from those projects. Saving a diary or design item into a project the user cannot see is refused ("Không tìm thấy dự án.") and nothing is stored. With the canonical grants only the Owner holds `site_diary.create` and `design-item.manage`, so no canonical role loses anything; the rule matters for custom roles and for a super_admin without Owner authority.

Evidence: `UatRecovery17lS10ScheduleWritesAndCreateFormsTest` (RED 3/6 before: the hidden-project delete, and both create forms; the other 3 are guards that pass before and after: the Owner deletes in its company only, edits including the assignee path, creation limited by O-17). The full run then showed two older test files whose user was an `admin` with `design-item.manage` or `site_diary.create` but outside the project (`OperatorDesignItemUiTest`, `OperatorSiteOpsUiTest`, 5 tests); their fixtures now make that user the project's PM and grant `project.view`, the same fixture change as S0.9's `FieldPagesMobileLayoutTest`. No assertion changed.

Independent review of `479f5efa7`: changes_requested, no code defect; fixed in the next commit.
- F1: the backlog's acceptance criterion was rewritten to what was built. Edit and delete use the `/app/tasks` rule, so a user who holds `task.delete` without Owner authority may still delete a task that is really assigned to it in a project it does not see (it already sees that task on `/app/tasks`). Creating keeps O-17 (above).
- F2: in `OperatorSiteOpsUiTest` the "project without a diary" is now the user's own project, so its absence from the autofill proves it has no diary, not that it is hidden.
- F3: the visibility check on edit is a second layer behind `TaskPolicy::update`, which already refuses these edits; no test can isolate it. The edit test is a guard and is now named so.
- F4: on the schedule the Owner can no longer edit or delete a task of a soft-deleted project or a task with no project. The schedule never shows such tasks.
- R-2 wording also corrected in a code comment (`Web\DocumentController::approvals`).

Still open, recorded, not started: opening a site diary, design item or document by its address (as O-3). Also (review F5): `DELETE api/zena/tasks/{id}` and `DELETE api/tasks/{task}` still let a `task.delete` holder without Owner authority delete tasks of projects it cannot see, and answer 403 (hidden) vs 404 (missing); `POST api/zena/site-diaries` and `POST api/zena/design-items` still accept any project of the company.

Pushed 2026-12-16 as `5e16788df` (fast-forward from `d7e7bb93b`, Owner "Đồng ý đẩy lên", relayed); CI 37/37; PR still Draft, auto-merge off.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 10 — S0.12: the API write routes left open by S0.10 (Owner choice 2026-12-16, typed in the side session: "Làm tiếp việc còn mở", then, of four open items offered, only "API xóa/tạo"; local only).** No grant; nobody gains a view.
- **Deleting a task** through `DELETE api/zena/tasks/{id}`, `DELETE api/tasks/{task}` and `DELETE api/v1/tasks/{task}` now acts only on a task the user may see (`VisibleTaskScope`, the `/app/tasks` and schedule rule: a task of a project it leads or takes part in, or a task really assigned to it). The Owner (canonical Owner authority) still deletes any task of its company, including one with no project or of a soft-deleted project. A task the user may not see is answered exactly like a missing one (404), so the answer no longer reveals that it exists (before: 403 for hidden, 404 for missing).
- **Creating a site diary or design item** through `POST api/zena/site-diaries` and `POST api/zena/design-items` accepts only a project the user may see; a hidden project is answered exactly like one that does not exist (422 on `project_id`, same message) and nothing is stored. The Owner still creates in any project of its company.
- **O-10 narrowed.** The 04b report recorded under O-10 that a holder of `task.delete` without a relation "still deletes". That is now limited to tasks it may see; taking part in the project is enough (no need to be PM or assignee, or to hold `task.update`). With the canonical grants only the Owner holds `task.delete`, so no canonical role loses anything; the change matters for custom roles and the legacy seeded "System Admin". The O-10 guard test was rewritten to this contract (it also pins the hidden case), as the 04b round did for the S4 tests.
- `api/v1/tasks/{task}` was not named in the S0.10 review (F5) but had the same gap, so it is included.

Evidence: `UatRecovery17mS12ApiWritesTest` (RED 3/6 before: hidden delete on the three routes with the 404-like-missing check, and both API creates; the other 3 are guards that pass before and after: T1 assigned task stays deletable, the Owner deletes in its company only, the Owner creates anywhere in its company). Fixture changes, no assertion weakened: `TaskTest` (user gets `project.view`), `Api\SiteDiaryApiTest` and `Api\DesignItemApiTest` (each company's user is PM of its projects and holds `project.view`), `UatRecovery04TaskOwnershipTest` (to keep pinning the delete policy's clean 403, the legacy member is made an assignee just before the delete call, after the update call it must still be refused).

Independent review of `c2ed970d5`: changes_requested, fixed in the next commit.
- F1: the create check ran after the other field checks, so with a second invalid field a missing project got one more error than a hidden one, and the answer still told them apart. The visibility test now sits inside the single `project_id` exists rule, so both answers are the same error set in every case.
- F2: the test compared a key this API does not use (errors are under `error.details.data`), so "hidden answered like missing" checked nothing; it now compares the real errors, with and without a second invalid field.
- F3: a new guard pins the Owner's delete of a task of a soft-deleted project (7 tests in all).
- Out of scope, not checked or recorded only: deleting task assignments and dependencies, bulk status change, site-diary and design-item actions by id (as above); a second, unregistered site-diary store/destroy in `routes/api_zena.php`.

Still open, recorded, not started: opening a site diary, design item or document by its address (as O-3); S0.5a; S0.11.

Pushed 2026-12-16 as `a461cd6f7` (fast-forward from `5e16788df`, Owner "Đồng ý đẩy lên", relayed); CI 37/37; PR still Draft, auto-merge off.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 11 — S0.13: opening a record by its address, and deleting task assignments and dependencies (Owner instruction 2026-12-16, verbatim "Làm tiếp", relayed, answering the proposal to close the recorded open items; local only).** No grant; nobody gains a view. No new business decision: each record opens under the rule its list page already has (S0.9).
- **Opening one record** by its address follows its list page, and a record the user may not open is answered exactly like a missing one (404, same body, in HTML and when the web page is asked for JSON):
  - a site diary (`/operator/site-diaries/{id}`, `GET api/zena/site-diaries/{id}`): its project is one the user leads or takes part in;
  - a design item (`/operator/design-items/{id}`, `GET api/zena/design-items/{id}` and `/documents`): as a site diary, or it is assigned to the user;
  - a document (`GET` of `api/documents/{id}`, `api/v1/documents/{id}`, `api/zena/documents/{id}`, `api/documents-simple/{id}`; `/download` on `api/documents` and `api/v1/documents`; `/versions` on all three): as a site diary, or the user uploaded it or is its designated approver (so an approver outside the project still opens what it must decide, as on the approvals list).
  - The Owner (canonical Owner authority) opens any record of its company, including one of a soft-deleted project. The check comes before the permission check, so a hidden record is never answered 403 (which told that it exists).
- **Deleting a task assignment** (`DELETE api/dashboard/assignments/{id}`, `api/v1/dashboard/assignments/{id}`, `api/task-assignments/{id}`, `api/v1/task-assignments/{id}`) and **a task dependency** (`DELETE api/zena/tasks/{id}/dependencies/{dependencyId}`) act only on a task the user may see (`VisibleTaskScope`, as S0.10/S0.12); a hidden task is answered like a missing one (before: 403).

Evidence: `UatRecovery17nS13OpenByIdTest` (RED 5/5 before, GREEN: every route above, hidden vs missing compared on status and body, the list-page exceptions, the Owner, another company). After independent review (changes requested): the two web pages asked for JSON told a hidden record from a missing one (message named the model and id only for a missing one); they now throw the same not-found error as a missing record (RED 2 → GREEN), and a sixth test shows the Owner still opens a diary, design item and document of a soft-deleted project (it fails when the Owner rule is removed). Fixture changes, no assertion changed: `DocumentApiTest` (user is PM with `project.view`), `Api\DocumentManagementTest` (the view-only user takes part in the project, `project.view`), `UatRecovery03DocumentPolicyAlignmentTest` (the seeded System Admin takes part in the document's project), `Zena\BlockerUiTest` (the viewer takes part, `project.view`), `UatRecovery08SplitPercentTest` (the legacy seeded "Project Manager" lacks `project.view`, which the canonical PM holds; a test-owned role adds only that code).

Found, not changed (recorded): the parameterless legacy gate on `api/documents/*` admits only legacy role names (`project_manager`, `viewer`, …), so the canonical "Project Manager" cannot use those routes at all; `api/zena/documents/*` is not affected by that gate. The canonical Project Manager also gets 403 on `api/zena/documents/*` and `api/documents-simple/*`, because it holds `document.read`, not `document.view`; no grant is changed here.

Still open, recorded, not started: editing or acting on a site diary, design item or document by id (update, submit, approve, status, link, archive, delete …) still checks only the permission; `GET api/task-assignments/{id}` and `api/v1/task-assignments/{id}` (show) are not scoped; updating an assignment (`PUT` on the four assignment routes) answers a hidden task's assignment 403 and a missing one 404, the same existence leak S0.13 closes for delete; `GET .../tasks/{taskId}/assignments` lists the assignees of a task the user may not see; `GET` and `POST api/zena/tasks/{id}/dependencies` are not scoped (only the delete is); the API lists of documents, site diaries and design items are not scoped as their web pages are; the client portal's design items; S0.5a; S0.11.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

Pushed 2026-12-16 on Owner "Đồng ý đẩy lên" (relayed) as a fast-forward `a461cd6f7..f3f4a978c` (5 commits, including the independent-review fixes F1–F3 and R1; review `approved`, bound to `f3f4a978c`). PR #422 stays Draft, auto-merge off, MERGE_NO_GO. CI there: 36/37; the one failure, Security Vulnerability Scan, came from new Symfony advisories, not from this change (SEC-DEP-4).

SEC-DEP-4 was pushed 2026-12-17 on Owner "Đồng ý đẩy lên" (relayed) as a fast-forward `f3f4a978c..1644e4e23` (1 commit; review `approved`, bound to base `f3f4a978c` plus the file hashes). PR #422 stays Draft, auto-merge off, MERGE_NO_GO; CI there 37/37 (as reported by the coordinating session).

**Part 12 — S0.14: acting on a site diary or design item by its address (Owner instruction 2026-12-17, verbatim "Làm tiếp việc còn mở", relayed, with the instruction to take the highest-risk bounded open item; local only).** No grant; nobody gains a view. No new business decision: acting on a record follows the rule for opening it (S0.13), which follows its list page (S0.9). Every role that may act already sees these records only under that rule, so nobody loses an action on a record it can open.
- **Why this slice first:** of the items left open in Part 11, these are writes, not reads. Before, a user holding the permission (`site_diary.create`, `site_diary.approve` or `design-item.manage`) could change, submit or **approve** a site diary, and change, move, re-status, upload to, block or unblock a design item, in any project of its company, including one it cannot open or list (the policies check only the company and the permission; measured: the API answered 200 and changed the record).
- **Site diaries:** `PUT api/zena/site-diaries/{id}`, `POST .../submit`, `POST .../approve`, and the web `/operator/site-diaries/{id}/submit` and `/approve` (which call the API) act only on a diary whose project the user leads or takes part in. A hidden diary is answered exactly like a missing one (404, same body; the web form gets the same redirect and message) and is not changed.
- **Design items:** `PUT api/zena/design-items/{id}`, `POST .../status`, `POST .../documents`, and the web `/operator/design-items/{id}/status`, `/documents` (which call the API), `/block` and `/unblock` act only on an item whose project the user may see or that is assigned to the user (as its list page). A hidden item is answered like a missing one and is not changed (no file is stored on it).
- **Moving a design item:** `PUT api/zena/design-items/{id}` accepts a new `project_id` only if the user may see that project, inside the one `exists` rule as on create (S0.12), so a hidden project fails exactly like a missing one (422).
- The Owner (canonical Owner authority) still acts on any record of its company. Another company's record stays unreachable.

Evidence: `UatRecovery17oS14ActByIdTest` (RED 3/3 before: the hidden diary and item were changed with 200, and the move into a hidden project succeeded; GREEN: every route above, hidden vs missing compared on status and body (API) or on redirect, flash message and errors (web), the record row compared before and after, the assigned-item exception, the Owner, another company). Each fix was also removed on its own and the test fails each time (web block/unblock; the move rule). Fixture changes, no assertion changed: `Zena\BlockerTest` and `Zena\DesignItemRevisionCycleTest` (the acting user leads the project and holds `project.view`, as `BlockerUiTest` in S0.13). Full validation on the change (SQLite unless named): Feature 2754, Integration 31, API 825, Performance 29, Hygiene 3, PHPStan and SSOT lint clean; Unit 960 with the 5 known `EvidenceFreshnessLiveCheckTest` failures (unchanged); Recovery inventory on MySQL 8.0.46 658/658 and parity 9; Dusk 26/26.

INDEPENDENT_REVIEW (2026-12-17, a separate agent session): **approved**, bound to base `1644e4e23` plus the 8 file hashes, committed unchanged as `ae06c60a7`. It confirmed RED 3/3 and GREEN, 9 of 9 single-check removals caught, no existence leak (another field invalid, user without the permission, web HTML and JSON), no change or stored file on refusal, and no loss for any canonical role. Findings, not fixed in the reviewed commit: F1 (Low, test gap) the JSON answer of web block/unblock is not asserted (the code is correct; a probe returned identical JSON); I1 (Info) the move rule also refuses an assignee who re-sends its hidden item's current `project_id`, and the Owner moving an item into a deleted project; I3 (Info, unrelated, found, not changed) `TodayPerformanceTest::test_query_count_does_not_grow_with_rendered_row_count` fails on 2026-12-17 also with the base code, likely date-dependent.

Still open, recorded, not started: editing or acting on a document by id (update, submit, approve, decision, link, archive, publish, versions, delete …) still checks only the permission; `GET api/task-assignments/{id}` and `api/v1/task-assignments/{id}` (show) are not scoped; updating an assignment (`PUT` on the four assignment routes) answers a hidden task's assignment 403 and a missing one 404; `GET .../tasks/{taskId}/assignments` lists the assignees of a task the user may not see; `GET` and `POST api/zena/tasks/{id}/dependencies` are not scoped; the API lists of documents, site diaries and design items are not scoped as their web pages are; the client portal's design items; the canonical PM's access to the legacy document APIs (Part 11); S0.5a; S0.11.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

S0.14 was pushed 2026-12-17 on Owner "Đồng ý đẩy lên" (relayed) as a fast-forward `1644e4e23..e6d859086` (2 commits; review `approved`). PR #422 stays Draft, auto-merge off, MERGE_NO_GO; CI there 37/37, including both Performance checks (as reported by the coordinating session).

**Part 13 — S0.15: acting on a document by its address (Owner instruction 2026-12-17, verbatim "Làm tiếp việc còn mở", relayed, with the instruction to take the highest-risk bounded open item and to prefer writes; local only).** No grant; nobody gains a view. No new business decision: acting on a document follows the rule for opening it (S0.13), which follows its list page (S0.9): the document's project is one the user leads or takes part in, or the user uploaded it, or is its designated approver; the Owner (canonical Owner authority) opens any document of its company.
- **Why this slice first:** of the items left open in Part 12 it is the largest set of writes (34 routes) and includes approving, rejecting and deleting. Before, a user holding `document.update` or `document.approve` could edit, submit, approve or reject, publish, archive, reopen, reactivate, link or unlink, or add a version to any document of its company, including one it cannot open or list (the policies check only the company and the permission; measured: the API answered 200 and changed the document). Setting the approver and deleting already needed the project's manager or Owner authority, but answered a hidden document 403 and a missing one 404, which told the user it exists.
- **API** (`Api\SimpleDocumentController`): `PUT/PATCH`, `DELETE`, `POST .../link`, `DELETE .../link`, `.../submit`, `.../decision`, `.../publish`, `.../archive`, `.../reopen`, `.../reactivate`, `.../approver` and `.../versions` on `api/zena/documents/{id}`, and the same actions on `api/documents/{document}`, `api/v1/documents/{id}` and `api/documents-simple/{id}`, act only on a document the user may open. A hidden document is answered exactly like a missing one (404, same body) and is not changed: no row, version, approval event or file is written.
- **Web** (`Web\DocumentWorkflowController`): `/app/documents/{id}/submit`, `/approve`, `/reject`, `/publish`, `/archive`, `/reopen`, `/reactivate` and `/approver` likewise; a hidden document gets the same 404 as a missing one, as HTML and as JSON.
- The designated approver outside the project still decides on the document it may open. The Owner still acts on any document of its company. Another company's document stays unreachable.

Evidence: `UatRecovery17pS15DocumentActByIdTest` (RED 3/5 before, the other 2 being no-loss controls: the hidden document was changed with 200 on the zena API, the legacy API and the web form; GREEN 5/5: every route above, hidden vs missing vs another company compared on status and body, the document row, version count, approval events and stored files compared before and after, the PM's own control on a document it may see, the Owner, the approver outside the project). The legacy `api/documents/*`, `api/v1/documents/*` and `api/documents-simple/*` routes are reached through a legacy `users.role` value (their role-name gate rejects the canonical PM, Part 11). Each of the 19 checks (12 in the API controller, 7 in the web controller) was also removed on its own, and the test fails each time. Fixture changes, no existing assertion changed or removed: `Web\DocumentWorkflowControllerTest` (the acting user takes part in the document's project and holds `project.view`; the PM who sets the approver already leads it), `UatRecovery03DocumentPolicyAlignmentTest`, `UatRecovery01IdentityRbacTest` (D2 and its control: the PM leads, or takes part in, the project and holds `project.view`) and `Api\DocumentManagementTest` (the two decision tests: the approver, who neither uploaded the document nor is its designated approver, takes part in the document's project and holds `project.view`). After independent review (changes requested, no change to the production code): three guard tests still passed, but for a new reason, because their actors could no longer open the document and were answered 404 before the check the test was written for. `UatRecovery07eO17hH4Test` (deleting through `api/documents-simple` needs Owner authority), `UatRecovery03` "state-machine guards remain mandatory" and `UatRecovery03` "documents-simple update does not widen to members" now put their actors on the document's project and assert first that the actor may open the document. Removing the delete policy check, or the update policy check, from the API controller makes the respective test fail again, and the approver's early approve, archive and reactivate are again refused by the state machine (redirect with the state message), not by visibility. Re-run after these test changes: the seven related test files on SQLite and the Recovery inventory on MySQL 8.0.46 (663/663). Found, not changed: the development seed (`DatabaseSeeder`) gives the Project Manager no `project.view`, while the production role set (`production:rbac`) does; with that seed a PM can neither list, open nor (now) act on its own project's documents. In production nobody loses an action.

Full validation (working tree on `e6d859086`): Feature 2759, Integration 31, API 825 (818 + 8 slow subsets), Perf 29, Hygiene 3, PHPStan and SSOT clean, Unit 960 with the 5 known `EvidenceFreshnessLiveCheckTest` failures, MySQL Recovery 663/663, parity 9, Dusk 26/26. The first full run found two more `Api\DocumentManagementTest` decision tests whose approver could not open the document; they got the fixture above and the API suite was re-run (825 passed). Locally, tests run at the same time in one worktree also wiped each other's stored test files (`Storage::fake` shares one folder): the S0.15 test's "not changed" check (stored-file count 3 → 0) and an export test failed only in those parallel runs and passed when run alone. That explains those local failures only; it is not the cause of the CI failure below.

INDEPENDENT_REVIEW (2026-12-17/18, a separate agent session): round 1 **changes requested**, tests only (F1–F4 above: three guard tests passed for a new reason, and the records said no test changed meaning); round 2 **approved**, bound to base `e6d859086` plus the 10 file hashes, committed unchanged as `56745dcb1`. The production code was the same in both rounds. The reviewer confirmed RED 3/5 and GREEN 5/5, spot-checked removals of single checks (all caught), and found no existence leak across the 34 routes (validation before the lookup gives the same 422; a user without the permission gets the same 403 from the route gate; web HTML and JSON), no change on refusal, and no loss for any canonical role (`production:rbac` gives every staff role `project.view`). It agreed with the seed finding and that no business decision is involved. Info, not blocking: F5, no test pins hidden vs missing under invalid input or without the permission, and the uploader outside the project is untested; F6 (existed before), adding a version records the acting user as `uploaded_by`, which then lets it open the document.

**S0.15 push and CI (2026-12-18).** Owner, relayed, verbatim "Đồng ý đẩy lên": pushed as a fast-forward `e6d859086..14f1cbd37`; PR #422 stays Draft and MERGE_NO_GO, with auto-merge off. CI was red: 3 jobs (Feature Tests, the UAT Recovery suite on MySQL 8, test) failed the same check, the web JSON "hidden answered like missing". Root cause (reproduced with `APP_DEBUG=true`, as the CI `.env` sets it): with debug on, a web error answer as JSON carries a stack trace, and the trace names the test line that made the request. The missing and the hidden request were made from two different test lines (202 and 203), so the two answers differed only in that frame. Locally there is no `.env`, debug is off, the answer has no trace, and the check passed; the parallel-run explanation above does not apply to it. The API answers carry no trace, so only the web JSON check failed. Fix, test only (no production code changed): the missing, hidden and other-company requests are made from one line, and the whole answer, trace included, is compared with debug off and with debug on (`config('app.debug')` set in the test), so the result no longer depends on the environment. Evidence: with the base controllers the test fails 3/5 as before; at the fix it passes 5/5 on SQLite and on MySQL 8, with `APP_DEBUG` unset and `true`; the whole Recovery folder passes with `APP_DEBUG=true` (663, 1 skipped as before). If a hidden document is refused by a separate `abort(404)` on another line (same status and message, different path), the debug-on comparison fails (the throw line differs) while the debug-off one alone would pass, so the trace comparison proves the same path. INDEPENDENT_REVIEW round 3 (same reviewer session, not the implementer): **approved**, bound to base `14f1cbd37` plus the 3 file hashes, committed unchanged as `80674b06f`. The reviewer reproduced the CI failure with `APP_DEBUG=true` (trace line 202 vs 203), confirmed that nothing is weakened (status and the whole body, trace not masked, compared with debug off and on; 412 → 496 assertions), repeated the separate-`abort(404)` mutation (caught by the debug-on comparison) and the RED with the `e6d859086` controllers (3/5). Info: the debug-on comparison is stricter than production, which runs with debug off; a framework upgrade could change the trace for reasons unrelated to visibility.

Still open, recorded, not started: `GET api/task-assignments/{id}` and `api/v1/task-assignments/{id}` (show) are not scoped; updating an assignment (`PUT` on the four assignment routes) answers a hidden task's assignment 403 and a missing one 404; `GET .../tasks/{taskId}/assignments` lists the assignees of a task the user may not see; `GET` and `POST api/zena/tasks/{id}/dependencies` are not scoped; the API lists of documents, site diaries and design items are not scoped as their web pages are; the client portal's design items; the canonical PM's access to the legacy document APIs (Part 11); S0.14 review F1 (a test gap); S0.5a; S0.11.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.15 CI fix pushed (2026-12-18).** Owner, relayed, verbatim "Đồng ý đẩy lên": pushed as a fast-forward `14f1cbd37..bb9abecdd`; CI there 37/37 green (as reported by the coordinating session). PR #422 stays Draft, auto-merge off, MERGE_NO_GO.

**Part 14 — S0.16: a task's assignments and dependencies follow the rule for seeing the task (Owner instruction 2026-12-18, verbatim "Làm tiếp việc còn mở", relayed, with the instruction to take the highest-risk bounded open item and to prefer writes; local only).** No grant; nobody gains a view. No new business decision: a task's assignments and dependencies follow the rule for seeing the task (`VisibleTaskScope`, Owner decisions "Chọn W1", "Chọn T1", "Làm S0.6"; acting on a task, S0.12/S0.13): its project is one the user leads or takes part in, or the task is really assigned to the user; the Owner (canonical Owner authority) sees any task of its company.
- **Why this slice first:** of the items left open in Part 13 it holds the remaining writes, and one of them changed data the user could not see. Before, a user holding `task.dependencies.add` could name any task of its company as a dependency of its own task: the API answered 200, wrote the link and returned the hidden task (name included) in the answer (measured). Creating an assignment on a hidden task answered 403 where a missing task got 422, and changing a hidden task's assignment 403 where a missing one got 404, which told that it exists. Reading one assignment, a task's assignees, a task's dependencies, and the assignment lists returned hidden tasks' assignments with the task and the assignee.
- **Opening:** `GET api/task-assignments/{id}` and `api/v1/task-assignments/{id}`, `GET api/dashboard/tasks/{id}/assignments` and `api/v1/dashboard/tasks/{id}/assignments`, `GET api/zena/tasks/{id}/dependencies`: a hidden task is answered exactly like a missing one (404, same body).
- **Lists:** `GET api/task-assignments` (with or without filters), `api/v1/task-assignments?task_id=…`, `api/dashboard/users/{id}/assignments` and `api/v1/dashboard/users/{id}/assignments` list only assignments of tasks the user may see; a hidden task lists like a missing one (nothing).
- **Creating and changing an assignment:** `POST api/dashboard/tasks/{id}/assignments`, `api/v1/dashboard/tasks/{id}/assignments` and `api/v1/task-assignments` (task in the body): a missing, hidden or another company's task is answered alike, 404 with the same body ("Task not found" / "Task không tồn tại."), after the other fields are validated. Before, a missing task failed an `exists` rule (422) and a hidden one got 403; answering all three 404, as on every other route by id, keeps the older guard tests' meaning (a refused create gets 403 or 404). `PUT` on `api/dashboard/assignments/{id}`, `api/v1/dashboard/assignments/{id}`, `api/task-assignments/{id}` and `api/v1/task-assignments/{id}`: as on delete (S0.13), a hidden task's assignment is answered like a missing one (404). Nothing is written or changed.
- **Adding a dependency:** `POST api/zena/tasks/{id}/dependencies` acts only on a task the user may see (hidden answered like missing, 404), and the dependency must be a task the user may see (the one `exists` rule: a hidden or another company's task fails exactly like a missing one, 422). The task is checked before the body, so another company's task stays 404 whatever the body names (the older test `TaskDependenciesTest::test_cross_tenant_add_dependency_returns_not_found`; putting the body check first fails it). No link is written.
- A staff user who does not take part in a project (for example Finance or site_engineer, holding `task.view`) no longer reads that project's tasks' assignees or assignments by address or in these lists; it already did not see those tasks on the task list (S0.5 "Chọn W1"), so this follows an existing decision. The Owner still opens and lists any task's assignments of its company. A task really assigned to the user (role `assignee`) still opens with its assignees and dependencies, as on the task list. A user who is only a reviewer or observer on a task outside its projects no longer opens or lists that assignment of its own; this follows "Chọn T1" (only a real assignee sees such a task; review F3). Who may create, change or delete an assignment or add a dependency is unchanged (the project's PM, or for dependencies also the task's assignee).

Evidence: `UatRecovery17qS16TaskAssignmentsDependenciesTest` (RED 5/6 before, the sixth being the authority control: a hidden task's assignment opened with 200 and was listed; create, change and add-dependency answered 403 for a hidden task; a probe on the base code showed the hidden dependency linked with 200 and its name in the answer; GREEN 6/6: every route above, hidden vs missing vs another company compared on status and whole body with APP_DEBUG off and on, the requests made from one line; nothing written or changed on refusal; the PM's own-project control on every route; the PM's own assigned task in a hidden project; the Owner). Each of the 13 visibility checks was also removed on its own, and the test fails each time. The legacy `api/v1/task-assignments` list is gated on `task.assign`, which the Owner role does not hold; the test records that 403 (before and after).

Seeing a task is not the authority to act on it. The older guard tests (`UatRecovery08SplitPercentTest`, `UatRecovery04cSurfaceAndPmTest`, `UatRecovery04bTaskSurfaceTest`) reached the permission checks (`TaskPolicy::assign` on create and change, `TaskPolicy::update` on add-dependency) with actors who may now not see the task, so they are refused 404 first and still pass, but no longer pin those checks (measured: on the base code removing four of the five checks fails one of them; with S0.16 none). A sixth test therefore uses a PM of another project who takes part in this one (it may see the task and holds `task.assign`): it is still refused 403 on all eight create, change and add-dependency routes and nothing is written; removing any of the five checks fails it, including the v1 change, which no test pinned before.

Fixture changes, no existing assertion changed or removed: `UatRecovery17bO8Phase1DashboardAssignmentGatesTest` (the gate test "every canonical role holding task.view reads": Finance and site_engineer, who did not take part in the project, now take part, and the test asserts first that every role may see the task; who may not see it is covered by S0.16), `UatRecovery04bTaskSurfaceTest` (the owning PM of the two "PM is authorised" tests holds `project.view` through a test-owned role, as the production PM does; the development seed's PM lacks it, the S0.15 finding; each asserts first that the PM may see the task), `Tests\Feature\Api\TaskDependenciesTest` (in "can get task dependencies" and "dependency validation" the acting tenant-admin persona is made the task's assignee, the relation the other tests in that file already use; it holds `project.view` but neither leads nor takes part in the project, so it may no longer see the task, as on the task itself since S0.12).

Full validation (working tree on `bb9abecdd`): Feature 2765, Integration 31, API 825 (818 + 8 slow subsets), Perf 29, Hygiene 3, PHPStan and SSOT clean, Unit 960 with the 5 known `EvidenceFreshnessLiveCheckTest` failures, MySQL Recovery 669/669, parity 9, Dusk 26/26. The new test passes with APP_DEBUG off and on. The first full run found two `Api\TaskDependenciesTest` tests: the cross-company add-dependency answered 422 (the body was checked before the task), fixed in the code by checking the task first; and the dependency list read by a tenant-admin persona that does not take part in the project, fixed in the fixture (above). It also found three PHPStan type errors and six route strings the SSOT lint could not resolve in the new test; both fixed. The five permission checks and the 13 visibility checks were removed again on the final code, one at a time; each removal fails a test.

Found, not changed: a task the user may see can depend on a task it may not see (a link made by someone who sees both); the dependency list, and the answer after adding or removing one, still shows that hidden task. `GET .../users/{id}/assignments/stats` still counts assignments of hidden tasks (a number only). `POST api/task-assignments` (the resource route) has no task in its address and fails 500 for everyone (recorded in `UatRecovery04bTaskSurfaceTest`, existed before). Removing a dependency still checks the named dependency against every company (`exists:tasks,id`; S0.13 scoped only the task itself): a missing id gets 422, another company's task 404 and a hidden task of the same company 400, which tells whether a task id exists anywhere (independent review F1; existed before). The web form `POST /app/tasks/{task}/assignee` (`Web\TaskAssigneeController`) answers a hidden task of the company with a redirect back and "Chỉ PM của dự án mới được giao việc." where a missing one gets 404; nothing is written (review F2; existed before).

Still open, recorded, not started: the dependencies above that point at a hidden task, the assignment stats count, the remove-dependency answers and the web assignee form; the API lists of documents, site diaries and design items are not scoped as their web pages are; the client portal's design items; the canonical PM's access to the legacy document APIs (Part 11); S0.14 review F1 (a test gap); S0.5a; S0.11.

INDEPENDENT_REVIEW (2026-12-18/19, a separate agent session): round 1 **changes requested**, records only (F1 the remove-dependency answers, F2 the web assignee form, F3 reviewers and observers under "Chọn T1"; all three now recorded above); round 2 **approved**, bound to base `bb9abecdd` plus the 11 file hashes, committed unchanged as `ec0cfdf2b`. The code and tests were the same in both rounds. The reviewer confirmed RED 5/6 and GREEN 6/6 with APP_DEBUG off and on, re-ran four mutations, found no existence leak on the S0.16 routes (invalid body, no permission, list filters) and no write before a refusal, agreed that no new Owner decision is needed, and ran the whole Recovery folder (678 tests). Info, not changed: the company filter inside `VisibleTaskScope::constrain()` is not pinned by its own test; "PHPStan clean" covers the configured paths (app, routes, database), not tests or src.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.16 push and CI (2026-12-19).** Owner, relayed, verbatim "Đồng ý đẩy lên": pushed as a fast-forward `bb9abecdd..657e8a90d` (2 commits; review `approved`). CI there 37/37 green (checked on the PR by this session and by the coordinating session). PR #422 stays Draft, auto-merge off, MERGE_NO_GO.

**Part 15 — S0.17: the API lists of documents, site diaries and design items (Owner instruction 2026-12-19, verbatim "Làm tiếp việc còn mở", relayed, with the instruction to take the highest-risk bounded open item; local only).** No grant; nobody gains a view. No new business decision: an API list follows the rule of its web page (S0.9) and of opening one record (S0.13), `VisibleRecordScope`.
- **Why this slice:** one call with only the view permission returned the full content of every record of the company, including projects the user takes no part in. The S0.16 leftovers show at most a linked task or whether a task id exists. The client portal's design items are a business question (below).
- **Site diaries** (`GET api/zena/site-diaries`) and **design items** (`GET api/zena/design-items`): records of a project the user leads or takes part in; for design items also those assigned to the user. Having written a diary does not list it, as on the web page.
- **Documents** (`GET api/documents`, `api/v1/documents`, `api/zena/documents`, `api/documents-simple`): documents of a project the user leads or takes part in, plus those it uploaded or is the designated approver of. The total and the pages count only these.
- Filters (project, status, dates, search) narrow the visible records and cannot bring a hidden one back; filtering on a hidden project gives an empty list, as for a missing one. The Owner (canonical Owner authority) still lists every record of its company, including those of a soft-deleted project; never another company's.
- **Who sees less:** the canonical Project Manager and Project Member hold `site_diary.view` and `design-item.view`, so these two lists now leave out projects they take no part in, as their web pages already did. Of the canonical roles only the Owner (super_admin) holds `document.view`; for documents the change reaches custom roles that hold it.

Evidence: `UatRecovery17rS17ApiListsTest`, 7 tests. RED on the code before: the five tests written first all failed (hidden records listed). The sixth was added after removing the checks one by one showed three without a test (a diary's author outside the project, the rule's own company filter, no signed-in user); the author case is in the diary test. After the independent review (F2) four more cases were pinned: an item or document the user only created, a document without a project (the seventh test), and the user's own records in a soft-deleted project. GREEN 7/7 with APP_DEBUG off and on, and on MySQL 8.0.46. Each of 16 changes to the rule or to its three calls, made one at a time, fails a test. No existing test was changed.

With APP_DEBUG on at boot (as in CI), `routes/debug_api.php` replaces `GET api/documents` and `GET api/documents-simple` with stubs that return an empty list (DBG-1, recorded in `DebugRoutesDoNotShadowApiRoutesTest`; production never loads them). The new test registers the real routes again and asserts which controller answers, so it checks the production lists in both modes.

Full validation (working tree on `657e8a90d`): Feature 2771, Integration 31, API 825 (818 + 8 slow subsets), Perf 29, Hygiene 3, PHPStan and SSOT clean, Unit 960 with the 5 known `EvidenceFreshnessLiveCheckTest` failures, MySQL Recovery 675/675, parity 9, Dusk 26/26. A first full run had extra errors in cache tests (`Class "Redis" not found`): the local PHP configuration that loads the Redis extension had been removed by a temporary-folder cleanup. It was restored and the whole validation was run again on the final code and tests; the figures are from that run. The review then added to this one test file only (a seventh test and more cases); the file was run again on SQLite and MySQL, not the whole validation.

Found, not changed:
- **The API task lists and opening one task are not limited** (new, not recorded before): `GET api/tasks`, `api/zena/tasks`, `api/projects/{projectId}/tasks` and `api/v1/tasks` list every task of the company to any `task.view` holder, and `GET api/tasks/{task}`, `api/zena/tasks/{id}` and `api/v1/tasks/{task}` open any of them with its assignments and dependencies. The `api/v1/work-template` project task lists check only the company. "It already did not see those tasks on the task list" in Part 14 is true of the page `/app/tasks` (S0.5), not of these API lists. Recommended as the next slice.
- **Documents shown through another record** (independent review F1, Medium; existed before): `GET api/projects/{project}` and `GET api/zena/projects/{id}` return all the project's documents to any team member, also one removed from the project, without asking for `document.view`; `GET api/zena/change-requests/{id}` and `GET api/zena/submittals/{id}` return the linked documents of projects the user takes no part in.
- On MySQL a user id stored in another letter case would list the user's own record, which then answers 404 when opened (review F3); nothing is shown to another user.
- The client portal shows a client every design item of its project in any review status, including ones not yet sent to the client. What a client may see is an Owner decision; not changed.
- `GET api/drawings` cannot answer a signed-in user: `DrawingController` type-hints a `Request` class it does not import (read in the code, not run).

Still open, recorded, not started: the API task lists and opening a task (above); documents shown through a project, change request or submittal (above); the S0.16 items (dependencies that point at a hidden task, the assignment stats count, the remove-dependency answers, the web assignee form); the client portal's design items (needs an Owner decision); the canonical PM's access to the legacy document APIs (Part 11); S0.14 review F1 (a test gap); S0.5a; S0.11.

INDEPENDENT_REVIEW (2026-12-19, a separate agent session): round 1 **changes requested**, records only (F1 above), with an optional test gap (F2) that was closed as well; round 2 **approved**, bound to base `657e8a90d` plus the 7 file hashes, committed unchanged as `c09655839`. The production code was the same in both rounds. The reviewer found the lists equal to opening by id (850 user and record pairs on SQLite, 1120 on MySQL, only F3 differing), no hidden record in 212 filter, search and page requests, and agreed that no new Owner decision is needed for this slice. It read the logs of the full validation and did not run it again.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.17 push (2026-12-19).** Owner, typed in the side session, "Đồng ý với đề xuất của bạn" (answering the question whether to push these two commits): pushed as a fast-forward `657e8a90d..85dc68506` (2 commits; review `approved`). CI there 37/37 green (checked on the PR by this session). PR #422 stays Draft, auto-merge off, MERGE_NO_GO.

**Part 16 — S0.18: who writes and approves a site diary (Owner decision 2026-12-19, typed in the side session, verbatim "Đồng ý bảng quyền trên"; local only).**

Background: the Owner plans an internal trial of the design module first, with construction management completed meanwhile, and chose to start with the site diary, progress and inspection flow. A walk through that flow with sample data and the canonical grants showed that only super_admin could write, submit or approve a diary, and could approve its own. The table the Owner approved, each line only inside a project the person takes part in:

| Action | Who |
|---|---|
| Write and submit a diary | site engineer, team leader, Project Manager |
| Approve or return a diary | Project Manager, company Owner; nobody approves a diary it wrote |
| Plan and create an inspection | Project Manager, company Owner |
| Carry out an inspection, record a defect | the person assigned to inspect, Project Manager |
| Update a defect's correction | the person assigned to correct it |
| Close a defect | Project Manager, company Owner |

This part implements the first two lines. The inspection lines are not started; their screens must first be limited by project.

- **Grants** (`production:rbac`, the only new grants): `Project Manager` + `site_diary.create`, `site_diary.approve` (67 → 69); `Project Member` + `site_diary.create` (27 → 28); `site_engineer` + `site_diary.view`, `site_diary.create` (21 → 23). The team leader in the table is the canonical `Project Member`, so every Project Member, design staff included, may write diaries of projects it takes part in. With `site_diary.view` the site engineer also finds diaries of its projects in the operator search. The grants reach an environment only when a separately approved release runs `production:rbac` there.
- **Approve and return** need `site_diary.approve` and being the manager of that very project (`projects.pm_id`) or the company Owner (canonical Owner authority). A Project Manager who only takes part in the project may not. Nobody who wrote any of a diary's content approves it: not the recorded author, and not a person who changed it later (`edited_by` keeps everyone who did; saving without a change does not count). So a manager who corrects a colleague's draft leaves the approval to the Owner, the manager's own diary goes to the Owner and the Owner's to the manager. This is the strict reading of "nobody approves a diary it wrote". An Owner's diary in a project without a manager waits until one is named. So does a diary that both the manager and the Owner have written into (review F9): neither may approve it, and the list of editors is never cleared, so it waits until another manager is named.
- **Return** is new (`POST api/zena/site-diaries/{id}/return`, `POST /operator/site-diaries/{id}/return`): a submitted diary goes back to draft with a required reason, shown on the diary until it is submitted again. A reviewer may return any submitted diary, its own included. One migration adds four nullable columns (`return_reason`, `returned_by`, `returned_at`, `edited_by`); no existing row changes; reversible (checked on MySQL 8.0.46).
- **Edit on the web** is new (`/operator/site-diaries/{id}/edit`): drafts only, with the API's existing rule.
- A diary cannot be dated after today in Vietnam. The messages of the diary's own forms and actions are in Vietnamese (field checks, not found, wrong status). Buttons show only to people whose action would be accepted.
- Create, edit, submit, return and approve are written to `audit_logs` with who and when, and the reason of each return; the log does not hold the old and new text of an edit, and it is best-effort like the other API audit rows (a failed log does not stop the action). Each change re-reads the status under a row lock, so an edit cannot land on a diary approved a moment earlier; an approval also re-reads under the lock who wrote the diary (review F8).
- A hidden project's diary is still answered like a missing one (S0.13, S0.14).

Evidence: `UatRecovery18aS18SiteDiaryRolesTest`, 14 tests on the canonical grants only. RED before: the 8 tests written first all failed, and 5 more, written for the review findings below, failed before their fix; the one for two people acting at once came with the lock. GREEN 14/14 with APP_DEBUG off and on, and on MySQL 8.0.46. Each of 35 changes to the rule, grants, checks, lock or buttons, made one at a time, fails a test (the lock on MySQL only; SQLite has no row locks). The return form and the edit page were looked at on a 375 px screen with sample data.

Existing tests changed because the Owner's decision changed the rule: the two pinned grant counts (`UatRecovery07O17hExplicitRbacTest`, `UatRecovery07cO17hH2bTest`) and the site engineer's search result types (`UatRecovery17jS08SearchPermissionTest`). In `SiteDiaryApiTest`, `OperatorSiteOpsUiTest`, `FieldPagesMobileLayoutTest` and `UatRecovery17oS14ActByIdTest` one person wrote and approved the same diary; another person now writes it, and no assertion there changed. The last of these also gives each sample diary its own day instead of a random one.

Full validation, run again after the review's fixes (working tree on `85dc68506`): Feature 2785, Integration 31, API 825 (818 + 8 slow subsets), Perf 29, Hygiene 3, PHPStan and SSOT clean, Unit 960 with the 5 known `EvidenceFreshnessLiveCheckTest` failures, MySQL Recovery 689/689, parity 9, Dusk 26/26. In that run the Feature suite had one error: `UatRecovery17oS14ActByIdTest` gave its sample diaries random days, and two of one project fell on the same day, which the database refuses; this could happen before S0.18 too. Each diary now gets its own day, and the whole Feature suite was run once more on the final code and tests (after the F8 fix): 2786 tests, no failure or error. Earlier, the first Dusk run lost its browser session in 10 CRM tests: Chrome had updated itself to 159 while the driver was 158, and the computer slept near the end. With the matching driver from Google's Chrome for Testing the whole Dusk suite passes, slowly (about a minute a test; cause not established).

INDEPENDENT_REVIEW round 1 (2026-12-19, a separate agent session): **changes requested**. F1 (Medium): the ban looked only at the recorded author, so a manager could rewrite a colleague's draft and approve it; closed with `edited_by`. Also closed: ids compared whatever their letter case (F2), tests for fields that cannot be edited, the row lock and the escaping of the reason (F3), a reason sent as a list answered 500 (F4), English messages (F5), two extra queries per listed diary (F6), and the wording above (F7). Round 2: F1 to F6 closed in code; F8 (Low), an approval checked who wrote the diary before the lock only, closed with a re-check under the lock and a test; F9 (Low) recorded above; F10 (Info): saving an unchanged form after the text was written through the API with other line ends counts as an edit (strict side), and diaries from before the migration have no record of earlier editors. Round 3 (2026-12-22, same reviewer session): **approved**, bound to base `85dc68506` plus the 28 file hashes, committed unchanged as `81028aa54`. The reviewer changed the diary between the permission check and the lock, on SQLite and on MySQL 8.0.46 (the approving manager becoming an editor, the same with the id in the other letter case, and a return, rewrite and new submission): each was refused with 403 and the diary stayed submitted; four changes of its own to the fix each made the new test fail. Not re-run in round 3: the full suites and the browser run (only the approval path changed since round 2; the final Feature run covers it).

Found, not changed: staff in the project may edit or submit each other's drafts (one diary per project per day). A diary still has no photos.

Still open, recorded, not started: the inspection lines of the table (limit the screens by project, a way to create a QC plan, access for the assigned inspector and corrector, the corrective-task conflict between `inspection.edit` and O-17); diary photos; and the list in Part 15.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.18 push and the CI fix (2026-12-22).** Owner, typed in the side session, "Đồng ý đẩy lên": pushed as a fast-forward `85dc68506..9145c8f55` (2 commits; review `approved`). CI there 35/37: (1) "code-quality" failed on deptrac, `SiteDiaryPageController` depending on `SiteDiaryPolicy` (web controllers may not depend on policies); S0.18's defect, missed because the local validation does not run deptrac; reproduced locally (2 violations). Fixed in `060c65e52`: the reviewer rule moved verbatim into `App\Support\SiteDiaryReviewers`; no behaviour change, `deptrac.yaml` unchanged, 0 violations. INDEPENDENT_REVIEW (separate agent session) **approved**, bound to base `9145c8f55` plus the 3 file hashes; F1 (Low, recorded, not changed): `SiteDiaryReviewers::reviewable()` is public and leaves out the writer ban, so an approval must always use `approvable()`. (2) "Security Vulnerability Scan" failed on `composer audit` with `composer.lock` unchanged: the advisory database now lists GHSA-3jp3-hwvj-8g9p (league/commonmark <2.11.1, medium, reported 2026-12-22 01:50 UTC) and GHSA-c9fr-hwjh-j52m (mtdowling/jmespath.php <2.9.4, high). Reported to the Owner before widening the scope; Owner, typed, "Đồng ý cập nhật". Patched in `07070eaf9`: commonmark 2.10.12 → 2.11.1, jmespath 2.9.2 → 2.11.0, `composer.lock` only; `composer audit --locked --no-cache`: none. INDEPENDENT_REVIEW (separate agent session) **approved**, bound to base `9145c8f55` plus the lock hash. Full validation on both fixes: Feature 2786, Integration 31, Unit 960 (the 5 known `EvidenceFreshnessLiveCheckTest` failures only), API 825, Perf 29, Hygiene 3, PHPStan and SSOT clean, MySQL Recovery 690, parity 9, Dusk 26/26; deptrac 0 violations. Not pushed: needs the Owner's OK.

**Part 17 — S0.19: inspections and defects (Owner decision 2026-12-19, typed in the side session, verbatim "Đồng ý bảng quyền trên", table lines 3 to 6; started on the Owner's "Bắt đầu nghiệm thu", relayed, after CI on `47c3b44e1` was 37/37 green; local only).**

Rule, in one place (`App\Support\InspectionAuthority`), used by the API, the web pages and the buttons. Everything applies only inside a project the person takes part in:
- **See** an inspection: its project is one the user may see (`DashboardProjectScope`), or the user is its inspector or the assignee of one of its defects **while still the project's manager or an active participant** (review F1). The company Owner sees the whole company. Anything else is answered like a missing one (404), in lists, pages and every action. A user who sees an inspection only as a defect's assignee would see only the defects assigned to it; with the canonical grants every participant holds `project.view` and so sees the whole project, so this case is not reached today.
- **Plan and create** (QC plan, inspection; also reschedule, edit, delete, close a defect, name its assignee, corrective task): the project's manager (`projects.pm_id`) or the Owner. A manager of another project who takes part in this one is not its manager.
- **Carry out** (conduct, complete, record a defect, and name its assignee when recording it): the assigned inspector while taking part in the project, or the project's manager. The Owner is not in this line of the table and is refused.
- **Update a defect** (open, in progress, resolved): its assignee only, while taking part in the project. **Close** (resolved to closed): the project's manager or the Owner.
- An inspector or a defect assignee must be the project's manager or an active participant; any other id, of this company or not, gets the same Vietnamese message.

Grants (`production:rbac`), the only change of access: Project Manager + `inspection.view`, `.create`, `.edit`, `.schedule`, `.conduct`, `.complete` (69 → 75); Project Member and site_engineer + `inspection.view`, `.conduct`, `.complete` (28 → 31, 23 → 26). `inspection.delete` stays with super_admin. Route gates: recording a defect from `inspection.create` to `inspection.conduct`, a defect's status from `inspection.edit` to `inspection.conduct` (only super_admin held these codes before, so nobody loses access). New: create a QC plan (API `POST /api/zena/qc-plans`, page `/operator/qc-plans/create`; nothing created one before, so no inspection could be created) and change a defect's assignee (`inspection.edit`).

Default built for the question left open in the design (inside the table, no new access): a defect with nobody assigned, or whose assignee left, is not stuck — the project's manager or the Owner names or changes its assignee; nobody else moves it forward.

Defects fixed on the way: deleting an inspection answered 500 after deleting (undefined `$request`); an edit could set any status and so skip conduct and complete (status is now refused there); conduct and complete did not check the current status (a completed inspection could be reopened or completed again) and an empty form wiped earlier findings (fields left out are now kept); rescheduling sent a started or finished inspection back to "scheduled" (now only a scheduled one); the status of an inspection and of a defect is read again on the locked row, so a step decided meanwhile wins; plan and inspector were checked with a global `exists`.

INDEPENDENT_REVIEW round 1 (2026-12-22, a separate agent session, bound to base `47c3b44e1` plus 23 file hashes): **changes requested**. F1 (Medium): the inspector and the defect assignee kept access after leaving the project (seen, conduct, record, complete, move the defect); closed — those branches now require the project's manager or an active participant, with a removal test. F2 (Low): moving an inspection to another managed project left its defects' `project_id` on the old one, so search still showed them to the old project; closed — an inspection with defects stays in its project. F3 (Low): the locked re-read checked only the status, not who may act, and the reassignment checked "closed" without a lock; closed — on the locked row the inspector is read again for carrying out, the assignee for updating a defect, and the manager for rescheduling; closing a defect re-reads only its status there (the manager check is made before the lock); the reassignment checks "closed" on the locked row. F4 (Low): on the page a refusal because of the status showed the raw status as a form error, and two API messages were English; closed — the page shows the Vietnamese message. Info, recorded: a Finance participant may be named inspector or assignee but cannot act (no `inspection.conduct`), and the manager can reassign; a defect can be recorded on a completed inspection (as before); nothing sets the `failed` status any more; the Owner cannot name itself inspector (not a participant).

INDEPENDENT_REVIEW round 2 (2026-12-22, the same separate agent session, bound to base `47c3b44e1` plus the 23 round-2 file hashes, matched before and after): **approved**. F1–F4 re-run with the reviewer's own probes on SQLite and MySQL 8.0.46: all closed. Info, recorded, not changed: R2-1, the wording of F3 above was corrected (closing a defect re-reads only the status under the lock); R2-2, recording a defect and opening the CAPA task create records and do not re-check the actor under a lock, which is acceptable because they move no status; R2-3, the inspector naming the assignee when recording a defect is in the "Carry out" line above. Committed locally as `f84268643`. Not pushed: needs the Owner's OK.

Evidence: new test `UatRecovery18bS19InspectionRolesTest` (14 tests, 327 assertions, canonical grants only, CSRF on; a change made between the check and the locked read is simulated for the status, the inspector and the assignee). 28 deliberate mutations of the rule (after the review fixes): 25 caught. The three survivors cannot be reached with the canonical grants and the checks are kept for other roles: deleting without the manager check (only super_admin holds `inspection.delete`, and the Owner manages every project), and the "still takes part" check inside carrying out and updating a defect (a person who left the project already gets 404 from the visibility rule before that check). Existing tests changed because of this decision (fixtures only, no assertion weakened): pinned grant counts (`UatRecovery07O17hExplicitRbacTest`, `UatRecovery07cO17hH2bTest`), search now shows NCRs to PM, Project Member and site engineer (`UatRecovery17jS08SearchPermissionTest`, and NCR added to its page check), and six legacy tests with their own roles get `inspection.conduct`, a project manager, a participant inspector or assignee, and the assignee moving the defect (`InspectionNcrNotificationTest`, `InspectionNcrWorkflowTest`, `BusinessNotificationsTest`, `FieldPagesMobileLayoutTest`, `OperatorInspectionUiTest`, `OperatorMaterialNcrUiTest`).

Correction to Part 16 (S0.18 deptrac fix): the statement that the 16 site-diary Feature files passed one by one was not measured — the loop ran under zsh, which does not split a list, so it ran once with every file as one argument. The full validation that followed (Feature 2786, no failure) did run those files. Loops are now run one file per line.

Found, not changed: the procurement dashboard's counts, the contract page's inspection and open-NCR counts, and the NCR sheet of the report export count the whole company for holders of those pages' codes; none of the roles given codes here hold those codes, so this decision opens nothing there. The site-engineer dashboard is already limited by project.

Still open, recorded, not started: diary and inspection photos; the list in Part 15.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.19 push and CI (2026-12-22).** Owner, typed in the side session, "Đồng ý đẩy lên": pushed as a fast-forward `47c3b44e1..5d87392eb` (2 commits; review round 2 `approved`). CI there 37/37 green. PR #422 stays Draft, auto-merge off, MERGE_NO_GO.

**Part 18 — S0.20: the API task lists, opening one task, and the work-template project tasks (Owner instruction 2026-12-22, typed in the side session, verbatim "Làm tiếp việc còn mở"; the next slice recommended in Part 15; local only).** No grant; nobody gains a view. No new business decision: the API follows the rule of the task page (S0.5 "Chọn W1" and "Chọn T1", `VisibleTaskScope`).
- **Lists** (`GET api/tasks`, `api/zena/tasks`, `api/v1/tasks`, `api/projects/{projectId}/tasks`): tasks of a project the user leads or takes part in (with `project.view`), plus a task really assigned to the user (`assigned_to`, `assignee_id`, or an assignment with role assignee; a reviewer or observer assignment is not enough). The Owner (canonical Owner authority) lists every task of its company, never another company's. Filters (project, status, priority) only narrow these; a hidden project lists nothing. The total and the pages count only these.
- **Opening one task** (`GET api/tasks/{task}`, `api/zena/tasks/{id}`, `api/v1/tasks/{task}`): the same rule; a hidden task answers exactly like a missing one (404, same body apart from the request id).
- **Work-template project tasks** (`api/v1/work-template/projects/{projectId}/tasks`, `.../tasks/conditional`, `.../tasks/{taskId}` and the changes `PUT .../{taskId}`, `PUT .../{taskId}/progress`, `POST .../{taskId}/toggle-conditional`): these tasks have no assignee, so the project rule alone applies (`DashboardProjectScope`): a project the user does not lead or take part in answers exactly like a missing project, and nothing is changed.
- **Who sees less:** the canonical Project Manager, Project Member, site engineer and Finance hold `task.view` and `project.view`; through these APIs they now see only what the task page already showed them. A person removed from a project keeps nothing.

Evidence: new test `UatRecovery18cS20ApiTasksTest` (5 tests, 153 assertions, canonical grants; a test role adds `task.update` only to show the work-template refusal is the project rule). RED on the code before: all 5 failed (hidden tasks listed and opened, and a hidden project's work-template task changed). 13 deliberate mutations of the rule: 13 caught (each check removed, a refusal changed to 403, each assignment branch of the rule removed, the reviewer/observer exclusion removed, the list limited by project only). Existing tests changed because of this rule (fixtures only, no assertion weakened): the user who opens or changes a task now leads the project and holds `project.view` (`NcrCapaTaskLinkTest`, `InspectionNcrWorkflowTest`, `V1TaskUpdatePermissionTest`, `ProjectTaskControllerTest`, `UatRecovery09eWtpt1TemplateTaskIsolationTest`, and `Api/TaskApiTest`, which the first full validation found because it reaches the list by route name). 81 related test files run one file per line: all pass except the Browser (Dusk) files, which need the browser runner and run in the full validation. The first full validation also showed the new test failing on MySQL only (500 on the Owner's work-template list, from the phase item found below) and two SSOT orphan-route findings in the new test (URLs built by concatenation, and an assertion message starting with a route path). The fixture now creates the work-template tasks without a phase and the URLs are written in full; assertions unchanged. Afterwards: the new test and `Api/TaskApiTest` pass on SQLite and MySQL, `ssot:lint` exits 0, and the 13 mutations were rerun: 13 caught.

Found, not changed:
- The `search`, `assignee_id`, `watcher_id`, `overdue` and `due_soon` filters of `GET api/tasks` and `api/zena/tasks` answer 500 for everybody (missing `Task` scopes); existed before.
- `GET api/v1/work-template/search/tasks` points at a `searchTasks` method that does not exist; existed before.
- `GET api/analytics/tasks` counts the whole company's tasks and `GET .../bulk/export/tasks` exports them, behind the legacy parameterless gate (read in the code, not run).
- **On MySQL, the work-template project task list, opening one task, changing it, its progress and the conditional list answer 500 for everybody when a task belongs to a phase** (the independent review reproduced it on the base code too: `ProjectTaskControllerTest` and `V1TaskUpdatePermissionTest` fail on MySQL without S0.20; `ProjectPhase::getEstimatedDurationAttribute()` is declared `int` but MySQL's `SUM` returns a string; unchanged since the initial commit; SQLite returns a number, so the SQLite suites never saw it). Reproduced with the S0.20 test on the local MySQL 8.0.46; production not checked. A one-line fix, outside this slice.
- Opening a visible task still returns its dependencies when they point at a hidden task (the S0.16 item, still open).
- Found by the independent review, existed before, not made worse (nothing is changed or shown beyond what is listed):
  - `PUT api/tasks/{task}`, `api/zena/tasks/{id}` and `api/v1/tasks/{task}` answer a hidden task 403 and a missing one 404, so they reveal that the task exists.
  - `POST api/tasks/bulk/export` (Owner and PM) returns `total_tasks` counted over the whole company, and 1 for a hidden id against 0 for a missing one.
  - Escalating an overdue task loads it without the visibility rule and answers a hidden task 422 with its details.
  - `api/tasks/{taskId}/interaction-logs` points at a missing `indexByTask` method.
- `src/CoreProject/Controllers/TaskController.php` and `src/WorkTemplate/Controllers/ProjectTaskController.php` had code-style findings before this change (opening tag, import order); not reformatted here. `src/` is outside PHPStan's paths.

Still open, recorded, not started: diary and inspection photos; documents shown through a project, change request or submittal; the S0.16 items; the client portal's design items (needs an Owner decision); the canonical PM's access to the legacy document APIs (Part 11); S0.14 review F1; S0.5a; S0.11; and the items found above.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.20 validation and review (2026-12-23).** Full validation on the reviewed state: Feature 2805 OK; Integration 31 OK; Unit only the 5 known `EvidenceFreshnessLiveCheckTest` failures; API, perf and hygiene OK; PHPStan no errors; deptrac 0 violations; SSOT exit 0; MySQL Recovery 709/709; parity OK; Dusk exit 0. INDEPENDENT_REVIEW by a separate agent (own copy and own MySQL database), bound to base `5d87392eb` and the sha256 of all 12 files (checked before and after): **approved**, no blocker. It reran the new test on SQLite and MySQL, confirmed RED 5/5 on the base, confirmed the six test changes are fixture-only (they pass on the base with the same assertion counts) and that removing the phase from the new test only avoids the pre-existing MySQL crash, and caught 3 mutations of its own. Its should-fix F1 (three pre-existing hidden-task leaks missing from "found") and note F2/F3 are recorded in the list above; F4 (dependencies; an assigned task shows its project's name) is the S0.16 item; F5 notes that only the work-template list compares the 404 body. Code commit: `9e26a99fe`; this record is a docs-only change on top. Not pushed: a push needs the Owner's typed OK.

**S0.20 push and CI (2026-12-23).** Pushed after the Owner typed "Đồng ý để lên" (fast-forward `5d87392eb..19fda38b3`). CI on `19fda38b3`: 36 of 37 green; "Security Vulnerability Scan" fails on a new npm advisory published 2026-12-22, GHSA-6746-99mh-37fc (high, `axios` 1.20.0, fixed in 1.21.0), not caused by S0.20. Reported to the Owner before any change of scope; not fixed in S0.21.

**Part 19 — S0.21: changing a task, its status, escalating it and the bulk task export (Owner instruction 2026-12-23, typed in the side session, verbatim "Làm tiếp việc còn mở"; closes the S0.20 independent review's F1; local only).** No grant; nobody gains anything. No new business decision: these follow the task page's rule (S0.5 "Chọn W1" and "Chọn T1", `VisibleTaskScope`), as listing and opening do since S0.20.
- **Changing a task** (`PUT api/tasks/{task}`, which the task web page also uses, `PUT api/zena/tasks/{id}`, `PUT/PATCH api/v1/tasks/{task}`, `PATCH api/zena/tasks/{id}/status`): a task the user may not see answers exactly like a missing one (404, same body apart from the request id) and is not changed. A visible task the task policy does not let the user change stays a refusal (403), as before.
- **Escalating an overdue task** (`POST api/zena/tasks/{id}/escalate-overdue`): a hidden task answers like a missing one; no notification, event or details.
- **Naming a hidden task in a change:** a dependency the user may not see fails exactly like a missing one (`api/tasks`, `api/zena/tasks`). On `api/v1/tasks` every validation rule and check reads the task through one place that treats a hidden task (or another company's) as missing, so a name taken in its project, its project's components or dates, its status or its progress cannot reveal it; a dependency stops at its first failing rule.
- **Bulk task export** (`POST api/tasks/bulk/export`): counts and writes only tasks the user may see; naming a hidden task or project counts like a missing one; the Owner its whole company, never another.
- **Who loses something:**
  - *Changing a task:* nobody with a canonical role. The task policy already lets only an assignee or the project's PM (holding `task.update`) change a task, and both see it. Only a PM of the project who lacks `project.view` loses it; the canonical Project Manager holds `project.view`. The development seed's roles lack `project.view` (the production role set has it), which is why legacy tests needed a fixture.
  - *Bulk task export:* **the canonical Project Manager** (who holds `work.export`) used to export every task of the company; it now exports only the tasks it may see (its projects and its own assignments). This is the same information S0.5 "Chọn W1"/"Chọn T1" already withholds from it on the task page and, since S0.20, on the task APIs; recorded here so it is visible. The Owner still exports its whole company.

Evidence: new test `UatRecovery18dS21TaskActionsTest` (4 tests, 126 assertions, canonical grants; a test role adds the route codes only to the PM so a refusal shows the visibility rule). RED on the code before: all 4 failed (403 instead of 404, a hidden dependency accepted, a hidden task's name confirmed on api/v1, the export counting the whole company). Mutations: 14, 13 caught (including each of the four places on api/v1 that read the task reverted to an unchecked read, added after the independent review's F2); the `bail` on api/v1 dependencies is not observable today because every api/v1 dependency answers 500 (found below); the test pins that a hidden and a missing dependency answer alike. Existing tests changed because of this rule (fixtures only, no assertion changed): the user who changes or escalates a task now holds `project.view` and leads or takes part in the project (`TaskOverdueEscalationApiTest`, `EventRecordOutboxApiTest`, `V1TaskUpdatePermissionTest`, `UatRecovery04TaskOwnershipTest`, `UatRecovery04bTaskSurfaceTest`, `UatRecovery04cSurfaceAndPmTest`); where a test pins the policy's 403, the user is made a participant so it sees the task and the 403 is still what is checked (the S0.12 precedent). Two export tests needed fixtures too, found by the first full validation (the implementer's related-file summary had wrongly filtered out files that both failed and had deprecations; corrected, and the 73 files rerun with a correct filter): in `ExportTenantIsolationTest` and `LegacyCsvExportSafetyTest` the exporter now holds `project.view` and leads the projects it exports. Two tests there pin that the task export never queries `task_assignments`. For anyone but the Owner the visibility rule necessarily reads the exporter's own assignee rows in the export's WHERE (S0.5 "Chọn T1"). In those two tests the exporter is therefore made the company Owner, whose rule reads none, so the assertion (the export never loads assignments into the file) is unchanged and still checked. 73 related test files run one file per line: all pass (`Api/PerformanceTest` executes no test, as before). deptrac 0 violations; PHPStan and code style clean on the changed `app/` files.

Found, not changed:
- Any `dependencies` value on `PUT api/v1/tasks/{task}` answers 500 for everybody (the cycle check is typed for integer ids; task ids are ULIDs), and the `dependencies.*` rule requires an integer; existed before.
- The task policy does not let the Owner change a task it is not assigned to or the PM of (403 on the change APIs); existed before, and the Owner permission table does not cover task changes.
- `POST api/projects/bulk/export` counts and writes the whole company's projects for any `work.export` holder, the canonical PM included (the S0.20 review's note; a project list, not a task list, so outside this slice).
- On the task web page, `POST app/tasks/{task}/block` and `/unblock` answer a hidden task 403 and a missing one 404, and `POST app/tasks/{task}/assignee` answers a hidden task with a redirect and a missing one 404: they reveal that the task exists, change nothing.
- `TaskController` (`app/`) methods `assignUser`, `assignTeam`, `updateDependencies` and the watcher methods have no visibility check but no route reaches them. The task-assignment, schedule and compensation routes were not fully examined.
- On `PUT api/v1/tasks/{task}`, sending `actual_hours` without `estimated_hours` answers 500 for everybody (the check reads the route id as a task); reveals nothing.

**S0.21 validation and review (2026-12-23).** Full validation on the reviewed files (base `19fda38b3`, run after every edit, with nothing else running in the worktree): Feature 2809 OK; Integration 31 OK; Unit only the 5 known `EvidenceFreshnessLiveCheckTest` failures; API suite 818 passed; performance and hygiene OK; PHPStan no errors; deptrac 0 violations; SSOT, recovery inventory and parity exit 0; MySQL 8.0.46 713 of 713; Dusk exit 0. The earlier run (before the export fixtures) had stopped on `ExportTenantIsolationTest`, which my related-file filter had hidden; that is fixed above. `INDEPENDENT_REVIEW` by a different agent, two rounds, each bound by sha256 to the files committed: round 1 approved with two should-fix points (this Part's "who loses something" wording, and a test gap on the api/v1 reads), both closed; round 2 approved, no blocker. Round 2 notes, recorded and not changed: the "assignments are never loaded" export guard now runs only for the Owner (optional hardening: also run it as the PM); two SQLite-only tests in `ExportTenantIsolationTest` fail on MySQL, as they did before; and "who loses something" covers the canonical roles; a custom role holding `work.export`, or `task.update` as a project PM, without `project.view` also loses. Code commit `e61dcfd8d`.

Still open, recorded, not started: the items of Part 18 not closed here (filters answering 500, the MySQL phase crash, `searchTasks`, `interaction-logs`, analytics and the legacy bulk export, dependencies of a visible task naming a hidden one); the axios advisory above; and the earlier open items listed in Part 18.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 20 — S0.22: axios upgrade for the new advisory (Owner instruction 2026-12-23, typed in the side session, verbatim "Đồng ý nâng axios"; local only).** The S0.20 CI's "Security Vulnerability Scan" failed on GHSA-6746-99mh-37fc (high; `axios` 1.20.0, fixed in 1.21.0; published 2026-12-22). This was reported to the Owner before any change of scope, and the Owner approved the upgrade as its own small slice.

- **Change:** `package.json` asks for `axios` `^1.21.0` (was `^1.6.2`); `package-lock.json` changes only the `axios` entry (1.20.0 to 1.21.0, from registry.npmjs.org, with its integrity hash). No other package and no application code changes. The browser code imports axios only in `resources/js/bootstrap.js` (as `window.axios`); `resources/js/app.js` uses it for default headers and request/response interceptors. No call pattern changes.
- **Who gains or loses something:** nobody; no permission or data changes.

Evidence: `npm ci` and `npm run build` succeed; `npm audit --package-lock-only` (as the CI scan runs it) finds 0 vulnerabilities; `composer audit` finds no advisory. Browser (Dusk) suite on the new build: 26 passed (100 assertions), run alone. `INDEPENDENT_REVIEW` by a different agent, bound by sha256 to the files committed: approved, no blocker; it confirmed the lockfile's integrity against the published 1.21.0 package, that axios 1.21.0 needs no other package change, that `npm audit --package-lock-only` reports the advisory on the old lockfile and 0 on the new one, and that the one breaking change in 1.21.0 (header defaults set as class instances) does not touch how the app uses axios. Notes, not changed: the lockfile also updates its own copy of the `package.json` range; newer axios releases exist (1.21.0 is the smallest fix). Code commit `e329ac823`.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**S0.21 and S0.22 push and CI (2026-12-23).** Owner, typed in the side session, "Đồng ý đẩy lên": pushed as a fast-forward `19fda38b3..fcae0ceee` (4 commits). CI there 37/37 green, "Security Vulnerability Scan" included. PR #422 stays Draft, auto-merge off, MERGE_NO_GO.

**Part 21 — S0.23: documents shown inside another record (Owner instruction 2026-12-23, verbatim "Làm phần tài liệu", relayed; closes the S0.17 independent review's F1; local only).** No grant; nobody gains a view. No new business decision: these answers now show exactly the documents the API would open for the user, the existing rule of `GET api/zena/documents/{id}` (S0.13, S0.17): the `document.view` code, and a document of a project the user leads or takes part in, or that it uploaded or is the designated approver of (`VisibleRecordScope::listLinkedDocuments`). A deleted document opens for nobody and is shown to nobody. The Owner keeps its whole company.
- **Where:** `GET api/projects/{project}` and `api/zena/projects/{id}`; the project list `GET api/projects` and `api/zena/projects` (same gap, found now: it already listed only the user's projects, but gave their documents without `document.view`); `GET api/zena/change-requests/{id}`; `GET api/zena/submittals/{id}`.
- **Unchanged:** who may open the project, change request or submittal itself, and everything else in the answer. The document list is always present, empty when nothing may be shown.
- **Who loses something:** of the canonical roles only the Owner holds `document.view`. The canonical Project Manager and Project Member (and Finance and site_engineer) therefore no longer receive document details through these APIs, as they already cannot open a document through the API. Their web pages are unchanged: `/app/documents` still lists the documents of their projects, and a task's page its linked documents (DOC-TASK-1). No page or script of the app reads the documents from these answers.

Evidence: new test `UatRecovery18eS23LinkedDocumentsTest` (5 tests, 165 assertions, also on MySQL 8.0.46), including a comparison of the rule with actually opening each document. RED on the code before: 4 failed on a leaked document; the fifth calls the new rule, which did not exist. Mutations: 10 of 10 caught (each condition of the rule, one widening, and each of its four calls). Fixtures: `Api/ChangeRequestApiTest` and `ChangeRequestApiTest` each give the actor `document.view` in the one test that expects a linked document; no assertion changed.

`INDEPENDENT_REVIEW` round 1 (2026-12-23, a different agent, sha256-bound): **changes requested**. F1 (Medium): the project answers still showed deleted documents, because `Project::documents()` uses a model without the soft-delete scope (existed before); closed in the rule itself, with a deleted document added to every test (3 of 5 failed before the fix). F2 (Low): the design-item route below was not recorded; recorded. F3 (Low): showing documents the user only recorded (`created_by`) was not caught; now tested. F4 (Info): the DOC-TASK-1 row above called S2.5 accepted; corrected. Round 2 (2026-12-23, new hashes): **approved**, on condition that the full validation passed on exactly those files.

Full validation on the approved files (2026-12-24, local commit `9fcc1ce18`): Feature 2814 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 718/718, MySQL parity, PHPStan, deptrac and the SSOT lint passed; Unit 960 with only the 5 known `EvidenceFreshnessLiveCheckTest` failures; Dusk 26/26. The browser step did not start in the first run (its local script had been cleaned from the temporary folder) and was run separately afterwards on the same files. Pushed 2026-12-24 as a fast-forward `fcae0ceee..e9cb1c762` on the Owner's typed "Đồng ý đẩy lên"; CI there 37/37.

**Backlog statuses corrected.** S0.4 to S0.10, S0.12 to S0.22 and S2.5 still said "accepted" although their code is on the PR. Each was compared with its acceptance criteria, its test file and its approved review, and set to `done` with `done_evidence`. S0.5a and S0.11 are not built and keep their status. `done` means the accepted work is complete on the PR, not merged or released.

Found, not changed:
- **Account security fields in project answers (new; Medium).** `App\Models\User` hides only `password` and `remember_token`, so the project list and detail give every reader of the project the other columns of its manager and members, among them `mfa_secret` (encrypted), `mfa_recovery_codes`, `email_verification_token` and `email_change_token` (hashed) and `password_history`. Any other answer that serialises a whole user has the same gap. Closed in Part 22 (S0.24).
- A member removed from a project still opens it through `GET api/projects/{project}` and receives its tasks and team: the membership check does not look at the removal. `GET api/zena/change-requests/{id}` likewise shows linked tasks and components, and change requests and submittals open for any project of the company to holders of their view code. Who may open those records is an Owner decision if it is to change.
- `GET api/zena/design-items/{id}/documents` gives a `design-item.view` holder who may open the item the version history of its document (number, comment, author, date) without `document.view`. S0.13 set who may open this route; unchanged here (review F2).

Still open, recorded, not started: the three items above; the open items of Parts 18 and 19.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 22 — S0.24: a user's sign-in secrets in answers (Owner instruction 2026-12-23, verbatim "Làm tiếp luôn", relayed; closes Part 21's first finding; local only).** No grant, no new business decision. `App\Models\User` (the only model of the users table) now also hides `mfa_secret`, `mfa_recovery_codes`, `password_history`, `email_verification_token`, `email_change_token`, `oidc_subject_id`, `oidc_data`, `saml_name_id` and `saml_data`, so no answer, event or log that serialises a user carries them. Code still reads them as attributes. `GET api/teams/{team}/members` read the users table through a join, which the model cannot protect; it now names its columns: id, name, email, avatar, and the membership's team, user, role and joining date.
- **Measured on the code before (made-up markers in every column):** `GET api/users`, `api/users/{user}`, `api/projects`, `api/projects/{project}`, `api/zena/projects`, `api/zena/projects/{id}`, `api/zena/auth-test`, `POST api/projects`, `PUT api/projects/{project}`, `GET api/zena/auth/notifications` (these three measured by the reviewer) and the answer of `POST api/auth/bulk/users/update` carried them; the bulk update and delete also copied them into `audit_logs.old_data`. **Worst: `GET api/teams/{team}/members` also gave the password hash and `remember_token` of each member** to holders of `team.member.view` (of the canonical roles only the Owner) in their own company.
- **Checked, no gap:** the login answers, the user export (named columns), broadcast events (named fields), and every other direct read of, or join to, the users table (each names its columns, counts, or does not return the row). No page or script of the app uses any of the nine fields. The team page reads only id, name, email and role; it now shows the member's role in the team, where the join had put the user's own `role` column.
- **How serious it was:** nothing working in the app fills the two-factor, password-history, e-mail token and single sign-on columns today (see below), so they are probably empty. Password hashes are filled for every user. Real data was not looked at.

Evidence: new test `UatRecovery18fS24AccountSecurityFieldsTest` (6 tests, 50 assertions, also on MySQL 8.0.46), with a sweep of every GET address of the API that needs only a user, project, task, task assignment, team, change request, document or submittal; an address about people that it cannot reach must be named in the test. Not swept: addresses that need another record (for example treasury, contracts, inspections); for these the model and the read-through of every join are the evidence. Of the 39 people addresses the sweep filled, 21 answered 200 and 15 answered 500, among them all of `users-v2` and `dashboard/simple/users`, because the middleware `production.security` they name does not exist; there is no direct read of the users table behind them (review R2-1). RED on the code before: 4 of 6 failed (the other two show that sign-in and the stored values still work, before and after). Mutations: 12 of 12 caught (each field; the team query with all columns, one extra column, and the wrong role). `Unit/Models/UserTest` lists the hidden fields exactly; its list was extended to the new contract, which makes it stricter.

Found, not changed (existed before; reproduced):
- **Resetting a forgotten password through the API fails (Medium; closed in Part 23, S0.25).** `POST api/auth/password/reset/confirm` with a valid token answers 500: `PasswordResetController` uses a password-policy service whose constructor is commented out. The password stays unchanged.
- **Two-factor sign-in and the password-history rule do not exist in practice (Medium).** `MFAService` and `PasswordPolicyService` ask for a class `App\Services\User` that does not exist, so every call with a user fails; the library `pragmarx/google2fa` is not installed; no route calls them; and their columns are not fillable, so `update()` would not store them (the same holds for the e-mail token columns; the single sign-on callback answers 500). The profile page still shows an "Enable 2FA" button that does nothing. The instruction to keep two-factor and password history working could therefore only be shown as "the stored values are still read".
- **Audit rows written before** by a bulk user update or delete may hold these fields in `old_data`. Not looked at and not changed; cleaning real data needs the Owner. If SAML sign-in is ever repaired, `SAMLService` writes `saml_name_id` into the audit log by name; that must change with it.
- **Owner question, not blocking:** answers still give colleagues account-state fields, for example `last_login_ip`, `last_login_at`, `mfa_enabled`, `password_changed_at`, `password_failed_attempts`, `locked_until`, `pending_email` and `preferences`. Which profile fields colleagues may see is a business choice.

`INDEPENDENT_REVIEW` round 1 (2026-12-24, a different agent, sha256-bound): **changes requested**. F1 (High): the team members answer above, missed because only direct reads of the users table had been checked, not joins, and the sweep made no team; closed, with a test. F2 (Medium): the sweep did not say what it skipped; closed. F3, F4 (Low): two incomplete statements; corrected. Round 2 (2026-12-24, new hashes): **approved**, with two Low remarks on this text, both taken up.

Full validation on the approved files (2026-12-24, local commit `43868247d`): Feature 2820 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 724/724, MySQL parity, PHPStan, deptrac and the SSOT lint passed; Unit 960 with only the 5 known `EvidenceFreshnessLiveCheckTest` failures; Dusk 26/26. Pushed 2026-12-24 as a fast-forward `fcae0ceee..e9cb1c762` on the Owner's typed "Đồng ý đẩy lên"; CI there 37/37.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 23 — S0.25: a user who forgot the password can set a new one (Owner instruction 2026-12-24, verbatim "Sửa tiếp", relayed; closes Part 22's first finding; local only).** No grant, no new business decision, no mail provider or production setting. The login page now links to a page that asks for the address; the link in the e-mail opens a page to choose a new password; the API routes `api/auth/password/reset*` use the same service (`App\Services\Auth\PasswordResetService`).
- **Reproduced before the change:** a valid link answered 500 and left the password unchanged; checking a valid token answered "Invalid token"; an unknown address answered 422 "No account found with this email address."; a deactivated account was sent a link; the web had no request page, no page for a new password (`GET /password/reset` went back to `/login`) and no link on the login page; a session stayed open after a password change.
- **Same answer for every address** (known, unknown, deactivated, deleted), in the API and on the web, for asking, checking and confirming. The e-mail is written after the answer has been sent, and a refused link takes at least 0.6 s, so the time does not tell either, also for parallel attempts: the account is locked only after the link was found valid. ("After the answer" holds under PHP-FPM, which the Docker images use; PHP's own test server makes the caller wait for the mail.) A failing mail server or database does not show in the answer.
- **The link** works once, for 60 minutes, for the account it was sent to; a newer link replaces it (so anyone who knows an address can make its last unused link stop working, once a minute; usual for this kind of link); a deactivated account cannot use it. It is built from `APP_URL`, never from the request's host name. Token and address stand after the `#`, which browsers do not send, so no server log holds them. The message is sent directly, because a queued one would store the link in the jobs table.
- **Limits:** one e-mail a minute per account; per network address 5 requests and 10 attempts a minute on the web, and the API limit as before. The password rules of the API apply unchanged; among them the check against leaked passwords, which asks `api.pwnedpasswords.com` with 5 characters of a hash (existed before).
- **After a reset** the user's API tokens and "remember me" cookies are gone, and every open web session ends on its next request (new middleware `EndSessionsAfterPasswordChange` in the `web` group), also one opened before this change was installed. An audit row `auth.password.reset` says who, when, and from where; no token, password or address is logged.
- **Visible change to the admin reset** (`/admin/users/{user}/reset-password`): it works as before and now also ends that user's open web sessions. One exception (review R2-1): a session opened before this change was installed, and not used between the installation and the admin reset, stays open, because the admin reset does not store the time of the change; this can only happen within one session lifetime after the installation. An Owner who resets the own password there stays signed in and sees it once, as before. API tokens are not touched by the admin reset, as before.
- **A test changed on purpose:** `AuthTest::test_password_reset_invalid_email` required the 422 answer above, which contradicts the instruction "same answer for known and unknown emails"; it now requires the same answer as for a known address and that nothing is stored. `test_password_reset_request` is stricter (sent once, active accounts only).

Evidence: new test `UatRecovery18gS25ForgottenPasswordTest` (22 tests, 221 assertions, also on MySQL 8.0.46; fake mail). Mutations 29 of 29 caught. Two requests at the same moment with one link on MySQL: exactly one succeeded in 5 of 5 rounds; without the lock both did in 5 of 5. Eight parallel attempts with a made-up link took 0.60 to 0.61 s each for an existing and for an unknown address (3 rounds each). In Chrome (Dusk, run by hand): `AuthenticationTest::test_password_reset_flow`, which described this flow before it existed, and the new `test_password_reset_link_sets_a_new_password` pass; CI runs only the `Projects` and `Crm` browser folders, so these two are not in CI.

Before real use (Owner decision, not done here): real e-mail sending must be set up, with `APP_URL` as the public address. `MAIL_MAILER=log` must not be used in production, as it writes the message, link included, to the log.

Found, not changed (existed before; reproduced): a signed-in account without any role is sent back and forth between `/login` and `/app/today` until the browser stops (Low). Out of scope as instructed: two-factor and blocking reused passwords.

`INDEPENDENT_REVIEW` round 1 (2026-12-24, a different agent, sha256-bound): **changes requested**. F1 (Medium): the account was locked before the link was checked, so parallel attempts queued for existing addresses only and told them apart; closed, measured again. F2 (Low): no test that the answer comes before the mail, nor for a change of user in one session; tests added. F3 (Low): a session older than the change could survive a reset; closed. F4 (Low): a newer link opened in the same tab was ignored; closed. F5 (Low): a database fault while checking a link told addresses apart and logged one; closed. Round 2 (2026-12-24, the same agent, bound to the 22 file hashes): **approved**, with one Low remark that does not block (R2-1, recorded at the admin reset above, not changed).

Full validation on the approved files (2026-12-24, hashes equal before and after; local commit `8e878c427`): Feature 2842 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 746/746, MySQL parity, PHPStan, deptrac and the SSOT lint passed; Unit 960 with only the 5 known `EvidenceFreshnessLiveCheckTest` failures; Dusk 26/26. Pushed 2026-12-24 as a fast-forward `e9cb1c762..f35570d99` on the Owner's typed "Đồng ý đẩy lên"; CI there 37/37.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 24 — S0.26: faults that hit everybody concerned (Owner instruction 2026-12-24, typed in the side session, verbatim "Làm tiếp việc còn mở"; closes Part 23's redirect finding and two findings of Part 18; pushed 2026-12-24 on the Owner's typed "Đồng ý đẩy lên", CI 37/37 on `a01cdf0d6`).** No grant, no new business decision, no database change.
- **The circle after signing in** (Part 23): an account that may not open the start page `/app/today` was sent back to `/login`, which sends a signed-in user to `/app/today` again. All five canonical roles may open that page, so this met only accounts without a role (or with a role made without `task.view`). Such an account now lands on a new page, `/app/no-access` (answers 403, needs a sign-in but no permission), which says so and offers the start page and signing out. It is reached when the start page is denied, or when a page is denied a second time with no permission-checked page opened in between, so addresses such as `/projects` and `/tasks`, and a role taken away while someone works, end there too. Other denials go back with the message as before, and the JSON answers are unchanged.
- **Sums on MySQL** (Part 18): MySQL gives a sum as a string where the code promises a number. The work-template project task list, the conditional list, opening a task, changing it and its progress answered 500 for everybody; fixed in both `ProjectPhase` models. **Sending a quote** from the CRM answered 500 for the same reason (found by the review); fixed. The sums of approved change requests (both `ChangeRequest` models; called from nowhere today) are fixed with them.
- **The page of a construction contract on MySQL** (found by the sweep below) answered 500 for everybody: it counted inspections by a column that does not exist, which SQLite reads as text (so it always showed 0). It now counts the inspections of the contract's project that the viewer may open (`InspectionAuthority`, S0.19).
- **Five filters of the API task lists** (Part 18; `GET api/tasks`, `api/zena/tasks`, `api/projects/{id}/tasks`): `assignee_id`, `watcher_id`, `overdue`, `due_soon` and `search` answered 500. They work now and only narrow the tasks the user already sees (S0.20). Assigned means what it means there (`assigned_to`, `assignee_id`, or an assignment with role assignee). Overdue means open and ended before today, as on the page "Hôm nay"; due soon means open and ending within 3 days, or `due_soon_days` (0 to 365). `overdue=0` and `due_soon=false` now mean off; any other wrong value gets 422.
- **Creating a task with watchers** answered 500 and created nothing; it works now. Watching opens nothing: `VisibleTaskScope` does not count watchers, and the watcher rule in `TaskPolicy` (`view`, `comment`) has no caller.

Evidence: new test `UatRecovery18hS26BrokenForEverybodyTest` (11 tests, 369 assertions; SQLite and MySQL 8.0.46). On MySQL `ProjectTaskControllerTest` failed 4 of 10 before and passes now, as do `ServiceLineGateTest` (10) and the five contract page tests that failed. Mutations: 42 of 42 caught. In Chrome (Dusk, run by hand; CI runs only the `Projects` and `Crm` browser folders): `AuthenticationTest::test_an_account_without_a_role_gets_a_page_and_can_sign_out` passes.

Sweep: the whole Feature folder was run once on MySQL (CI runs only part of it there). After the contract page fix, what still fails is: tests written for SQLite (`PRAGMA`), tests that compare the key order of stored JSON or need a backup client, a few others not examined one by one, and the two dashboard interfaces below.

Found, not changed (existed before):
- Two dashboard interfaces that no page uses answer 500 on MySQL because they ask for columns that do not exist: `api/v1/dashboard/role-based/projects` (`progress_percentage`; already recorded in report 110) and `api/zena/site-engineer/dashboard` and its task list (`tasks.type`).
- An account without a company gets a JSON error (400) instead of a page on `/app/today`.
- `GET api/zena/tasks?search=` refuses some ordinary characters, for example `!`, `(` and `&`, with 400 (its input filter).
- `TaskController::statistics` adds all its conditions to one query, so its figures would be wrong; it has no route. `TodayPerformanceTest`'s query count test fails when run alone, also before this change.

`INDEPENDENT_REVIEW`: round 1 asked for changes (one High: three existing tests broken by the first design; one Medium: the circle through `/projects` and `/tasks`; Low points and the quote fault); all repaired. Round 2: approved. Code commit `6b2d14cd5`, exactly the reviewed files; this validation text and the additions below were written after the approval.

Full local validation on the reviewed files: Feature 2853 (34 skipped), Integration 31, API 825, Recovery on MySQL 757 of 757, database parity 9, browser tests 26, PHPStan, deptrac and SSOT green. Unit: 960 with only the 5 `EvidenceFreshnessLiveCheckTest` failures that this machine always shows.

Added from round 2:
- From a page without a permission check, such as `/app/dashboard`, a second click on the same closed link shows the no-access page instead of going back. Someone whose session ends on that page returns to it after signing in; it links to "Hôm nay".
- Not changed (existed before): `GET api/v1/notification-rules/project/{projectId}` answers 500 (it declares a whole number, the id is text).
- Not changed (existed before, found by reading): the page of a construction contract lists all tasks and counts all open defects of the project, also for a reader who takes no part in it. Of the seeded roles only the Owner reads contracts, so this concerns roles a company makes itself; whether it is wanted is an Owner decision.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 25 — S0.27: a hidden task on its web pages, as a dependency, in counts and in the v1 project answers (Owner instruction 2026-12-24, typed in the side session, verbatim "Làm tiếp việc còn mở"; closes the open items of Part 14 and one of Part 19; pushed 2026-12-25 on the Owner's typed "Đồng ý đẩy lên", fast-forward `a01cdf0d6..93914920d`).** No grant; nobody gains a view. No new business decision: a task follows the rule for seeing it (`VisibleTaskScope`; Owner decisions "Chọn W1", "Chọn T1", "Làm S0.6"), as its API has since S0.16, S0.20 and S0.21.
- **The task's web pages** (found here, reproduced): `GET /app/tasks/{task}`, `/edit`, `/documents` and `/history` checked only the company, so any account of the company, even one without a role, could read any task by its address, with the names of its linked documents. They now open only for who may see the task; a hidden task is answered exactly like a missing one. The page and the edit page say "Công việc không tồn tại hoặc bạn không có quyền truy cập."; the page sends the user to the Tasks page (before, a missing task sent the user to an API address).
- **The forms on that page:** `/block`, `/unblock` and `/assignee` answer a hidden task with the same 404 as a missing one (before: 403, or a redirect). Who may use them is unchanged.
- **Dependencies:** opening a task (`GET api/tasks/{task}`, `api/zena/tasks/{id}`), its dependency list, and the answers after adding or removing one leave out tasks the user may not see. The links themselves stay.
- **Removing a dependency** (`DELETE api/zena/tasks/{id}/dependencies/{dependencyId}`): the task is checked first, and a hidden or another company's dependency fails exactly like a missing one (422), so it no longer tells whether a task exists. So a PM cannot remove a link to a task it may not see.
- **The assignment count** (`GET .../users/{id}/assignments/stats`) counts only assignments of tasks the user may see, as the list beside it.
- **The v1 project answers** (found by the review): `GET api/v1/projects` gave every `project.view` holder all projects of the company, soft-deleted ones too, each with all its tasks. It now lists the projects the user may see (`DashboardProjectScope`), as `api/projects` has since S0.4. `GET` and `PUT/PATCH api/v1/projects/{id}` still open by id (O-3; writing needs `project.update`), but carry only the tasks the user may see.
- **Who loses something:** staff who opened tasks of projects they neither lead nor take part in, by address or from the task links on the project page; reviewers and observers of a task outside their projects ("Chọn T1"); the PM and participants of a soft-deleted project (the Owner and a real assignee keep the task); and participants whose role lacks `project.view` (all five canonical roles hold it). This is what the Tasks page already does. The project page itself stays open to the whole company by its address, and lists its tasks (O-3), on purpose; its task links now lead such a reader to the message above, or, without `project.view`, to the general "Bạn không có quyền thực hiện thao tác này." or the no-access page (S0.26; no circle).

Evidence: new test `UatRecovery18iS27HiddenTasksTest` (6 tests, 312 assertions; each failed before its fix; SQLite and MySQL 8.0.46): hidden, missing and another company's task compared on status, address, message and body, as page and as JSON (the test checks that the request really is JSON); nothing written on refusal; the PM, a participant, an assignee and the Owner keep every page, and the PM every form. Mutations: 19 of 19 caught.

Fixture changes, no assertion changed or removed: `UatRecovery09bPrj1ProjectTenantIsolationTest` (the two readers take part in the project they list), `Api\TaskDependenciesTest`, `Api\V1DashboardTaskAssignmentsCompatibilityTest` (its PM holds `project.view`, as in production), `UatRecovery11PilotMembersAndAssignmentTest` (the project creator sees the task through a secondary assignment, so the PM rule is still what refuses), `UatRecovery15DocTask1TaskDocumentsTest` (the staff member takes part), `RouteOwnershipReconciliationTest` (the reader is the assignee), `Zena\BlockerUiTest` (the viewer takes part).

Found, not changed:
- **Opening any project by its address** (O-3) works for every account of the company, also one without a role, and the page lists the project's tasks with their assignees. The same goes for its edit page (reading only: saving needs `project.update`). So does the one-page summary (`GET /app/projects/{project}/oppm`, needs `project.view`), which names blocked and overdue tasks with the blocker note and people. Whether these should follow the rule for seeing a project is one Owner decision.
- Task and v1 project answers still carry the bare ids of a task's dependencies (`dependencies_json`, `dependencies`); a hidden one shows as an id only, no name.
- Counts and totals on other pages and dashboards were not searched for hidden tasks.

`INDEPENDENT_REVIEW`: round 1 asked for changes (the v1 project answers, real JSON in the test, two inexact sentences here), all made; round 2 `approved`, bound to the 15 file hashes committed as `fd92c99df`. Two remarks, nothing to change: the answer after creating a v1 project still loads its tasks without the rule (a new project has none); and a creator who is not the Owner finds the new project in the v1 list only once it leads it or is added, as in `api/projects` since S0.4.

Full validation on the reviewed files (2026-12-25): Feature 2859 (34 skipped), Integration 31, Unit 960 with only the 5 known `EvidenceFreshnessLiveCheckTest` failures of this machine, API 825, Recovery on MySQL 8.0.46 763/763, parity 9, Dusk 26/26; PHPStan, SSOT and deptrac clean.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 26 — S0.28: predis upgrade for two new advisories (Owner instruction 2026-12-25, typed in the coordinating session and relayed here, verbatim "Vá Predis ngay"; local only).** The "Security Vulnerability Scan" on `93914920d` failed on two advisories for `predis/predis` before 3.8.2, both reported 2026-12-25: GHSA-wq5p-q267-q2qv (low: string client options can be called as PHP functions) and GHSA-694h-p8j6-pw4j (medium: TLS settings not applied to discovered cluster and replication nodes). S0.27 changed no dependency.

- **Change:** `composer.lock` only: `predis/predis` 3.8.1 to 3.8.2, the smallest fixed version. `composer.json` already allows it (`^3.2`). No other package, no application code and no scan setting changes; no advisory is ignored.
- **Exposure:** by default the app talks to Redis through the `phpredis` extension; predis is used only where `REDIS_CLIENT=predis` is set. No cluster or replication connection is configured in `config/database.php`. What a real server sets was not looked at.
- **What else 3.8.2 changes:** it adds the configured key prefix to some commands that lacked it (such as `TOUCH`, `COPY`, `GETEX` and keys watched inside a transaction), and decodes a user name and password written inside a Redis address. The application's own code calls none of those commands.
- **Who gains or loses something:** nobody; no permission or data changes.

Evidence: `composer audit --locked` reports both advisories on the old lock file and none on the new one; `composer validate` passes. The app's cache, tags, locks, queue and the plain commands gave the same answers through predis 3.8.1 and 3.8.2 on a separate temporary Redis server. The automated suites do not use predis.

`INDEPENDENT_REVIEW`: `approved` in round 1, bound to the 3 file hashes committed as `98d6d1a8e`; one wording remark, applied above after the review.

Full validation on the reviewed files (2026-12-25): Feature 2859 (34 skipped), Integration 31, Unit 960 with only the 5 known `EvidenceFreshnessLiveCheckTest` failures of this machine, API 825, Recovery on MySQL 8.0.46 763/763, parity 9, Dusk 26/26; PHPStan, SSOT and deptrac clean. CI on `93914920d` ended 36 of 37: only the Security Vulnerability Scan failed, on these two advisories.

Pushed 2026-12-25 on the Owner's typed "Đồng ý đẩy lên", fast-forward `93914920d..498ad356f`; CI on `498ad356f` green, 37 of 37.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 27 — S0.29: only who may see a project opens or changes it (two Owner decisions of 2026-12-25; local only): "Chọn Giới hạn" (reading; typed in the coordinating session and relayed here) and "Giới hạn sửa" (changing; typed in this session).** The question was whether the project page and the one-page summary (OPPM) stay open to every account of the company by their address. The decision replaces O-3 where it kept reads of one project open to the company. The first review then showed that every canonical Project Manager could still change, and through the answers read, any project of the company. The Owner was asked whether a Project Manager may edit a project it does not take part in, with the note that a System Admin would still appoint project managers as approved in O-16, and answered "Giới hạn sửa". No grant; nobody gains a view. The rule is the existing one (`DashboardProjectScope`): the Owner, the project's PM and the people who take part in it, with `project.view`; everybody else, also an account without a role, is answered exactly as for a project that does not exist.

- **Pages:** `/app/projects/{project}`, its edit page, the documents made from it, `/oppm` with its decisions, closed periods and their comparison, and `/milestones`. The forms on the OPPM and milestone pages answer such a reader with the same 404 (before: 403, or accepted for a `project.update` holder outside the project).
- **Other reads of one project:** `GET api/projects/{id}` and its twin `GET api/zena/projects/{id}`, `GET api/v1/projects/{id}`, `GET api/v1/rbac/assignments/projects/{project}/users` and the legacy `GET /projects/{project}`. `GET api/projects/{id}` keeps its older, narrower check on top: it still refuses the Owner and the PM when they are not in the team list (403, existed before).
- **Baselines (plan dates and cost):** every read and change of a baseline, by project or by its own id, on `api/v1` and the older `api/projects/{id}/baselines` and `api/baselines`.
- **Changes ("Giới hạn sửa"):** saving, status, both recalculations and deleting on `api/projects`, `api/zena/projects`, `api/v1/projects`, the older `/projects/{project}` and the web form; closing a baseline; bulk project update (such a row is refused as a missing one); and adding, changing or deleting a work group (component), because that also changes the project's progress and cost. The permission is still needed; seeing the project is now needed too.
- **Appointing a manager (O-16) stays:** a holder of `project.assign_manager` with `project.update` (System Admin) may still set the manager of any project of the company, singly or in bulk, but outside its own projects only the manager changes: other fields in the same request are left out, and the answer carries the id and the manager only. For that person the edit page becomes a form with the project's name and the manager alone; as before, no list leads to it, so the address of the project is needed. The form cannot leave the manager empty; the API still can.
- **Export:** `POST api/projects/bulk/export` wrote every project of the company for a Project Manager, which would have undone the decision; it now holds only the projects the user may see (recorded as open in Part 19's list; the Owner still exports all).
- **No dead links or circles:** the task, opportunity and work-instance pages and the milestones on "Hôm nay" show the project's name without a link to a reader who may not open it. Appointing a manager from outside, or removing oneself from a project, leads to the project list.
- **Who loses something:** every canonical Project Manager, for projects it neither leads nor takes part in (before: open, change, baselines, export); a System Admin, who outside its projects changes only the manager; staff who opened projects they do not take part in; whoever holds a task, reviews or observes one without taking part (an assignee keeps the task page and its work, not the project page); accounts without a role; and participants, or a project's PM, whose role lacks `project.view` (all five canonical roles hold it). An outsider who needs the project must be added to it. The Owner loses nothing.
- **Fault found and fixed:** changing the progress of a work group ended in an error in any project that has participants (the notification listener read each participant in the wrong form). Older tests never had participants, so it stayed unseen; the tests below now do. Before, the error meant that nobody was told; now the current participants with an enabled notification rule are, not people removed from the project.

Evidence: new test `UatRecovery18jS29ProjectPageTest` (13 tests, 493 assertions; the access tests failed before the change; SQLite and MySQL 8.0.46): hidden, missing and another company's project compared on status, address and body; nothing written on refusal; the Owner, the PM and a participant keep every page and, with the permission, every change. Mutations: 68 of 68 caught.

Assertions changed, only because of this decision:
- `UatRecovery01` `test_CHAR_same_tenant_non_member_can_read_project_and_task_list` (name kept, the decision package cites it): the non-member now gets 404 on the project page, and opens it once it takes part.
- `UatRecovery18iS27HiddenTasksTest`: a hidden project by its id in the v1 answers is now 404 for the PM of another project and for an assignee (before: opened with only their tasks); an editor outside the project now gets 404 for a change, and after joining a project the answer lists that project's visible tasks (before: 200 with an empty task list).
- `UatRecovery18eS23LinkedDocumentsTest`: people removed from a project now get 404 on it (before: opened, with only their own documents).

Fixtures changed, no assertion changed, each because its actor did not take part in the project it opened or changed, or its role lacked `project.view` (the development seed's roles lack it; the production role set holds it): `RouteOwnershipReconciliationTest`, `ProjectBaselineTest`, `GAP042RbacProductionFidelityTest`, `ProjectMilestonePageTest`, `ProjectApiTest`, `Api\ProjectApiTest`, `Api\ComponentApiTest`, `Api\V1PermissionGapTest`, `Api\V1ProjectAndChangeRequestRoutesTest`, `Api\ExportTenantIsolationTest`, `Api\LegacyCsvExportSafetyTest`, `ProjectTest`, `Web\ProjectDocumentChecklistTest`, `ProjectHealthReadServiceTest`, `TreasuryWebPagesTest`, `ProjectPnlTest`, `LabourCostReportTest`, `ProjectDesignSectionTest`, `ProjectContractsRollupTest`, `ProjectOppmDecisionTest`, `ProjectOppmPageTest`, `ProjectOppmOverlayTest`, `ProjectOppmSnapshotTest`, `DocumentTemplateRenderTest`, and the recovery tests 03b, 04b, 04c (both), 04d, 09b, 09c, 09Cmp1, 10b, 10c and 16b. Where a test proves that someone cannot take the manager's place, that person now takes part in the project, so the refusal is still the manager rule and not the new one. They use the new helper `Tests\Traits\JoinsProjects`.

Unchanged, recorded:
- "Hôm nay" still names the milestones of the projects a person holds open tasks in, also when the person may not open the project (now without a link).
- The daily Slack message about overdue tasks goes to one channel of the company and keeps its links; whoever may not open the project gets the 404 there.
- Adding and removing members (`role.assign`, canonically only the Owner) keeps its own permission, also outside the project.
- Reading work groups (`component.read`) stays open in the company; only changing them is limited.
- `api/v1/interaction-logs?project_id=` (empty list against 404), `api/projects/{id}/interaction-logs` (500 against 404) and `api/v1/dashboard/role-based/*?project_id=` let an outsider tell a hidden project from a missing one; they show no data of it.
- Existed before: the baseline list, current baseline and variance answer 500 when a baseline exists, to everybody who may read them (an undefined constant and a wrong number type); changing a baseline on `api/v1` stores the change and then answers 500 for the same reason.
- A company-made role that may appoint managers but lacks `project.view` lands on a 403 page after saving; the change itself is stored.
- An account without a role is sent away by the older role check on some pages (302), the same for a hidden and a missing project.
- Pages and changes with their own permission keep it: treasury, work templates and work instances, inspections and contracts. Change requests did too; they follow the project since S0.30 (Part 28).
- `/operator/reports` names every project of the company to who holds `report.view`, and its export writes their status, progress, budget, cost and dates to who holds `report.export` (of the staff roles only System Admin). Existed before, not changed.
- `POST api/zena/projects/{id}/apply-template` answers 403 for a hidden project and 404 for a missing one; nothing is written.
- The demo pages `/app/projects/{id}/design` and `/construction` show no data of a project. `api/projects/statistics` and `/dropdown` were not examined.
- Existed before, not changed: `GET api/realtime/projects/{project}/activity-feed` and `/activity-statistics` answer 500 to everybody who passes their gate (a missing import), so they show nothing; if they are ever repaired, they need this rule too.

Full validation of the reviewed files on 2026-12-25, before the commit: Feature 2872 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 776, MySQL parity 9, Dusk 26 of 26, all without a failure; Unit 960 with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures; PHPStan, SSOT lint and deptrac clean. Pushed on 2026-12-25 on the Owner's typed "Đồng ý đẩy lên" (head `1cf98ebfa`).

`INDEPENDENT_REVIEW` by a separate agent: rounds 1 and 2 `changes_requested` (findings fixed), round 3 `approved`, bound to file hashes. The code and tests are committed as `3a8849919`, identical to the approved files. After the approval this register gained only this result, the validation figures and the sentence that the manager form cannot leave the manager empty.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 28 — S0.30: change requests follow the project (Owner decision of 2026-12-25, typed in this session: "Giới hạn").** The Owner was asked whether change requests are limited too, because a Project Manager outside a project could still read their name and cost and approve or reject them (Part 27). The choice offered: only the Owner, the project's PM and the people who take part in it read, approve or reject a change request, with the permission as today; a Project Manager who helps to approve for another project must be added to it. No grant; nobody gains a view. The rule is the existing one (`DashboardProjectScope`, through `VisibleRecordScope::listChangeRequests`); anyone else is answered exactly as for a change request that does not exist.

- **Reads:** the list and page `/operator/change-requests`, and on `api/zena/change-requests` the list, one change request and its timeline.
- **Changes:** on the same addresses submit, approve, reject, apply, edit, delete, and attaching or removing a link. Approving can raise the project's budget and move its end date, so this also closes that way to change a project from outside.
- **Creating** (follows from the decision; not named in the question): `api/zena/change-requests`, the web form and `api/v1/change-requests` accept only a project the user may see; any other is refused like a missing one. The form already offered only those (S0.9); without this a person could create a change request and then not open it.
- **Around it:** linking a document to a change request needs a change request the user may see; the number of waiting changes on `/operator` is the number its own link opens.
- **Who loses something:** of the production role set, only a Project Manager, for projects it neither leads nor takes part in. The same holds for a System Admin or a company-made role that has these permissions, and for whoever asked for a change request and no longer takes part. Also a Project Member whose old account field `users.role` is `admin`, who could create one in any project through `api/v1/change-requests`. The Owner keeps every change request, also those of a deleted project, and only can no longer create a new one in a deleted project; the project's PM and participants no longer open those of a deleted project.

Evidence: new test `UatRecovery18kS30ChangeRequestScopeTest` (11 tests, 337 assertions; SQLite and MySQL 8.0.46; 8 of 11 failed before the change, the other three show what stays: the route inventory, what the Owner, PM and participants keep, and O-17i for the Owner). Every route of both change-request controllers is in its table. Mutations: 20 of 21 caught; the one left is `getImpactAnalysis`, which no route reaches.

Assertions changed, only because of this decision:
- `UatRecovery06` `test_change_request_apply_requires_the_full_task_creation_contract`: a System Admin outside the project now gets 404 (before: 403). The O-17i refusal is therefore no longer logged for a person who may not see the project. The rule itself still holds for the Owner, who sees every change request but applies one only as a participant; the new test covers that.
- `UatRecovery18eS23LinkedDocumentsTest`: people removed from a project now get 404 on its change request (before: opened, with only their own documents). Submittals are unchanged.

Fixtures changed, no assertion changed, each because its actor lacked `project.view` or did not take part in the project: `Api\ChangeRequestApiTest`, `Api\ChangeRequestStakeholderNotificationTest`, `Api\DocumentManagementTest`, `AudChangeRequestEndDateIncrementTest`, `BusinessNotificationsTest`, `OperatorChangeRequestUiTest`, `ZenaAuditInvariantTest`, and the recovery tests 06 and 09g.

Unchanged, recorded:
- Notices keep their recipients: who asked for the change request, or is named to approve it, is told its title also when they no longer take part; the page then answers 404. The company's Slack message about an applied change request keeps its link.
- One change request still lists its linked tasks and work groups to whoever may open it, also tasks hidden from that person (S0.27 did not cover this list).
- Submittals, RFIs, inspections, contracts and treasury keep their own rules.
- Whoever uploaded a document can still remove its link to a change request they may not see (S0.15); nothing of the change request shows.
- **Fault found, existed before, not changed here (fixed in S0.31, Part 29):** creating a change request fails (500) for many projects with a Vietnamese name. The number starts with the first three bytes of the name, and an accented letter takes two or three: when the cut falls inside a letter the creation fails ("Dự án A", "Nhà B", "Đà Nẵng"), otherwise it works ("Tòa nhà C", "Ấp Bắc"). It also fails for the first change request of a second project whose name starts with the same three bytes, because the numbers must differ across all companies. Reproduced on SQLite, where the row stays stored despite the error, and on MySQL 8.0.46, where it does not.

Full validation of the reviewed files on 2026-12-25, before the commit: Feature 2883 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 787, MySQL parity 9, Dusk 26 of 26, all without a failure; Unit 960 with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures; PHPStan, SSOT lint and deptrac clean. Pushed on 2026-12-25 on the Owner's typed "Đồng ý đẩy lên" (head `cf1cfc01c`).

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (a missing test and the wording here; no fault in the production code), round 2 `approved`, bound to file hashes. The code and tests are committed as `d39d48caf`, identical to the approved files. After the approval this register gained only this result and the validation figures.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 29 — S0.31: a change request can be created in every project, whatever its name (Owner "Đồng ý sửa", typed in this session on 2026-12-25).** The Owner was asked whether to fix the fault recorded in Part 28, with the proposal to change how the number of new change requests is made and to leave the numbers already given as they are.

- **Cause:** `api/zena/change-requests` (also behind the web form) built the number from the first three bytes of the project's name, and `api/v1/change-requests` from nothing but a count (`CR-001`). `change_number` must differ across all companies, so the first could cut a Vietnamese letter in half or repeat another project's number, and the second failed for a project's first change request whenever any project already had `CR-001`.
- **Now:** the number is the project's own code, which is unique across companies, and a running number, for example `PRJ-662-20261225-077E-CR-0001`. Both addresses use the same series (`App\Support\ChangeRequestNumber`, since S0.32 `ProjectRecordNumber`). It continues after the highest number the project already has, also in an older form; before, `api/zena` followed the newest row, whatever its number, and `api/v1` counted the rows. Deleting a change request removes its row, so when the one with the highest number is deleted, that number is given again, as before. A number already taken is skipped. The project row is locked until the change request is stored, so two people creating one at the same moment get different numbers.
- **What people see:** numbers of new change requests are longer than before and start with the project's code instead of its name. Existing numbers do not change; no data is rewritten and there is no migration.
- **Who gains or loses something:** nobody; no permission changes.

Evidence: new test `UatRecovery18lS31ChangeRequestNumberTest` (6 tests, 46 assertions; SQLite and MySQL 8.0.46); all six fail on the old code. On MySQL, 8 processes creating 10 numbers each in one project at the same time gave 80 different numbers and no error; without the lock 7 of the 8 processes failed on a repeated number (a manual check, not part of the test suite).

Unchanged, recorded:
- RFIs and submittals build their numbers from the first three bytes of the project's name in the same way (`RfiController`, `SubmittalController`). RFI numbers must also differ across companies; submittal numbers need not. Not part of the question to the Owner; fixed in S0.32 (Part 30).
- `ChangeRequest::generateCode` (both models) and `App\Services\ChangeRequestService` hold older copies that no route reaches.

Full validation on 2026-12-25, before the commit: Feature 2889 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 793, MySQL parity 9, Dusk 26 of 26; Unit 960 with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures; PHPStan, SSOT lint and deptrac clean. In that run 4 Feature tests of the backup command (`BackupContentsSafetyTest`, `BackupRetentionTest`) failed: they pack the whole `storage` folder, which held about 15,000 leftover files of earlier test runs on this machine; with an empty `storage`, as on CI, all 9 tests of the two classes pass. The run began before the review's corrections (comments, the new test and this text); the Recovery tests on SQLite and MySQL, PHPStan, SSOT lint and deptrac were run again on the approved files, all without a failure.

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (inexact sentences here and in two comments, two untested cases; no fault in the production logic), round 2 `approved`, bound to file hashes. The code and the test are committed as `404970f9b`, identical to the approved files. After the approval this register gained only this result and the validation figures. Pushed on 2026-12-25 on the Owner's typed "Đồng ý đẩy lên" (head `306f2b4d5`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 30 — S0.32: an RFI and a submittal can be created in every project, whatever its name (Owner "Đồng ý sửa", typed in this session on 2026-12-25).** The Owner was asked whether to number RFIs and submittals as change requests since S0.31, leaving the numbers already given as they are.

- **Cause:** as in Part 29, `api/zena/rfis` and `api/zena/submittals` (also behind the web forms) cut the first three bytes of the project's name, which could split a Vietnamese letter. RFI numbers must also differ across all companies, so the first RFI of a second project whose name starts with the same three bytes failed too. Submittal numbers need not differ; two such projects got the same ones.
- **Now:** the project's own code and a running number, for example `PRJ-662-20261225-077E-RFI-0001` and `PRJ-662-20261225-077E-SUB-0001`. Change requests, RFIs and submittals share one class (`App\Support\ProjectRecordNumber`, before `ChangeRequestNumber`) and count apart. The rules of Part 29 hold for all three: after the highest number of that kind the project already has, a number already taken is skipped, and the project row is locked until the record is stored. Change request numbers do not change by this.
- **What people see:** numbers of new RFIs and submittals are longer and start with the project's code. Existing numbers do not change; no data is rewritten and there is no migration.
- **Who gains or loses something:** nobody; no permission changes.

Evidence: new test `UatRecovery18mS32RfiSubmittalNumberTest` (9 tests, 86 assertions; SQLite and MySQL 8.0.46); all nine fail on the old code. On MySQL, 8 processes creating 10 numbers each in one project at the same time gave 80 different numbers and no error, for RFIs and for submittals (a manual check, not part of the test suite).

Unchanged, recorded: of the production role set only the Owner holds `rfi.create` and `submittal.create`; a Project Manager can neither create an RFI nor a submittal.

Full validation on 2026-12-25 and 26, before the commit: Feature 2898 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 802, MySQL parity 9, Dusk 26 of 26; Unit 960 with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures; PHPStan, SSOT lint and deptrac clean. Two parts of that run failed first. SSOT lint refused the new test, which built its address from a variable; the addresses are now written out, and the lint and this test (SQLite and MySQL) were run again without a failure. 7 of the 26 Dusk tests failed because their two halves ran at the same time on one MySQL server, where migration `2025_09_20_132400` (S0.11) took a foreign key of the other database for its own; with a server for each half all 26 passed.

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (the manual check for RFIs could not be repeated with the script kept; no fault in the production code), round 2 `approved` after a repeatable run, round 3 `approved` for the two edits in the test, bound to file hashes. The code and the test are committed as `278324030`, identical to the approved files. After the approval this register gained only this result and the validation figures. Pushed on 2026-12-26 on the Owner's typed "Đồng ý đẩy lên" (`306f2b4d5..6aec5755c`, fast-forward); CI on `6aec5755c` was green (37 of 37 checks).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 31 — S0.33: photos of site diaries, inspections and defects (Owner "Làm phần ảnh", typed in this session on 2026-12-26).** The Owner was offered: whoever may write a diary, carry out an inspection or record a defect may add photos; whoever may open the record sees them. No permission code and no grant is new; the table approved on 2026-12-19 is applied.

| Record | Who adds a photo | Until | Who removes one |
|---|---|---|---|
| Site diary | who may write it | it is submitted (again possible when it is returned) | the same people |
| Inspection | its inspector, the project's manager | it is completed | the person who added it, in the same period |
| Defect (NCR) | its inspector or the project's manager while it is open; its assignee until it is resolved | see left | the person who added it, in the same period |

- **Seeing:** whoever may open the record; anyone else gets the answer for a missing one, also for the file itself. Files are on the private disk (`storage/app/site-photos`, part of the backup), never under a public address.
- **Approval of a diary:** a photo is content. Who adds or removes one counts as a writer and may not approve that diary (S0.18). The page says so.
- **Limits:** JPG, PNG or WEBP, checked on the content; 10 photos at a time, 30 per record, 9 MB each. The browser also stops at 9 MB in one sending; the server takes at most 10 MB per form. The browser makes photos smaller before sending (longest side 1920 pixels), which also removes the location a phone writes into them; if a browser cannot do that, the original is sent and kept as it is.
- **Where:** on the page of the record, and in the forms for a new diary and a new defect.
- New table `site_photos` (expand only). The older free-form lists `qc_inspections.photos` and `ncrs.attachments`, which hold no files, are unchanged.

Evidence: new test `UatRecovery18nS33SitePhotosTest` (14 tests, 634 assertions; SQLite and MySQL 8.0.46). Tried in a browser at desktop and phone width with made-up data: adding photos to a diary, recording a defect with a photo, clearing a choice. The migration was run up, down and up again on MySQL.

Full validation on 2026-12-26, before the commit: Feature 2912 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 816, MySQL parity 9, Dusk 26 of 26; Unit 960 with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures; PHPStan, SSOT lint and deptrac clean. After that run began, small display corrections were made in four page templates and the new test; the diary, inspection and photo tests (SQLite and MySQL), PHPStan and SSOT lint were run again on the approved files, all without a failure.

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (eight small points, among them a refusal that was not shown and repeated queries; no access or data fault), rounds 2 and 3 `approved`, bound to file hashes. The code and the test are committed as `ca4beec4a`, identical to the approved files. After the approval this register gained only this result, the validation figures and the first point below. Pushed on 2026-12-26 on the Owner's typed "Đồng ý đẩy lên" (`6aec5755c..a5c353911`, fast-forward); CI on `a5c353911` was green (37 of 37 checks).

Unchanged, recorded:
- Known, small: when a record is closed while its page is open and the person then sends a file that is not a picture, nothing is stored but no message says why.
- The project baseline API answers 500 on every list, read, compare, create and update call, on SQLite and MySQL; only deleting by id works, and no page uses it. Repair or retire it is still the Owner's decision (BSL-Q1).
- The inspection page shows its creation time in UTC, seven hours behind; photos show the time at the site.
- `scripts/backup-files.sh` now names the photo folder; it still leaves out `storage/app/treasury` (treasury evidence). `backup:run` packs all of `storage/app`.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 32 — S0.34: pages show the system's own times in Vietnamese time (Owner "Làm tiếp việc còn mở", typed in this session on 2026-12-26).** The database keeps UTC, and most pages printed it unchanged: "Duyệt lúc", "Ngày tạo", "Ngày gửi" and the like were seven hours behind, and between midnight and seven in the morning a day behind.

- **Now:** one rule, `App\Support\SiteTime::format()`, prints the moments the system records (created, approved, sent, answered, blocked, decided, published, last used) in the time of Asia/Ho_Chi_Minh: on the pages except the timesheet, in the CSV of RFIs, material requests and defects, in the invitation mails, and as "today" and the approval date in printed contracts, quotes, projects and payment certificates. A test refuses a page or mail that prints such a column directly.
- **Treasury:** the days its reports derive from a recorded moment (an advance's payment day and what is due from it, the settlement day and month in the timeline, the day of a self-approval, a wallet's last activity, a route's day in a fund chain) are now days at the site, in the pages, the CSV and the treasury API alike.
- **Not changed:** the stored data, the timestamps in the API and what a person typed (diary date, appointment, deadline, payment date, working times).
- **Also:** the known point of Part 31 is fixed (a file that is no picture, sent to a record closed meanwhile, now gets its message), and `scripts/backup-files.sh` also names `storage/app/treasury`.

Committed as `17c96e07b`; pushed on 2026-12-26 on the Owner's typed "Đồng ý đẩy lên" (`a5c353911..185cecf5e`, fast-forward). Full validation of these files on 2026-12-26: Feature 2916 (34 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 819 of 819, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed. Unit: 960, with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures.

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (treasury days still in UTC, the wording of this part, the invitation mails, the reach of the scan test); round 2 `approved` the 67 committed files (hash list sha256 `af1e29d37f27a061f06099c7ede9a06b90de149aef9767ce279165fdfd3b87fc`). It noted that the treasury days are guarded by a test of the services, not of the pages.

Unchanged, recorded, for a later change:
- **Timesheet:** the timer stores UTC and a typed working time is stored as typed, in one column. An entry of the timer is therefore shown seven hours early, and an overlap between a timer entry and a typed one is judged wrongly. Pages of the timesheet are unchanged here, because changing only the display would shift the typed entries.
- Rules and default dates that ask for "today" (overdue, latest allowed date, the date filled in on a form) use the UTC day (except site diaries and the two morning reminders), so before seven in the morning they still mean yesterday (fixed in S0.36, Part 34). An appointment or a deadline is compared with the current UTC time.
- An OPPM snapshot stores its own "lập lúc" as text; snapshots made before this change keep the UTC text.
- `PUT api/v1/tasks/{id}` answers 500 when a non-empty list of dependencies is sent, or actual hours without estimated hours. Its only page, `tasks/form.blade.php`, is not reached by any route.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 33 — S0.35: one time in the timesheet (Owner "Đồng ý sửa", typed in this session on 2026-12-26).** The timer stored UTC and a typed entry the time as typed, in the same columns. The timer was therefore shown seven hours early, an overlap between the two was missed or wrongly refused, a timer started before seven in the morning was booked on the day before (on the first of a month: in the month before, which payroll counts), and the automatic stop at 23:59 came at 06:59 the next morning.

- **Now:** `work_date`, `started_at` and `ended_at` of a time entry are the clock at the site, for the timer as for a typed entry (`SiteTime::wallClock()`). Typed entries were already so and keep their meaning. "Today" in the timesheet (the latest allowed date, the date filled in, the current week of timesheet and review, the current month of the report) is the day at the site.
- **Existing entries are not changed.** A closed entry of the timer from before this change still shows seven hours early; one started before seven in the morning is also booked on the day before. Its length in minutes, which reports and payroll use, was right unless the wrong comparison or the early stop had cut it. Such an entry can be told apart: `source` is `timer` and `started_at` lies next to `created_at` (the row may be written shortly after the start was read), not seven hours after it. Correcting them would change stored data and needs the Owner's decision.
- **Exception:** a timer that is running while the new version is installed is stored once in the time at the site, with an audit record, when its person next opens the timesheet or "my work", stops it, starts another or types an entry; otherwise it would gain seven hours. If the version is rolled back, running timers must be stopped first.
- No migration, permission or grant.
- **Tests:** new `UatRecovery18pS35TimesheetSiteTimeTest`. In `TimeEntryTest` and `OperatorMobileLayoutTest` only the frozen clock is now set in the time at the site, which is what their expected times mean; no assertion was changed. `MonthCloseConcurrencyTest` gained a case: on MySQL, two people who type time at once, with no timer running, do not wait for each other.

Committed as `1de0fef36` (records `6d0ccfe31`); pushed fast-forward `185cecf5e..6d0ccfe31` on the Owner's typed "Đồng ý đẩy lên" (2026-12-26). CI on the exact head `6d0ccfe31`: 37 of 37 checks passed. Full validation of these files on 2026-12-26: Feature 2923 (35 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 825 of 825, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; the timesheet tests and `MonthCloseConcurrencyTest` (7 of 7) also passed on MySQL. Unit: 960, with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures.

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (a timer running during the upgrade was shown in two times and compared in UTC; the report's month had no test), round 2 `approved` with a note on a lock between two people, which was then fixed, round 3 `approved` the 10 committed files (hash list sha256 `753bfd87c1abcdf8fe3a18e85538d1b58b7cb86ab8bc013097c7fd33fbd57f3d`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 34 — S0.36: "today" is the day at the site (Owner "Đồng ý sửa", typed in this session on 2026-12-26).** The system took "today" from the UTC clock, so before seven in the morning it was still yesterday: a form filled in yesterday's date, a date of today was refused as "in the future", an item was not yet overdue, and on the first of a month pages opened on the month before.

- **Now** (`SiteTime::today()`, and `SiteTime::dayBounds()` for a moment the system recorded): treasury (dates filled in, latest allowed date, reconciliation, route legs, period lock, ageing, report month), milestones, overdue and due-soon tasks, project delay and OPPM, evidence dates of a price, "from today" rules of projects, RFIs, submittals and tickets, dates written by a change request, a contract payment, a baseline or a template, staff still active, the current month of cash flow, overhead, payroll and P&L, and the date or year inside new codes and quote numbers. "Done today" counts the day at the site.
- **At any hour, not only in the early morning:** the activity feed's day filter left out what was recorded between midnight and seven, and the monthly revenue put a deal won in those hours of the first of a month in the month before. Both follow the site now.
- Stored data is not changed: a date already written stays. No migration, permission or grant.
- **Tests:** new `UatRecovery18qS36SiteDayTest` (8 tests; the first seven all failed on the old code), with a scan that refuses the usual ways to take "today" from the UTC clock outside a list of named files. All Feature, Unit and Integration tests were also run with the clock at 04:00 at the site, and at 06:30 on 1 January 2027. That found 14 existing tests which take their dates from the UTC clock, and one (`ProjectBaselineTest`) which would have failed from 2027-01-01 with or without this change, because its project ends on a fixed 2026-12-31. In these only the input dates, the frozen clock or the day the expected value is built from now follow the site; no check was loosened or removed.

Known and left as it is:

- Many lists compare a deadline with the current moment, so an item counts as overdue already on its last day (from seven in the morning). Tasks, milestones and OPPM count it from the day after. Which of the two is meant is a rule for the Owner.
- An appointment typed with a time is compared with the UTC time.
- `GET api/v1/rbac/audit-log` and the user export compare a date sent to them with the UTC moment. The old mock layout and code no route reaches keep the UTC day; names of exported files keep the UTC time.

Committed as `930c46342` (records `12b2b9be2`); pushed fast-forward `6d0ccfe31..12b2b9be2` on the Owner's typed "Đồng ý đẩy lên" (2026-12-26). CI on the exact head `12b2b9be2`: 36 of 37 checks passed; the security scan failed on new advisories for a library this change does not touch (Part 35). Full validation on 2026-12-26: Feature 2931 (35 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 833 of 833, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed. Unit: 960, with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures. After it only three test files changed (`BusinessKpiServiceTest`, `QuoteModelTest`, `ProjectBaselineTest`); they passed at the present time and at the New Year clock.

`INDEPENDENT_REVIEW` by a separate agent: round 1 `changes_requested` (activity feed and monthly revenue were missed), round 2 `changes_requested` (one existing test would fail on the last evening of a month), round 3 `approved` the 84 committed files (hash list sha256 `8815e9bfd05df116ad60f859d19f3c3c5746a2e2bb1a827d8dcc5829b515bb66`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 35 — S0.37: Carbon and axios upgraded for new advisories (Owner "Đồng ý nâng", typed in this session on 2026-12-26).** The security scan of CI failed on `12b2b9be2` because of two Carbon advisories published that day. They were reported to the Owner before any change.

- `nesbot/carbon` 3.15.2 → 3.17.0: GHSA-5cvh-686p-h46c (medium) and GHSA-3hfg-7jjg-93f8 (low), long date strings that cost much CPU time. By its own text the first concerns 3.16.1, so 3.15.2 was probably never exposed to it. 3.17.0 also fixes GHSA-wmq3-qcp5-6wrg (medium, unserialize of a period), to which no direct exposure was found.
- `axios` 1.21.0 → 1.23.0: GHSA-26pv-57r2-4g6r (moderate; it does not fail CI). The application sets no `baseURL`.
- Lock files only; `proxy-from-env` is no longer needed. `composer audit` and `npm audit` report nothing.
- **For a release:** the front end must be built again (`npm ci`, `npm run build`), or browsers keep the old axios. `Dockerfile.prod` does both.

Committed as `5d10483fe` (records `a69196ac9`); pushed fast-forward `12b2b9be2..a69196ac9` on the Owner's typed "Đồng ý đẩy lên". CI on the exact head `a69196ac9`: 37 of 37 checks passed. Full validation on 2026-12-26: Feature 2931 (35 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 833 of 833, MySQL parity 9, Dusk 26 of 26 (run again on a front end built with the new axios), performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed. Unit: 960, with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures.

`INDEPENDENT_REVIEW` by a separate agent: `approved` (hash list sha256 `07c275d63b40cb43f1cfb8f6145b2d7a3c504d2dd8d60b77a83dee072d4505ed`). It read the source changes of both libraries and compared the date results of the old and the new Carbon: identical. Carbon 3.17.0 was only hours old at that time.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 36 — S0.38: overdue from the day after the deadline, everywhere (Owner "Đồng ý sửa", typed in this session on 2026-12-27).** Tasks, milestones and OPPM counted an item as overdue from the day after its deadline; many other lists compared the deadline with the clock, so it was overdue on the day itself. The Owner chose the first rule for all.

- One rule, `SiteTime::isPastDue()`, by the day at the site (Part 34): RFIs, submittals, inspections, material requests, support tickets, contract instalments, the debt report and its age groups, the customer portal, work steps, the CAPA escalation, project and task counts of the dashboards. "Due soon" and "on schedule" now include the day itself.
- A deadline with a typed hour is also overdue from the day after.
- Several dashboard counts of overdue tasks read `tasks.due_date`, which does not exist; they now use `end_date` and show real numbers.
- An instalment without a due date is not overdue any more; the portal shows "—" for it instead of today's date.
- Stored data, permissions and existing tests do not change. A new test covers the rule and scans the code for a deadline compared with the clock.

Recorded for later, not changed: some dashboard counts still include cancelled tasks; the browser filters "due in 7/30/90 days" and "due today" of old pages use the UTC clock; the end of a contract's term (`ContractResource`) counts its last day as expired; code without a route: automatic ticket deadlines (`SupportTicketController::calculateDueDate`), the on-time rate (`Web/AnalyticsController`), and repository statistics that add all filters to one query.

Committed as `8a9061b09` and pushed on 2026-12-27 on the Owner's typed "Đồng ý đẩy lên" (`a69196ac9..f7802b8a8`); CI on `f7802b8a8`: 37 of 37. Full validation on 2026-12-27: Feature 2937 (35 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 839 of 839, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed. Unit: 960, with only the 5 known local `EvidenceFreshnessLiveCheckTest` failures. The same result with the clock at 04:00 at the site.

`INDEPENDENT_REVIEW` by a separate agent: `approved` (hash list sha256 `5f336c130aaefd440455fb0eb46d7055ecc967db10471e3556f6285894d1b247`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 37 — S0.39: the remaining errors a user can meet (Owner "Đồng ý sửa", typed in this session on 2026-12-27).**

- **Changing a task** (`PUT api/v1/tasks/{task}`) answered 500 when dependencies were sent, or actual hours without estimated hours. Both work. The dependencies were also dropped without a word, on creating a task too; they are now saved. A loop is refused. A task the user may not see is never told from a missing one; the price is that a loop passing through a hidden task is not reported.
- **The notification rules** of a project, and the list of rules, answered 500. Each user gets only the user's own rules.
- **The activity feed of a project** and its statistics answered 500, and the code behind them returned invented activities. They now return the recorded events, only of a project the user may see. Without `event-record.view` they stop at the 8 newest events, as the overview page does. The other `api/realtime/*` addresses stay broken on purpose: `sendCustomNotification`, for one, checks neither a permission nor the recipient.
- **Two-factor sign-in** does not exist. The button "Enable 2FA" was removed; it stood on a page no route opens, so no user met it (the earlier statement to the Owner was corrected). The welcome e-mail no longer advises to turn it on.
- **Cancelled work** is no longer counted as overdue or due soon in the dashboards, statistics and lists. "Due in 7/30/90 days" and "due today" of the old pages use the day at the site.
- **`GET api/dashboard/stats`** always failed on MySQL: it read `users.last_activity_at`, which does not exist. SQLite hides this kind of error. It now reads the user's sessions.
- Permissions, roles, migrations, stored data and existing tests do not change. With only the standard roles, a Project Manager and a Project Member still get 403 on the notification rules and the activity feed.

All 348 readable addresses without an id of their own were opened as the Owner, on SQLite and on MySQL. No page failed. Recorded for later, not changed: about 55 old API addresses answer 500 on both (among them `api/auth/security/*`, `api/performance/*`, `api/integrations/*`, `api/analytics/*`, `api/v1/work-template/*` metadata and search, `api/v1/compensation/*`, `api/zena/designer/*`, `api/zena/pm/risks` and `weekly-report`, `api/drawings`); three more fail only on MySQL because of a missing column (`api/v1/dashboard/role-based/projects`, `api/zena/site-engineer/dashboard` and `/tasks`), and so would `CalculationService`, which nothing calls. Also: creating a task accepts the same dependency twice; a very long list of dependencies is slow to refuse; `security/index` and `admin/settings` still mention two-factor sign-in.

The 5 local `EvidenceFreshnessLiveCheckTest` failures of earlier parts are gone: two broken PHP extensions of this Mac were switched off with the Owner's OK. They were never a fault of the repository.

Committed as `16de5e7f5` and pushed on 2026-12-27 on the Owner's typed "Đồng ý đẩy lên" (`f7802b8a8..879c3f03a`); CI on `879c3f03a`: 37 of 37. Full validation on 2026-12-27: Feature 2948 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 850 of 850, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; composer audit and npm audit report nothing.

`INDEPENDENT_REVIEW` by a separate agent: first `changes requested` (a hidden task could be told from a missing one, the feed went further back than the overview, one test proved nothing), then `approved` after the corrections (hash list sha256 `078488283b74feaff5487b49098353a989d48a508a0fd899aed72b0da1a4a180`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 38 — S0.40: the client portal shows only design work that was sent (Owner "Chỉ mục đã gửi" and "Vẫn cho thấy", typed in the coordinating session on 2026-12-27).**

- **Never sent:** the portal listed every design item of the client's projects, drafts included, with its internal status. A client now sees an item only once it was sent. One never sent answers exactly like a missing one, on opening, approving and asking for changes. Its documents are hidden too.
- **Sent back for changes:** the item stays visible as "Đang chỉnh sửa" while the team reworks it, whatever the internal step. Documents added, changed or approved since the client's request are hidden until the item is sent again. A document the client saw before is hidden as well once the team touches it.
- The dashboard shows the status in Vietnamese instead of the internal code. The client's latest request reads "Đang xử lý" until the item is sent again.
- Staff pages, permissions, migrations and stored data do not change. The setup of one existing test changed, not its assertions: it approved a draft never sent, which a client can no longer open; it now uses a draft that was sent before.

Recorded for later, not changed: the item's name and due date are live, so an edit during the rework is visible at once; a document saved in the same second as the client's request is shown; one more query runs for each document that has an earlier version; the page of a finished item still says the team is working on it.

Committed as `16c538972` and pushed on 2026-12-27 on the Owner's typed "Đồng ý đẩy lên" (`f7802b8a8..879c3f03a`); CI on `879c3f03a`: 37 of 37. Full validation on 2026-12-27: Feature 2951 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 853 of 853, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; composer audit and npm audit report nothing.

`INDEPENDENT_REVIEW` by a separate agent: `approved` with small findings. Three were fixed (the cut-off time could move under some MariaDB settings, emulated and not run on a real MariaDB; the wording of the latest request; no test of a second round), and the new version was `approved` (hash list sha256 `a07acb230afc4f77efb1b4192e0b0ca70e231538f7606cbe2d42a830c3cd19fa`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 39 — S0.41: old API addresses that only fail (Owner "Sửa 6, bỏ còn lại", typed in this session on 2026-12-27).** A survey found 157 of about 1,330 routes that could only fail: a guard, controller function, request type, table or column is missing. No screen that can be opened uses them.

- **Repaired (6):** `api/zena/site-engineer/dashboard` and `/tasks`, `api/v1/dashboard/role-based/projects`, `api/projects/{projectId}/interaction-logs`, `api/v1/notifications/statistics`, `api/v1/notification-rules/available-events`. The site engineer's page no longer returns invented activities and weather, counts every way of being assigned, and drops a project the user has left.
- **Removed (99).** No data and no test was deleted.
- **Kept (52), still failing,** because older tests, mostly security ones, name, call or count them. A new test lists 41 of them and fails when another route points at something missing; the other 11 fail for reasons it cannot see.
- `GET/PUT/DELETE api/users/{id}` answered 500 for a user of another company; it now answers 404, as for a missing one.
- Two existing tests changed. The list of projects was expected to fail on MySQL, with the note to assert its contents once it works: they are asserted now. The check that one realtime address answers 500 became a check of the exact list of realtime addresses.
- Permissions, roles, migrations and stored data do not change.

The survey was wrong once: `GET api/admin/sidebar-configs/default/{role}` works for a company Owner. The review found it and the address stays. The other addresses were then called in the old version with every permission; none did its work. 9 more were put back when the full validation showed that two tests list or count them.

Recorded for later, not changed: notification rules can be saved, but the listener that should act on the offered events is registered nowhere, so they send nothing yet; `interaction_log.read` opens the logs of every project of the company; the project list of the role dashboard includes the total budget; other role dashboard addresses answer 500 for a user without a supported `users.role`; several site-engineer addresses (inspections, RFIs, material requests, daily report) accept any project of the company by id, and the report shows sample safety figures; the task list shows no assignee name for a task assigned only by `assignee_id` or an assignment row; `scripts/test-business-logic-*.sh` still call removed addresses; controller functions without an address remain in the code.

Committed as `e249ada77` and pushed on 2026-12-27 on the Owner's typed "Đồng ý đẩy lên" (`879c3f03a..d0fc7a710`); CI on `d0fc7a710`: 37 of 37. Full validation on 2026-12-27: Feature 2961 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 863 of 863, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; composer audit and npm audit report nothing.

`INDEPENDENT_REVIEW` by a separate agent: first `changes requested` (the working address above, a project shown after leaving it, tasks missed by the count, a false comment), then `approved` after the corrections, and again for the final version (hash list sha256 `ba5c14b9a64e682ed483cc89c699ada12c872c606d9261ae4f5a4551a8456149`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 40 — S0.42: project managers view and create RFIs and submittals (Owner "Cho quản lý dự án tạo", typed in the coordinating session, and "Cho xem và gửi", typed in this session, both on 2026-12-27).** Until now only the company Owner could.

- **Granted to the Project Manager role:** `rfi.view`, `rfi.create`, `submittal.view`, `submittal.create`, `submittal.edit`, `submittal.submit`. No other role gains anything; the Owner keeps its rights.
- **Only in projects the person takes part in.** An RFI, a submittal or a project outside them answers exactly like a missing one: lists, pages, search, the create forms, and linking a document to a submittal.
- **Edit and send only what one created**, also after a rejection. The company Owner may edit and send any. The creator is now recorded in `submittals.created_by`; for an older submittal without it, `submitted_by` counts.
- **Not granted:** approving, rejecting, answering, closing, deleting, assigning. The pages no longer show buttons the user may not use.
- The overview page `/operator` counted and named RFIs and submittals of the whole company; it now shows those of the user's projects.
- An RFI can name only people of the same company. Cancelling and escalating an RFI, which a Project Manager could already do in the whole company, is now limited to the person's projects. Whoever an RFI was escalated to may still resolve it from outside.
- No migration, no change of stored data. Tests: the setup of several existing ones changed (the user takes part in the project). Expectations changed only where the decision changes them: 81 permissions instead of 75 for the role, two more result types in the search, and a submittal of a project one takes no part in is not found.

**For the release step (H0):** `production:rbac` must be run once, otherwise the Project Manager role does not hold the six permissions. It was not run on any real system.

Recorded for later, not changed (the first and the last were done in Part 41): when a project's own PM sends a submittal, nobody gets a notice in the app, because the notice goes to the PM and is skipped for the sender, so the approver is not told; people without `rfi.view` still see the titles of RFIs of their own projects on the overview page; `SubmittalResubmitDirtyStateTest`, a browser test outside the usual CI paths, calls a Dusk function that does not exist (`assertNotDisabled`) and fails; with `assertEnabled` in a temporary copy it passes.

Committed as `5b269568b` and pushed on 2026-12-28 on the Owner's typed "Đồng ý đẩy lên" (`d0fc7a710..8156c3dba`); CI on `8156c3dba`: 37 of 37. Full validation on 2026-12-28: Feature 2976 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 878 of 878, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; composer audit and npm audit report nothing.

`INDEPENDENT_REVIEW` by a separate agent: first `changes requested` (the overview page; also linking a document and resolving an escalation told a hidden record from a missing one), then `approved` after the corrections (hash list sha256 `c3ee23d1148c168acc4a1924ee2d676b9eb8b33537f90673f3649a4119234dd8`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 41 — S0.43: whoever can approve is told when a submittal is sent (Owner "tiếp tục việc còn dở", typed in this session on 2026-12-28, after both items were named as next; local only).** No grant, no new business decision.

- **First send:** only the project's PM was told, who may not approve and is usually the sender. Everybody who can approve and sees the project is now told too: active people of the company, each once, never the sender. The PM is still told when somebody else sends.
- **Sent again after a rejection:** who rejected it is told, as before. If that person can no longer reject, the people who can approve are told instead, except the sender.
- One notice that fails no longer keeps the others from being told. Slack messages do not change.
- `SubmittalResubmitDirtyStateTest` called a Dusk function that does not exist; corrected, and it passes. It is still outside the usual CI paths.
- Permissions, migrations and stored data do not change. The setup of one existing test changed (nobody else can approve), not its assertions.

Recorded for later, not changed: a decision is told to who sent the submittal, so if the Owner sends one that a PM created, the PM is not told of the rejection; if finding the project's PM fails, nobody is told (logged, the submittal is still sent).

**New advisories, reported to the Owner (upgraded in Part 42):** `composer audit` on 2026-12-29 lists five, in packages this part does not touch: `egulias/email-validator` 4.0.5 (two, high; fixed in 4.0.7), `league/commonmark` 2.11.1 (medium; 2.12.0), `predis/predis` 3.8.2 (medium, persistent connections; 3.9.0), `nette/utils` 4.1.6 (low; 4.1.7). The "Security Vulnerability Scan" of the CI fails without the upgrade.

Committed locally as `20b3fa7f8`, not pushed. Full validation finished on 2026-12-29: Feature 2984 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 886 of 886, MySQL parity 9, Dusk 26 of 26 and the submittal browser test, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; npm audit reports nothing.

`INDEPENDENT_REVIEW` by a separate agent: first `changes requested` (an Owner who sent again was told of the own action), then `approved` after the corrections (hash list sha256 `fc98341508dc4496cdb5904f5330694a3a091c3a3f22e1eda5f62152ab414efd`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 42 — S0.44: four PHP libraries upgraded for the five advisories of Part 41 (Owner "Đồng ý nâng", typed in this session on 2026-12-29; local only).** Only `composer.lock` changes: `egulias/email-validator` 4.0.5 to 4.0.7, `league/commonmark` 2.11.1 to 2.12.0, `nette/utils` 4.1.6 to 4.1.7, `predis/predis` 3.8.2 to 3.9.0. No constraint, code, permission, migration or stored data changes. `composer audit` and `npm audit` report nothing.

- The versions were one to three days old. The review read what changed in their source and found nothing suspicious; the locked commits are those of the public releases.
- 115 addresses and 36 texts were compared between the old and the new versions. Ordinary addresses and the app's mail template give the same result. A leading space or tab in an address now passes the e-mail rule; the app trims form input before.
- Not tried: real DNS lookups, real mail sending and a real Redis server.

Recorded here and repaired in Part 43: `POST` `import/users`, `import/projects` and `import/tasks` of the bulk operations API use file readers (`CsvReader`, `XlsxReader`) that do not exist, so they can only fail; no screen was found that calls them. If they are repaired, trim the e-mail column. The survey of Part 39 did not list them, because it looked for missing guards, controller functions, request types, tables and columns. With `REDIS_CLIENT=predis` and `REDIS_PERSISTENT=true` (both off by default), a Redis account without the `ECHO` command opens a new connection every time.

Committed as `7083acb07`; pushed with S0.43 on 2026-12-29 (Owner "Đồng ý đẩy lên", `8156c3dba..796333ef3`). Full validation on 2026-12-29: Feature 2984 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 886 of 886, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed.

`INDEPENDENT_REVIEW` by a separate agent: `approved` (hash list sha256 `472dc46d594201dcf9283da80d2e489f39ae3d806986c917a716dcc7047c15ce`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 43 — S0.45: the import of users, projects and tasks from a file works again (Owner "Sửa thành 1 phần riêng", typed in this session on 2026-12-29).** `POST` `import/users`, `import/projects` and `import/tasks` of the bulk operations API used file readers that do not exist, so every import failed.

- `.xlsx` and `.csv` are read by a small reader of our own (`app/Support/ImportFileReader.php`). The library that fits PHP 8.2 (`openspout` 4.28) has a high advisory without a fix for it (GHSA-84qc-g7hh-cwgg), so no library was added. An old `.xls` file is refused with the advice to save it as `.xlsx`.
- A file is stored whole or not at all. The answer names the row in the file and what is wrong with it, in Vietnamese, without database text or server paths.
- No right is widened: the gate `auth.bulk.manage`, `project.create` for projects, and the O-17 rules for tasks (with `task.assign` for an assignee) stay. The company is the caller's. Imported users get no role.
- A user without a password in the file gets a random unknown one and must use "forgotten password", which needs real e-mail.
- Limits: 50 users, otherwise 1000 rows; 50 columns; 10 MB; 10 seconds of reading for an Excel file. The uploaded file leaves no copy.
- The row number in the errors of the JSON bulk creation is now also right beyond the first 100 rows.

Recorded for later, not changed:
- There is no screen for the import. The import template and the Excel export still need a spreadsheet library that is not installed.
- No file saved by real Excel, LibreOffice or Google Sheets was tried, only files of another program (openpyxl) and hand-made ones: import one real Excel file by hand before people rely on it.
- Three details of the protection against crafted files are right but not held by a test: the guarded read inside a text and inside a cell, and the cut of a number format to 255 characters.
- Copies of uploads from failed imports before this change may still lie in `storage/app/imports` of a server.

Committed as `8ff2d4a65`; pushed on 2026-12-29 (Owner "Đồng ý đẩy lên", `796333ef3..0c109080a`; all 37 GitHub checks of `0c109080a` passed). Full validation on 2026-12-29: Feature 3018 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 920 of 920, MySQL parity 9, Dusk 26 of 26, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in the fifth round (hash list sha256 `2fbef1a966a9f26b6c9b49aec37efe8549589de2d1bd2fd58740882fd2da2bfe`). The first four asked for changes, mostly because small crafted files could exhaust memory or time.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 44 — S0.46: a page to import from a file, and files of real spreadsheet programs tried (Owner "làm tiếp những mục còn lại", typed in this session on 2026-12-29).** Answers the first two points Part 43 recorded for later.

- **Page "Nhập từ tệp"** (`/app/admin/import`, menu Quản trị): download a sample, choose the kind of data and the file. A refused file stores nothing and the page names the rows (the first 50, the rest counted).
- **No right is widened.** The page carries both gates of `/api/auth/bulk/import/*` (`rbac` and `rbac:auth.bulk.manage`), asks for the permission again itself, offers projects only with `project.create` and tasks only with `task.create`, and lists only projects the person may create tasks in (O-17). By default this is the Owner.
- **Samples** for projects, tasks and users are workbooks in `resources/import-templates`: headings only, choices for status and priority, and a guide sheet. No spreadsheet library is needed. The template address of the API still needs one.
- **Shared gate middleware:** denied paths are forgotten only when the whole request got through. Otherwise a page with two gates sends a person refused by the second one round in a circle (see S0.26). Who may open what does not change; the reviewer compared 73 requests before and after.
- **Real files:** projects, tasks and users saved by Microsoft Excel for Mac (made-up data, changed and saved by the Owner), and tasks and users exported by Google Sheets, all came in right: accents, dates, decimals, a leading zero in a phone number. LibreOffice was not tried; it is not installed.

Recorded for later, not changed:
- Importing the same file again makes the tasks again, and projects without a code; the page says so.
- The page takes 9 MB, because PHP allows 10 MB for the whole request.
- The page sends people to Tài khoản to give roles and passwords; that needs `admin.company.manage`, which the Owner has.
- `TodayPerformanceTest` fails when its file is run alone, with and without this change: the first request asks twice whether a table exists. In the whole suite it passes.

Committed as `4b5079378`; pushed on 2026-12-29 (Owner "Đồng ý đẩy lên", `0c109080a..50adde551`; all 37 GitHub checks of `50adde551` passed). Full validation on 2026-12-29: Feature 3032 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 934 of 934, MySQL parity 9, Dusk 27 of 27, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in the third round (hash list sha256 `1ed29adc74c879e5399fa7a2dea7a6663cd35bb50ebe2d9b44023f877d3a0e09`). The first asked for the second gate, the second for the end of the circle.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 45 — S0.47: the money of a construction project is stored as it was typed (Owner "Sửa 3 lỗi", typed in this session on 2026-12-29).** A trial of the construction part with made-up data found three places where figures were lost or stuck.

- **Change requests** keep the cost, days, reason and alternatives of the form, and the comment, cost and days of the approval. Before, they were dropped without a word. What was typed before this change cannot be brought back and must be entered again.
- **Payment certificates:** the quantities can be typed and saved on the page. Before, they never reached the server and every certificate was 0. Unsaved or zero figures are not sent, a certificate of 0 is not approved, and the approver can return one to draft.
- **Advance recovery** follows the quantities and the contract's settings until someone types an amount. A typed amount stays, 0 included; before, the approval replaced a typed 0 with the suggestion.
- **Contracts:** a draft can be put in force, and an instalment marked as received with its date. The mark can be taken back unless the treasury follows that money.
- **Two people at once:** save, send, approve and return lock the contract and the certificate, so an approved certificate cannot be reopened or paid twice.
- **Approved days** are counted once in the baseline. Storing them would otherwise have counted them twice.
- **No right is widened.** The new buttons use permissions that exist (`contract.update`, `contract.payment.update`, `payment_certificate.approve`); by default only the Owner holds them.
- Two migrations add nullable or defaulted columns; no stored row is changed.

Recorded for later, not changed:
- An approval on the web page carries no figures of its own, so applying the request now uses the cost and days asked for. They were 0 before.
- An approved change request does not change the contract's value. That is an Owner decision.
- Settings changed after a certificate was sent do not alter it, and the approver's page does not say that the suggestion moved.
- The payment address of the API can still take back an instalment the treasury follows; the page refuses.
- The trial also found permission questions (for example, a site engineer cannot update an assigned task) and missing notices. They need Owner decisions.

Committed as `5cfc6fc9c`; pushed on 2026-12-30 (Owner "Đồng ý đẩy lên", `50adde551..f583bc220`; all 37 GitHub checks of `f583bc220` passed). Full validation on 2026-12-30: Feature 3049 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 951 of 951, MySQL parity 9, Dusk 27 of 27, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in the third round (hash list sha256 `b60816596a549116f8092038926e8833acc43579f63582d2852ab3fbcfb939d9`). The first asked for the classification of the migration, the locks, the advance recovery after a change of settings and the days counted twice; the second approved with two smaller points, which were fixed.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 46 — S0.48: people of a construction project are told in the app when something waits for them (Owner "Làm tiếp việc còn mở", typed in this session on 2026-12-30).** The trial of Part 45 showed that nobody was told about assigned work, diaries or inspections.

- **New notices:** a task given (to its assignee) or marked as blocked (to the project's manager); a site diary sent (to the manager, or to the Owner when the manager wrote it or cannot approve it), approved or returned with its reason (to its writer); an inspection given or moved to another day (to its inspector); an RFI given (to its assignee) or answered (to who wrote and who asked it).
- **Who is told:** only an active person of the same company who can open the record, never the one who acted. A notice that fails is logged and does not stop the action. In the app only: no e-mail, no Slack.
- **Every notice opens its record.** Notices of defects, submittals, escalated RFIs and change requests led nowhere before, and the one of a new task led to an address for programs. When the person may not open the record, the notice stays without a destination.
- **Instalments:** the payment address of the API now refuses, as the page does, to change the state, amount or date of an instalment the treasury follows, or to delete one that has a treasury route (the point recorded in Part 45).
- **No right is widened.** No migration.

Recorded for later, not changed:
- A site engineer named on an RFI gets no notice, because that role may not open RFIs. This is an Owner decision.
- Assigning through the general task address of the API, a work template or a file import sends no notice. The screens for one task do.
- `POST /api/task-assignments` has always answered 500, because its controller expects the task in the address. No screen uses it.
- Notices of defects keep their English titles, which existing tests fix.
- `DELETE /api/v1/projects/{project}/contracts/{contract}` removes a contract whose instalments the treasury follows and leaves those instalments without a contract (run by the reviewer; older than this change). Refused since Part 47.
- Naming another person on a closed RFI still tells that person to answer it (read, not run).
- An instalment taken back through the API before this change, with its route still open, can be marked as received again on the page only.

Committed as `b1a235662`; pushed on 2026-12-30 (Owner "Đồng ý đẩy lên", `f583bc220..70d86e798`). Full validation on 2026-12-30: Feature 3059 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 961 of 961, MySQL parity 9, Dusk 27 of 27, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in the second round (hash list sha256 `171ef20b95ecadf9df03445fa492b85e6471ac1fc02aeb8cfd9c505c9f1c2bfc`). The first found no defect in the program, but two tests that also passed when a notice had no link or its failure reached the user. They were tightened, and eight deliberate breaks of the code each fail them.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 47 — S0.49: a contract whose instalments have a treasury route is not deleted (Owner "Đồng ý sửa", typed in this session on 2026-12-30; pushed).** Both API addresses for deleting a contract removed it although the treasury followed its money, and left the instalment and its route without a contract. No screen deletes contracts.

- **Refused:** when any instalment of the contract has a treasury route, a cancelled one too, as for deleting the instalment itself (Part 46). Nothing changes then, and the answer says why.
- **At the same moment:** the treasury checks again, under its lock, that the contract still exists before it makes a route.
- **No right is widened.** No migration. Other contracts are deleted as before.

Recorded for later (the first two are closed by Part 48):
- Deleting a contract without a route still leaves its instalments, expenses and bills of quantities behind, and removes its payment certificates, approved ones too. The expenses come first: the treasury's cost settlements refer to them.
- An instalment added at the moment its contract is deleted can still be left behind (read, not run); the treasury makes no route for it.
- Contracts already deleted this way are not repaired.

Committed as `c5d3310c7`; pushed on 2026-12-30 (Owner "Đồng ý đẩy lên", `70d86e798..f670e5649`). Full validation on 2026-12-30: Feature 3063 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 965 of 965, MySQL parity 9, Dusk 27 of 27, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in both rounds (final hash list sha256 `22fe45f7471e6afc0141fdc27c683fbc947d6f7d7d6e428e6c97c8742dca9322`). The first found no defect in the program, but the tests also passed without the locks or with the second check before the lock. A test of the order of the reads was added; it fails for each of those, for the missing locks on MySQL only. It would still accept a lock released too early or an outer transaction that reads first (the reviewer's optional note, not done). Two people at once on two connections was not run.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 48 — S0.50: only a contract nothing was recorded on is deleted (Owner "Đồng ý sửa", typed in this session on 2026-12-30, to the question whether only such a contract may be deleted; pushed).** Deleting a contract without a treasury route removed its payment certificates, approved ones too, and left its instalments, expenses and bills of quantities without a contract.

- **Refused:** when the contract has an instalment, an expense, a payment certificate, a bill of quantities or a material receipt. The answer names what is recorded, and nothing changes. With a certificate or a receipt, which are never deleted, it says to keep the contract; otherwise only what was entered by mistake is to be removed. The Owner was asked about the first four; receipts were added because deleting the contract cut them loose from it.
- **At the same moment:** an instalment, expense, advance or bill of quantities is no longer added to a contract deleted meanwhile, nor by the treasury when it approves an expense that was to record a new cost on it.
- **No right is widened.** No migration. The Part 47 test that let a contract with instalments go was changed to this decision.
- **Consequence:** a contract made from an accepted quote has a bill of quantities from the start, so it goes only after that was removed, for one entered by mistake.

Recorded for later, not changed (found by the reviewer, older than this change):
- `DELETE /api/zena/boqs/{id}` removes a bill of quantities together with the lines of its certificates, an approved one too (run by the reviewer). Closed by Part 49.
- Deleting an expense the treasury already settled from the contract page ends in an error page; the expense stays (run by the reviewer). Closed by Part 49.
- A bill of quantities whose last line was removed on the contract page still keeps the contract; only the API removes it.
- A treasury expense still waiting for approval does not keep the contract of its new cost; approval is then refused with the reason.
- Contracts already deleted the old way are not repaired.

Committed as `0cb0d2222`; pushed on 2026-12-30 (Owner "Đồng ý đẩy lên", `f670e5649..7cf3eb1d1`). Full validation on 2026-12-30: Feature 3080 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 982 of 982, MySQL parity 9, Dusk 27 of 27, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing. Two people at once on two connections was not run; the tests hold the order of the locks.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in both rounds (final hash list sha256 `c0c9a6d71ce0893959dafd15ec81d21433c5882f959d70c26cf5cc1b33b1e1e3`). The first asked for two changes, both made: the answer had advised removing records even when a certificate keeps the contract anyway, and approving a treasury expense could wait in a circle with approving a certificate of the same contract.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 49 — S0.51: quantities and costs in use are not deleted (Owner "Đồng ý sửa", typed in this session on 2026-12-30, to the question whether to fix these two; pushed).**

- **Bill of quantities:** the API deleted a bill, or one line of it, together with the lines of the certificates that used it, approved ones too. Both now refuse and say what uses it. A quantity named in a treasury expense ended in an error; it is refused with a reason too, on the contract page as well.
- **Expense:** deleting one that a treasury payment refers to, from the contract page, ended in an error page. The page now says why it stays.
- **On the contract page,** a line used in a certificate that is not approved yet used to give an error page (422); it is now a message on the page.
- **No right is widened.** No migration. What nobody uses is deleted as before.

Recorded for later, not changed (found by the reviewer, older than this change):
- **`DELETE /api/v1/projects/{project}` really deletes the project, and with it its bills of quantities and the lines of approved certificates; its contracts stay without a project** (run by the reviewer). It refuses only when the project has tasks or components. `DELETE /api/zena/projects/{id}` only hides the project. Closed by Part 50.
- The API can still add or change a line, or delete an unused one, after a certificate of the contract was approved; the contract page locks the bill then.
- A cost named only in a treasury expense not approved yet can be deleted; approval is then refused, with a reason about the amount.

Committed as `610a78c63`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `7cf3eb1d1..31a0bb3e3`). Full validation on 2026-12-30: Feature 3089 (35 skipped), Unit 960 (27 skipped, no failure), Integration 31, API 825, Recovery on MySQL 8.0.46 991 of 991, MySQL parity 9, Dusk 27 of 27, performance, route hygiene, PHPStan, SSOT lint, deptrac and composer validate passed; `composer audit` and `npm audit` report nothing. Two people at once on two connections was not run; the tests hold the order of the locks.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in both rounds (final hash list sha256 `1d063461d3fe72f511182e88f35f3c88b01d1760116c4482981daf19b815e650`). After the first, the tests were extended to a second bill and contract, and the wording to costs settled through an advance.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 50 — S0.52: deleting a project hides it at the old address too (Owner "Đồng ý sửa", typed in this session on 2026-12-31, to the question whether the old address may only hide a project; pushed).** `DELETE /api/v1/projects/{project}` removed the row, and the database removed the bills of quantities and the lines of approved certificates with it. It now hides the project, by the same code as `DELETE /api/zena/projects/{id}`; its records stay.

- **Four kinds of new record are refused on a hidden project** (found in review; the kinds still possible are listed below): four addresses checked only that the project's row exists, so a task (`/api/v1/tasks`, even by someone who may not add one to the live project), a bill of quantities, a material request or a material receipt could still be recorded on a hidden project, and a bill of quantities moved to it. They now refuse it like a missing project. This was already so for a project hidden at the other address.
- **A contract made from a won opportunity** whose project is hidden goes to a new project, as it did when the row was removed, and not to the hidden one. The opportunity then points to the new project, so the client portal no longer shows the hidden project's records; restoring the hidden project later does not bring that link back.
- **Unchanged:** who may delete, the old address's refusal of a project with tasks or components (`/api/zena` has no such refusal), and the answers. No migration.
- **Two older tests** expected the row to be gone; they now expect it to be hidden (this decision).
- **Consequence:** a hidden project keeps its code and, at `POST /api/v1/projects`, its name, so a new project cannot take them. This was already so at the other address.

Recorded for later, not changed (older than this change):
- The log of creating, changing and deleting projects (`App\Services\AuditService`) names columns that `interaction_logs` does not have, so nothing is written and only a warning reaches the server log. Who deleted a project is therefore not recorded, at either address. Closed for projects by Part 54. Other users of that service are likely affected (read, not run).
- The console command `mock:clean` still removes projects for good, in every company, when the name or description contains words like "test" (also inside "Latest"). It needs access to the server's console; do not run it on real data.
- What already exists under a hidden project can still be opened, changed and added to by its own address: contracts (instalments, certificates, expenses, BOQ lines), bills of quantities and material receipts; as before for contracts, new for the other two when the project was deleted at the old address. After a deletion at `/api/zena`, which does not refuse a project with tasks, a timer can also still be started on its tasks.
- `POST /api/v1/notification-rules` and `/operator/knowledge` accept the id of a hidden project, and by reading also of another company's project: neither checks the company. Closed by Part 52.
- `POST /api/zena/crm/opportunities/{id}/convert` still answers "already converted" when the project is hidden; creating the contract works.
- Uploading a document to a design item of a hidden project answers with error 500 and writes nothing.
- `Src\CoreProject\Models\Project` has no soft deletes: two methods that no address reaches (`Web\ProjectController::destroy`, `Src\CoreProject\Services\ProjectService::deleteProject`) would still remove a project for good, and code that looks a project up through this model also finds hidden ones.

Validation on 2026-12-31, all parts passed: Feature 3101 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 1003 of 1003, browser 27 of 27; PHPStan, SSOT and deptrac clean. Two people acting at once was not exercised.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in all three rounds (final hash list sha256 `8133aac3eae8708da38016af63c04b6cea48193f83c9fa4dbba2f47fceb8e71f`). The refusals on a hidden project and the change to contracts from opportunities come from its findings.

Committed as `26bdcf574`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `31a0bb3e3..09c6df3af`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 51 — S0.53: `ws` 8.23.1 → 8.23.4 (Owner "Đồng ý nâng", typed in this session on 2026-12-31; pushed).** Clears four new advisories of high severity (denial of service): GHSA-rx28-c24h-x234, GHSA-w7p6-25gg-jppr, GHSA-8862-65x6-997w, GHSA-25qv-j4h4-x525. Only the `overrides` entry in `package.json` and one lock entry change.

- **Effect on the app:** none seen. `ws` comes in through laravel-echo and socket.io-client, whose browser build uses the browser's own WebSocket. The built interface is byte for byte the same before and after.
- **Checked on 2026-12-31:** clean install, build, `npm audit` 0 findings, `composer audit` 0 findings. No PHP file changed and no PHP test reads the package files, so the full validation of Part 50 was not repeated.

Recorded for later, not changed (found by the reviewer, older than this change): vite 8.3.7 and playwright-core 1.58.2 carry their own older copies of `ws` inside, which `npm audit` cannot see. They are development and test tools and are not in the built interface. The likeliest exposure is `npm run dev`, which listens on every network address of the machine.

`INDEPENDENT_REVIEW` by a separate agent: `approved` (`package.json` sha256 `67c900a05b4b5d67fbadcfb5206925117e89de31b38c3354cadbdab958d2af15`, `package-lock.json` `a78f670e51d6d760d6ec2dfe0954766efb1e9f31cc29a3df795084673efa1726`).

Committed as `3724c26c7`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `31a0bb3e3..09c6df3af`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 52 — S0.54: a knowledge article and a notification rule take only a project of the user's own company (Owner "Ranh giới công ty", 2026-12-31, typed in the coordinating session and relayed from there, not typed in this session; pushed).** Closes a point of Part 50.

- **What was confirmed by running it:** creating and editing an article (`/operator/knowledge`) and creating a rule (`POST /api/v1/notification-rules`) accepted the id of another company's project, or of a hidden one. A missing id gave a server error for an article.
- **Impact:** the id could be attached, and the answer told whether an id exists. No page or answer that was tried showed anything of the other company's project, and a rule for it delivered no notification.
- **Now:** such a project is refused exactly like one that does not exist. An article that already names a project of its own company keeps it when that project is hidden later, so its text can still be edited.
- **Also at the rule address:** the optional `user_id` told whether a person of another company exists; it is now limited to the company. The value was and is ignored.
- **The address that changes a rule** only matches digits while ids contain letters, so it reaches no stored rule. It has the same check now; the address itself was not repaired.
- **No right is widened.** No migration, no change to stored data.

Recorded for later, not changed. The reviewer called about 550 writing addresses with own, foreign, hidden and missing project ids; none that was reached attached another company's project or showed its name. Not reached, among others: treasury, payroll, CRM and time-entry records, spreadsheet imports, and creating a baseline (own project: error 500 on SQLite). Found:
- `POST /app/documents` stores a document in a hidden project of the user's own company. Closed by Part 53.
- `POST /api/zena/notifications` accepts the user id of another company, stores the notification under the sender's company, and so tells whether that person exists. The person did not see it at the two addresses tried. Closed by Part 53.
- The four addresses that create a document through `SimpleDocumentController`, and `role-based/switch-project`, answer 404 for another company's project and 422 for a missing one: they tell whether it exists, and store nothing. Closed by Part 53.
- A few addresses answer differently for a hidden project of the own company than for a missing one, and store nothing: bulk creation and import of tasks, two that apply a template, and the design item description suggestion. The last three are closed by Part 53.
- Both repaired addresses still accept a project of the own company that the user takes no part in (read).

Validation on 2026-12-31, all parts passed: Feature 3117 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 1019 of 1019, browser 27 of 27; PHPStan, SSOT and deptrac clean; `composer audit` and `npm audit` 0 findings. The article form was not tried in a real browser.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in both rounds (final hash list sha256 `a006b19a74e469c5ad16de1833dd0690dfd9abd73e7e586c1d9732c1135b1723`).

Committed as `9d3cf7df5`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `09c6df3af..c0dc69a4d`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 53 — S0.55: documents, notifications, work steps and assignments take only ids of the user's own company (Owner "Làm tiếp việc còn mở", typed in this session on 2026-12-31; pushed).** Closes four points of Part 52.

- **Stored before, refused now:** a document in a hidden project (`POST /app/documents`); a notification for a person of another company (`POST /api/zena/notifications`); a work step given to such a person, and a step approval naming one as the requester (`/api/zena/work-instances/{id}/steps/{stepId}` and its `approve`). The last two were found while doing this package; the page for work steps already had the check.
- **A hidden project** is also refused like a missing one when a template is applied (`/api/work-templates/{templateId}/apply`, `/api/templates/{id}/apply`) and when a design item description is suggested.
- **A list sent in place of a person** at the three addresses above that store one gave a server error; it is now refused with 422.
- **Told whether an id exists, no longer:** the four addresses that create a document through `SimpleDocumentController`; the role-based dashboard addresses that take a project; escalating an RFI; the two addresses that assign a task. A project or person of another company is answered exactly like one that does not exist.
- **Changed answers:** another company's or a hidden project when creating a document through the API is now 422 (was 404). On the dashboard, a well-formed id of a missing project now gets the answer of a project out of reach (it was 422); an id that is not well formed is still 422.
- **No right is widened.** No migration, no change to stored data, no assertion of an existing test changed. Notifications, steps or approvals stored earlier with a person of another company were not looked for.

Recorded for later, not changed:
- Two tests of the `performance` group (`SystemIntegrationTest`: full system workflow, error recovery) fail with 403 when switching project. They fail the same way without this change. That file is not in the usual validation, because the group is excluded there.
- Bulk creation and import of tasks still answer differently for a hidden project of the own company than for a missing one (Part 52).
- A deleted user of the own company can still be named in a notification, a work step or an approval.
- `POST /api/widgets` tells whether another company's dashboard exists (403 against 422).
- A user's own alert that is tied to a project out of reach is still shown to that user.
- Inside one company: switching to a project the user takes no part in answers 403, a missing one 404; the description suggestion accepts such a project.

Validation on 2026-12-31: all parts passed: Feature 3129 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 1031 of 1031, browser 27 of 27; PHPStan, SSOT and deptrac clean; `composer audit` and `npm audit` 0 findings. No page was tried by hand in a real browser.

`INDEPENDENT_REVIEW` by a separate agent: `approved` in both rounds (final hash list sha256 `70d0b0295c4c6e2c4837cc7c33567992bc959cbc144cd18af2ebc0dda3ccdee8`). The template, suggestion and list points come from its findings.

Committed as `577270741`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `c0dc69a4d..75c95ffef`).

CI of `75c95ffef`: 33 checks passed, 3 failed (Feature Tests, UAT Recovery suite on MySQL 8, test), 1 skipped (Test Coverage Report). One case failed in all three, reported by the coordinating session from the logs and reproduced here: `UatRecovery18zhS55OtherCompanyIdsTest`, creating a document at `/api/documents`. CI starts the application with `APP_DEBUG=true`; `routes/debug_api.php` then replaces that address by a stub, so the case tested the stub. The test was wrong, not the repair. Corrected with Part 54.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 54 — S0.56: who created, changed or deleted a project is recorded (Owner "Đồng ý sửa", typed in this session on 2026-12-31; pushed on 2026-12-31).** Closes one point of Part 50.

- **Cause:** the project log named columns that its table does not have, so every write failed and left only a warning on the server.
- **Now:** creating, changing and deleting a project each leave a row in `audit_logs`: who, when, from which address, and the old and new value of what changed. This covers the API, the project pages, the old `/projects` addresses, a project made from an opportunity or a contract, bulk creation, import and bulk change, a status change with its reason, and an approved change request that moves the budget or the end date.
- **Change in behaviour:** the change and its row are stored together. If the row cannot be written, the change is refused; before, it was kept and the failure ignored. The change of a project manager already worked this way.
- **Not recorded:** progress and cost that the system works out by itself. Changes made before this package cannot be recovered.
- **No screen shows these rows yet.** Who may see them is an Owner decision.
- **Test of S0.55 corrected:** it now registers the real addresses first and checks that it reaches them (see the CI note in Part 53). No case and no assertion was removed. The local full validation now runs most parts with `APP_DEBUG=true` like CI; the recovery tests on SQLite and one API run stay with it off, like production.
- **No right is widened.** No migration, no change to stored data, no assertion of an existing test weakened.

Recorded for later, not changed:
- The same broken log service is still used for tasks (`TaskService` and the listeners `LogTaskAudit`, `UpdateProjectProgress`, `SendTaskNotification`; read, not run). Closed for the task log by Part 55, which does not use that service.
- `POST /api/v1/projects` answers 500 when no project code is sent, and calls a function that does not exist when a template is named (the second read, not run).
- Two approvals of change requests of one project at the same moment could record an outdated old budget (read, not run).

Validation on 2026-12-31: all parts passed: Feature 3151 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 1053 of 1053, browser 27 of 27; PHPStan, SSOT and deptrac clean; `composer audit` and `npm audit` 0 findings. No page was tried by hand in a real browser.

`INDEPENDENT_REVIEW` by a separate agent: changes requested twice, then `approved` in round 3 (hash list sha256 `b8d0735ebe6479e3719d97fbc2046a2ff6d387968948133ded32d01c51fe8688`). The old `/projects` addresses, `POST /api/v1/projects` and texts that look like numbers come from its findings.

Committed as `c9229cd3c`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `75c95ffef..9e091467c`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 55 — S0.57: who changed or deleted a task is recorded (Owner "Đồng ý sửa", typed in this session on 2026-12-31; pushed on 2026-12-31).** Closes one point of Part 54.

- **Before:** creating a task and choosing its person on the task page were recorded. Every other change, and deletion, was not.
- **Now:** each change or deletion made by a person leaves a row in `audit_logs`: who, when, from which address, and the old and new value of what changed. This covers the API (`/api/zena`, `/api/tasks`, `/api/v1`), the task pages (edit, block, unblock), the schedule page, the bulk status change, the people a task is given to with their share, the tasks it waits for, and the tasks of a project made from a template (edit, progress).
- **Deleting a task that others wait for** also ends their waiting. The row of the deleted task names those tasks; they get no row of their own, so to see why a task stopped waiting, look for it under `needed_by` in the `task.deleted` rows.
- **Change in behaviour:** the change and its row are stored together. If the row cannot be written, the change is refused.
- **Not recorded:** changes the system makes by itself. Changes made before this package cannot be recovered.
- **No screen shows these rows yet.** Who may see them is an Owner decision.
- **No right is widened.** No migration, no change to stored data, no existing test changed.

Recorded for later, not changed (old faults, present before this package):
- `PUT /api/v1/tasks/{id}` with `progress_percent` answers 500 and stores nothing. Closed by Part 56.
- `PUT /api/zena/tasks/{id}` with a non-empty `dependencies` list answers 500: it calls a function that does not exist (found by the reviewer). Closed by Part 56.
- Switching a template task on or off (`toggle-conditional`) always answers 500. Its log is written in the code but no test can reach it.
- The bulk status change reads tasks from a copy kept for five minutes, so setting back an earlier status may do nothing although success is reported (read, not run). Reproduced and closed by Part 56.
- `POST /api/work-templates` answers 500, and `POST /api/work-templates/{id}/apply` could not create a task in our probes.
- The code that updates existing tasks from a template (`partial_sync`) has no caller; it has no log.
- `LogTaskAudit` and the old log calls in `TaskService` are dead code.
- The bulk status change leaves a second, older row (`bulk_task_status_update`) without a company.
- The row does not keep the hours of an assignment, and a task already marked as deleted in the database would be removed without a row; no working address was found that sets either.

Tests: `UatRecovery18zjS57TaskLogTest`, 49 cases, on SQLite and MySQL.

Validation on 2026-12-31: all parts passed: Feature 3200 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 1102 of 1102, browser 27 of 27; PHPStan, SSOT and deptrac clean; `composer audit` and `npm audit` 0 findings. No page was tried by hand in a real browser, and two people changing one task at the same moment was not run.

`INDEPENDENT_REVIEW` by a separate agent: changes requested once (deleting a task another one waits for did not record the lost link), then `approved` in round 2 (hash list sha256 `1bd91d05971aab3160ce7db0ffaba68c389ec0135b974d6a07d227fdb2cf7e8e`).

Committed as `1b523626f`; pushed on 2026-12-31 (Owner "Đồng ý đẩy lên", `9e091467c..80c66c129`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 56 — S0.58: three faults that lost an edit of a task (Owner "Đồng ý sửa", typed in this session on 2026-12-31; pushed on 2027-01-01).** Closes three points of Part 55.

- **Progress at `/api/v1/tasks/{id}`:** the edit answered 500 and stored nothing, because the internal event was built from a column that does not exist. The progress is now stored, with its log row, also when a form sends it as text. A cancelled task that stands at 100% stays cancelled; the old code would have marked it completed.
- **The tasks a task waits for, at `/api/zena/tasks/{id}` and `/api/tasks/{id}`:** a list answered 500. It is now stored in both places the application reads it from. An empty list ends the waiting in both; before, it was removed in one only. A task that waits for itself, directly or through others, is refused.
- **Hidden tasks:** a link to a task the user may not see stays and is not named. A loop that passes through such a task is not reported, as decided for the v1 edit in S0.39.
- **Bulk status change:** it worked on a copy of the tasks kept for five minutes. A change back to an earlier status then did nothing although success was reported, and the check of who may change the task used the earlier person. It now reads what is stored.
- **No right is widened.** No migration, no change to stored data, no existing test changed.

Recorded for later, not changed:
- Creating a task at `/api/zena/tasks` stores its links without the company, so the address that removes one link does not find them (read, not run). Reproduced and closed by Part 57. Editing the list at the general address repairs the links of that task.
- The v1 edit stores the list in one place only (`dependencies_json`), and the address that adds or removes one link only in the other. The second half is closed by Part 57.
- The address that adds one link also refuses some that make no loop (read, not run).
- `GET /api/zena/tasks/{id}`, and an edit that does not send the list, answer with the raw `dependencies_json`, which can contain the id (not the name) of a task the user may not see (reproduced by the reviewer; not caused by this package). Closed by Part 57.
- The progress of a template task (`…/tasks/{id}/progress`) probably fails when it is sent as text, for the same reason (read, not run).
- Two edits at the same moment could together make a loop: the check runs before the lock (read, not run).
- `updateProgress` of `App\Models\Task` has the same fault, but nothing calls it.

Tests: `UatRecovery18zkS58TaskEditTest`, 11 cases, on SQLite and MySQL; each fails on the old code.

Validation on 2027-01-01: all parts passed: Feature 3211 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 8.0.46 1113 of 1113, browser 27 of 27; PHPStan, SSOT and deptrac clean; `composer audit` and `npm audit` 0 findings. No page was tried by hand in a real browser, and two people changing one task at the same moment was not run.

`INDEPENDENT_REVIEW` by a separate agent: changes requested once, then `approved` in round 2 (hash list sha256 `cdf532cf8836e8f476b6b3fc233000041c01e83500d2fc6870914d64d5b02da0`). The progress sent as text, the cancelled task at 100% and a stronger test for the hidden loop come from its findings.

Committed as `55383226d`; pushed on 2027-01-01 (Owner "Đồng ý đẩy lên", `80c66c129..65047c226`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 57 — S0.59: the tasks a task waits for, two faults (Owner "Đồng ý sửa", typed in this session on 2027-01-01; pushed on 2027-01-01).** Closes three points of Part 56.

- **The id of a hidden task was given:** a task carries the ids of the tasks it waits for, and every answer with the task gave all of them. A test that calls every read address found 19 such addresses, lists of projects and assignments included. Only the id was given, never the name.
- **Now:** whatever returns a task, the signed-in user gets only the ids of tasks that user may see. This is done at one place for both task models, so a new address is covered too. What is stored does not change.
- **Saving a task back:** the list a user sends is stored together with the hidden tasks it waits for now, at both general edits. The user was not shown them, so sending the list back does not end that waiting.
- **A link made together with its task could not be removed:** it was stored without the company. The same cause made adding it again answer 500 and hid loops through it. New links are stored with the company, and the links stored earlier are now found as well, without changing them.
- **Adding or removing one link** now changes both places the application reads the list from. A link present in only one of them can be removed.
- **No right is widened.** No migration, no change to stored data by itself, no existing test changed.

Recorded for later, not changed:
- The v1 edit still stores the list in one place only.
- The same kind of answer gives the id of a hidden parent task (`parent_id`) to a person who is only assigned to the child task (reproduced by the reviewer). Closed by Part 58.
- The JSON task export writes the ids of hidden tasks of the same project to its file; no address serves that file today (found by the reviewer).
- `getDependencyDepth` has no guard against a loop; nothing calls it.
- `TodayPerformanceTest` fails when it runs alone and passes within the suite: the first page of a run makes two more queries, which look for tables. The same before this package.
- The address that adds one link refuses some that make no loop, and its refusal can tell that a loop passes through a hidden task (read, not run).

Tests: `UatRecovery18zlS59DependencyIdsTest`, 30 cases, on SQLite and MySQL; 29 fail on the old code. The last one checks that long lists need no more queries than before.

Validation on 2027-01-01: all parts pass: Feature 3241 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 1143 of 1143, browser 27 of 27; PHPStan, SSOT lint and deptrac clean; `composer audit` and `npm audit` report 0. No page was tried by hand in a real browser, and two people changing one task at the same moment was not run.

`INDEPENDENT_REVIEW` by a separate agent: round 1 asked for changes: a user who was no longer shown a hidden task and sent the list back removed that waiting without notice. Fixed, with a test at both addresses. Round 2 approved, bound to the file hashes with sha256 `92f4bff9…`.

Committed as `78bbfdac3`; pushed on 2027-01-01 (Owner "Đồng ý đẩy lên", `65047c226..8ff6cd10b`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 58 — S0.60: the parent of a task (Owner "Đồng ý sửa", typed in this session after the push of Part 57; pushed on 2027-01-02).** Closes one point of Part 57.

- **The id of a hidden parent was given:** every answer with a task gave the id of its parent task, also to a person who may not see the parent. The test that calls every read address found 13 such addresses. Only the id was given, never the name.
- **Now:** a parent the signed-in user may not see reads as none, at the same one place as Part 57. A parent the user may see stays.
- **Nothing is lost:** neither task model accepts a parent from a request, so a task sent back as it was shown stays in its parent.
- **No right is widened.** No migration, no change to stored data, no existing test changed.

Recorded for later, not changed:
- `POST /api/zena/tasks` accepts a valid parent, answers 201 and does not store it (reproduced by the reviewer; the same before this package). No address was found that stores a parent, so only tasks that got one another way have it. If a parent can be stored one day, an edit must keep a hidden one, as Part 57 does for the tasks a task waits for. Closed by Part 59.
- The older log rows of bulk edits and of the v1 edit are made from the answer form of a task, so they miss hidden tasks. The task log (`TaskAudit`) reads the stored row and is complete.

Tests: `UatRecovery18zmS60ParentIdTest`, 16 cases, on SQLite and MySQL; each fails without the change.

Validation on 2027-01-01: all parts pass: Feature 3257 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 1159 of 1159, browser 27 of 27; PHPStan, SSOT lint and deptrac clean; `composer audit` and `npm audit` report 0. No page was tried by hand in a real browser.

`INDEPENDENT_REVIEW` by a separate agent: approved in the first round, bound to the file hashes with sha256 `4b5216db…`; its notes are recorded above.

Committed as `01cee5be1`; pushed on 2027-01-02 (Owner "Đồng ý đẩy lên", `8ff6cd10b..3316610c4`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 59 — S0.61: a task created below another (Owner "Đồng ý sửa", typed in this session on 2027-01-02; pushed on 2027-01-02).** Closes one point of Part 58.

- **The parent was dropped:** creating a task checked the parent, the order and the spent hours that were sent, answered 201 and stored none of them. They are stored now. The answer shows what is stored.
- **A number the database cannot hold** is refused with a reason (order above 2147483647, spent hours above 999999.99).
- **An edit still cannot change a parent.** So a parent that a person is not shown (Part 58) cannot be lost by sending the task back.
- **Deleting a parent keeps the tasks below it.** The database is set to delete them too, without a word. That did no harm while no parent was stored. Now they are first taken out of the deleted task and stay, without a parent. The log of the deletion names them.
- **No right is widened.** No migration, no change to stored data by itself, no existing test changed. Tasks created earlier with a parent do not get it back: it was not stored anywhere.

Recorded for later, not changed (found by the reviewer):
- The console command `mock:clean`, started by hand only, deletes tasks by name without their model, so the tasks below such a task are still deleted with it and its count does not name them (reproduced). It must not be run on real data. The subtasks are kept since Part 60; the rest stands.
- An edit can make a task wait for its own parent; creation refuses that (reproduced). Closed by Part 60.
- Creating a task with `is_hidden`, `visibility` or `client_approved` sent as null answers 500. The same before this package (reproduced). Closed by Part 60.
- The JSON and Excel task export writes the id of a hidden parent of the same project, as Part 57 records for the tasks a task waits for. No address serves the file today (read).

Tests: `UatRecovery18znS61TaskParentTest`, 10 cases, on SQLite and MySQL; 7 fail on the old code, the other 3 check that an edit leaves the parent as it is.

Validation on 2027-01-02: all parts pass: Feature 3267 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 1169 of 1169, browser 27 of 27; PHPStan, SSOT lint and deptrac clean; `composer audit` and `npm audit` report 0. No page was tried by hand in a real browser.

`INDEPENDENT_REVIEW` by a separate agent: approved in the first round, bound to the file hashes with sha256 `0ad91d76…`; its notes are recorded above.

Committed as `a6d58764b`; pushed on 2027-01-02 (Owner "Đồng ý đẩy lên", `3316610c4..b244d291f`).

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

**Part 60 — S0.62: three rules around a task and its parent (Owner "Đồng ý sửa", typed in this session after the push of Part 59; local only).** Closes three points of Part 59.

- **A task cannot wait for its own parent.** Creation refused that already; now the three edit addresses and the address that adds one link refuse it too. A parent the person may not see is not told: its id fails like one that does not exist. A task that already waits for its parent can be edited and the link removed, but a list sent with the parent in it is refused as a whole.
- **An optional field sent empty** (`is_hidden`, `visibility`, `client_approved`) at creation is as not sent. It answered 500.
- **`mock:clean` keeps real tasks below a test task.** They stay, without a parent, and the command does all its work or none. What counts as test data is unchanged: it still goes by words in names, in every company, so it must still not be run on real data.
- **No right is widened.** No migration, no change to stored data by itself, no existing test changed.

Recorded for later, not changed (found by the reviewer):
- `mock:clean` prints an error when it fails but still ends with exit code 0, and it does not say how many tasks it took out of their parent.

Tests: `UatRecovery18zoS62SubtaskRulesTest`, 11 cases, on SQLite and MySQL; 7 fail on the old code, the other 4 check that a hidden parent is not told.

Validation on 2027-01-02: all parts pass: Feature 3278 (35 skipped), Unit 960 (27 skipped), Integration 31, API 825, Recovery on MySQL 1180 of 1180, browser 27 of 27; PHPStan, SSOT lint and deptrac clean; `composer audit` and `npm audit` report 0. No page was tried by hand in a real browser.

`INDEPENDENT_REVIEW` by a separate agent: approved in the first round, bound to the file hashes with sha256 `907122a6…`; its notes are recorded above.

Committed locally as `65a77476c`, not pushed.

Repository change only; PR #422 stays Draft and MERGE_NO_GO.

## Integration note (PR)
Numbered reports 00–70 were produced on local base `a0381f5e3`. The PR was re-based onto `main` `cb958ad48` (83 newer commits) and re-verified there; see `90-integration-verification.md`. Raw UAT drivers (`docs/uat/`) are intentionally not part of the PR; the original files remain in the source worktree.

## Location note
This register and the reports live under `docs/audits/UAT-RECOVERY-01/` on purpose: files under `docs/owner-decisions/**` are governed Gate packets (YAML frontmatter + a canonical `GAP-nnn`/`OWN-yyyy-nnn` Work ID, enforced by `owner-governance-lint`). Allocating a Work ID and converting these into governed packets is an Owner governance act and is **not** done in this Draft PR (see PR merge blockers).
