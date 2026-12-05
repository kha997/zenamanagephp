# 115 — OWN-2026-024 ZENA Design Pilot v0.1: PDF upload, project members, assignment and "Việc của tôi"

**Owner instruction:** "Đồng ý Design Pilot v0.1". The scope is section 5 of the F-2/F-3/F-3b integration order:
- UPL-1: a valid PDF uploads;
- a UI to add staff to a project;
- a UI to assign work, with the work shown in "Việc của tôi";
- the eight UAT steps, run end to end.

**Base:** PR #422 head `f1fb6d8b2`.

**Branch:** `local/own024-design-pilot-v01`, local only. Branch A (M4-a, O-17j/k) is not included.

**Limits kept:**
- No merge, deploy, production access, H0 or `production:rbac` outside test databases.
- No new permission and no grant.

## 1. What changed

| Item | Before | Now | Authority (unchanged codes) |
|---|---|---|---|
| **UPL-1** (step 7) | Every real PDF was refused as "executable". `EnhancedMimeValidationService::validateSecurity` looked for `MZ`, `PE`, `ELF` and `#!/bin/` as case-insensitive substrings anywhere in the first 1 KB, and every PDF contains "/Type" and "/Pages". | Executable and interpreter markers are file-format signatures, so they are matched byte for byte at the start of the file only: `MZ`, `\x7fELF`, the Mach-O and universal-binary magic numbers, and `#!`. PHP and JavaScript markers are still refused anywhere in the first 1 KB. | `document.create`, as before |
| **Project members** (step 3) | No UI. The work could only be done through two API calls. | The project page has a "Thành viên dự án" section: a member list, plus add and remove. It uses `RBACManager::assignProjectRole` and `revokeRole`, the same rule as the API: same tenant, a project-scope role of that tenant, and no privileged or platform role. When the tenant has no project role yet, a `role.create` holder may create the tenant's default "Thành viên dự án" role. **That role carries no permission.** Additions and removals are audited as `project.member.added` and `project.member.removed`. | `role.assign` (route), as the API. In production only the Owner role (`super_admin`) holds it. |
| **Assignment** (step 5) | No UI. `tasks.assigned_to` stayed empty, so "Việc của tôi" stayed empty, and no audit row was written. | The task page has a "Người phụ trách" section. The project's PM gives the task to the PM or to an active project member: the O-17 eligibility rule, applied to the exact stored id. The form keeps every share rule (SPLIT-PERCENT / M4):
- On an unassigned task, the assignee gets the share still free: 100 % minus any reviewer or watcher shares.
- On a reassignment, the previous assignee's share is handed over unchanged, and reviewer and watcher rows are kept.
- These are refused, and nothing changes: tasks with unreconciled legacy (NULL) shares, tasks with several co-assignees, and tasks with no free share.

`tasks.assigned_to` follows the assignee, so the task appears in the assignee's "Hôm nay" and "Việc của tôi". The change is audited as `task.assignee.changed`, with before and after values. The audit also keeps the replaced assignment in full: share, status and recorded hours. | `task.assign` (route) **and** being the PM of the project, as `api/v1/task-assignments` (O-13) |

**F-A is respected.**
- The person who creates a project cannot make themself its PM.
- Someone who is neither the PM nor a member of a project cannot assign its work.
- The UAT below follows this rule. It does not work around it.

**One existing test changed, for a stated reason:** `ProjectStoreRbacTest::test_web_rbac_params_reference_real_permissions_or_roles`.
- **What the test does:** it checks that every web `rbac:` code exists in the permission catalogue it seeds.
- **Why it needed a change:** the test seeded only `ZenaPermissionsSeeder`. The new pages reuse `role.assign` and `task.assign`. Production defines those codes through `PermissionSeeder` and `V1PermissionGapSeeder`, which `production:rbac` runs.
- **The change:** the test now checks against that full production catalogue, seeded in the same order.
- **What did not change:** no grant and no code.

## 2. Tests

| Test | Cases | What it shows |
|---|---|---|
| `UatRecovery11Upl1PdfUploadTest` | 11 | A real PDF generated on macOS is accepted. It is stored as `tests/Fixtures/uploads/pilot-drawing-macos.pdf`, made from two lines of synthetic text, and holds no personal data. A PDF whose text contains MZ, PE or ELF is accepted. These are still refused: Windows, ELF and Mach-O executables; shell scripts; PDFs carrying `<script>`, PHP or `javascript:`. The web document form uploads the real PDF end to end. |
| `UatRecovery11PilotMembersAndAssignmentTest` | 15 | The Owner adds staff, and the default role has 0 permissions. Adding the same person twice writes one audit row. PM and staff cannot add members, and the PM sees the list without the form. Members never cross tenants. A revoked `role.assign` adds nothing. Removing a member is audited. The PM assigns a task to a member: one assignment at 100 %, `assigned_to` set, the change audited, and the task shown in that member's "Việc của tôi" and nobody else's. Reassigning replaces the assignment, with before and after values audited. These attempts are refused and write nothing: a non-member, a user of another tenant, a case-changed id, the PM of another project, the Owner (who has no `task.assign`), staff, and Owner B. F-A: a creator who is not the PM cannot assign work. Review fixes:
- H-1: a reassignment hands over the 70 % share and keeps the 30 % reviewer row, so the total stays 100 %, and the replaced row's hours stay in the audit. A new assignee gets only the free share. NULL shares, co-assignees and a full task are refused with nothing changed.
- M-1: another tenant's role holding the default name never breaks adding members, and never captures them.
- L-2: inactive users are never added, and without `role.create` no role is created.

When run against the pre-fix controllers, 6 of these tests fail. |

## 3. Practical UAT: the eight steps, in the UI

**Set-up**
- A disposable SQLite database, a local server on `127.0.0.1:8099`, and the canonical `production:rbac` grants.
- Synthetic data: company A (Owner, PM Minh, KTS Lan, KTS Hùng) and company B (Owner).
- Mail went to the log only.
- Every step was driven in a real browser and checked in the database.
- The database, the credentials, the uploaded files and the sessions were deleted afterwards.

| # | Step (actor) | Result | Evidence |
|---|---|---|---|
| 1 | Create the project (Owner A) | **UI_PASS** | The project was created. |
| 2 | Name the PM at creation (Owner A names PM Minh) | **UI_PASS** | `pm_id` is PM Minh. The audit row `project.manager.changed` has Owner A as actor. |
| 3 | Add staff to the project (Owner A, "Thành viên dự án") | **UI_PASS** (was UI_BLOCKED) | A `project_user_roles` row exists for KTS Lan. The default project role has 0 permissions. The audit row `project.member.added` has Owner A as actor. |
| 4 | Create a task (PM Minh) | **UI_PASS** | The task "Vẽ mặt bằng tầng 1" was created. |
| 5 | Assign the task (PM Minh, "Người phụ trách") | **UI_PASS** (was UI_BLOCKED) | The list offered only the PM and project members; KTS Hùng, not a member, was not offered. There is one `task_assignments` row: KTS Lan, 100 %, `assigned_by` PM Minh. `tasks.assigned_to` is KTS Lan. The audit row `task.assignee.changed` records the change from null to KTS Lan. |
| 5b | The work appears for the assignee (KTS Lan) | **UI_PASS** (was empty) | The task is shown in "Hôm nay" and in "Việc của tôi", which reports 1 open item. |
| 6 | Update progress (KTS Lan, edit form) | **UI_PASS** | Status `in_progress`, 40 %. |
| 7 | Attach a document (KTS Lan, document form) | **UI_PASS with a real PDF** (was WORKFLOW_BLOCKED) | A real macOS PDF of 13 011 bytes was stored as a project document: `application/pdf`, status Draft, uploaded by KTS Lan. |
| 8 | Generate a report (Owner A, CSV export) | **UI_PASS** | The task CSV lists "Vẽ mặt bằng tầng 1" at 40 %. |
| X | Cross-company check (Owner B) | **PASS** | Owner B gets 404 on A's project page. A's task page redirects Owner B away. A's project, task and document do not appear in Owner B's lists. The add-member call returns 404. The assign call is refused. Nothing changed in the database. |

**How the browser steps were driven**
- **Step 7:** the browser tool cannot open the system file picker. The file was therefore attached to the form's file field by script; the form's own submit button sent it.
- **Step 8:** the CSV was fetched by submitting the page's own export form by script, rather than through a file download.

**Outcome:** for this workflow, a business user can now complete all eight steps in the UI, within the existing permission rules.

## 4. Limits and follow-ups

- **MySQL 8 not verified locally.** Docker Desktop on this machine was hung during this run, so the Recovery suite was run on SQLite only. GitHub CI runs it on MySQL 8.0.46 once the branch is pushed.
- **Independent review.** The first review, of `1e737d17a`, returned FAIL on one High finding.
  - **H-1:** reassignment deleted every assignee row and wrote one row at 100 %. That could push the total share to 130 %, replace legacy NULL shares, and delete co-assignees together with their hours.
  - **Also raised:** M-1, a 500 error when another tenant held the default role name; L-2 to L-4, small gaps.
  - **Status:** all of these are fixed in a follow-up commit, which goes back to the reviewer.
  - **Ruled sound:** UPL-1, authority, tenant isolation and the `ProjectStoreRbacTest` change.
- **Exact-id guards and SQLite.** On SQLite the exact-id (F-3/F-3b) guards are covered only incidentally, because SQLite compares ids case-sensitively. They need the MySQL run.
- **Small usability points, not fixed here:**
  - The PM drop-down on the create form still lists the creator. Choosing themself is refused (F-A), but the option is offered.
  - The default project role's name carries a 6-character tenant suffix, because role names are unique across tenants.
  - The document form links a document to a project, not to a task.
- **Dead code:** `App\Services\EnhancedMimeValidationService` is unreferenced and cannot run, because it type-hints an `UploadedFile` class it does not import. It was left untouched.
- **Earlier status still applies:** PR #422 stays MERGE_NO_GO, and Gate 3 stays on HOLD.
