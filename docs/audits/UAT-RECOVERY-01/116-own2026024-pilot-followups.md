# 116 — OWN-2026-024 Design Pilot v0.1 follow-ups: R-L1, R-L2, F-1, F-4 and the UX notes

**Owner instruction:** "làm tiếp các việc còn mở".

**Base:** PR #422 head `937a53bda`.

**Branch:** `local/own024-pilot-followups`, local only. Branch A is not included.

**Limits kept:**
- No new permission and no grant.
- No merge, deploy, production access, H0 or `production:rbac` outside test databases.
- Gate 3 stays MERGE_NO_GO.

## 1. Closed items

| Item | What was wrong | Now |
|---|---|---|
| **R-L1** (review Low) | When `tasks.assigned_to` was out of step with the task's existing assignment row, the assignee form corrected it without an audit row. | The correction is audited as `task.assignee.changed`, with source `web.task.assignee.resync` and the before/after values. Re-submitting an assignee that is already in step writes nothing. |
| **R-L2** (review Low) | Three review mutations survived the tests: the reviewer-as-assignee refusal, a refused member removal being reported as success, and an extra `assertFits` call. | Tests now catch the first two. The third was removed from the code: the free share fits by construction, and `assertNoUnresolved` still runs first, so the removed call could never fail. |
| **F-1** (Info) | `Web\ProjectBulkController::bulkAssign` wrote `projects.pm_id` directly: no PM rule, no tenant scope, no audit. No route reached it. | Removed. A test confirms that the method is gone and that the controller is not routed. |
| **F-4** (Low) | Bulk project update, `api/auth/bulk/projects/update`, required only `auth.bulk.manage`. The other fields of a row were written without `project.update`. | A bulk edit now also needs the canonical, revocable `project.update`, the same check as the single project edit. |

**Why F-4 needed no owner decision**
- In the production grant set, only the Owner role (`super_admin`) holds `auth.bulk.manage`, and that role already holds `project.update`. Nobody loses access today.
- The change only makes a revoked `project.update` take effect on the bulk path too, which applies rules already decided (revocation must be honoured).
- No code was granted or added.

## 2. UX notes from report 115 §4: triage

| Note | Decision |
|---|---|
| The PM drop-down on the create form listed the creator, who cannot appoint themself (F-A). | **Fixed.** The creator is no longer offered. Colleagues still are. |
| The default project role was shown with its 6-character tenant suffix. | **Fixed.** It is shown as "Thành viên dự án". The stored name keeps the suffix, because role names are unique across tenants. |
| The document form links a document to a project, not to a task. | **Not fixed: outside the pilot scope.** Linking documents to tasks changes the data model and the screens, so it is listed as a separate follow-up. |
| `App\Services\EnhancedMimeValidationService` is an unreferenced copy that cannot run. | **Not fixed: cleanup, not UX.** Removing it is a separate follow-up. |

## 3. New observation (not fixed, outside these items)

**OBS-1:** `api/auth/bulk/assign-users-to-projects`, through `BulkOperationsService::bulkAssignUsersToProjects`, writes no membership at all. Even so, it:
- reports success;
- writes an audit entry, `bulk_user_project_assignment`;
- looks users and projects up with `findOrFail`, without a tenant scope.

Only the Owner role reaches it. It should either be implemented through `RBACManager::assignProjectRole`, as the members page is, or be removed. **It is listed as a follow-up.**

## 4. Tests

**New test:** `UatRecovery12PilotFollowupsTest`, 7 cases.
- **On `937a53bda`**, before the change: 5 fail, covering R-L1, F-1, F-4 and the two UX notes.
- **The two R-L2 cases** pass on `937a53bda`, because that code was already correct. They now protect it.

**Mutations, all caught:**
- removing the reviewer refusal;
- reporting a refused removal as success;
- dropping the resync audit;
- dropping the F-4 check.

**Full-suite results** are in the OWN-2026-024 handover, against the commit they ran on.
