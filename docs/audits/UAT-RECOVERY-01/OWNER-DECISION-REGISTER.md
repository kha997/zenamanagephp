# UAT-RECOVERY-01 — Owner Decision Register (canonical)

Single index of Owner decision IDs for the UAT-RECOVERY-01 program (S1–S4d). Entries cite the report that holds the evidence. Reports and evidence files are **never renumbered or overwritten**; corrections are made here as errata. Decisions are recorded as given by the Owner in chat; nothing here is agent-approved.

| ID | Subject | Status | Evidence |
|---|---|---|---|
| O-1 | Canonical role pivot (`user_roles`; ledger projection) | Applied; deviation acknowledged ("Xác nhận") | 10-recovery-02 report |
| O-2 | Legacy `users.role` / `admin`⇄System Admin aliasing | Open (parameterless-gate work deferred) | 00 §11, 20 report |
| O-3 | Project data visibility (tenant-visible reads kept) | Applied as proposed (no change) | 00 §11 |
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
| **DOC-TASK-1** | **Link a document to a task from the web screens; the task page shows its documents** | **DECIDED 2026-12-08 ("Đồng ý đề xuất"): a separate work item after Design Pilot v0.1; default rule — whoever can see a task can see its documents; no new permission. Backlog story S2.5 (accepted); not started in this record** | Decision record below; `116-own2026024-pilot-followups.md`; `docs/roadmap/backlog.yaml` S2.5 |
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

## Integration note (PR)
Numbered reports 00–70 were produced on local base `a0381f5e3`. The PR was re-based onto `main` `cb958ad48` (83 newer commits) and re-verified there; see `90-integration-verification.md`. Raw UAT drivers (`docs/uat/`) are intentionally not part of the PR; the original files remain in the source worktree.

## Location note
This register and the reports live under `docs/audits/UAT-RECOVERY-01/` on purpose: files under `docs/owner-decisions/**` are governed Gate packets (YAML frontmatter + a canonical `GAP-nnn`/`OWN-yyyy-nnn` Work ID, enforced by `owner-governance-lint`). Allocating a Work ID and converting these into governed packets is an Owner governance act and is **not** done in this Draft PR (see PR merge blockers).
