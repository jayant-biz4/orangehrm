# WFO Planner Role Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A rule-based `WfoPlanner` role that can manage bulk assignment rules, the default policy, Apply Rules, and upload schedules (Schedules read-only), managed by Admin; Admin loses its API grants on rules and the default policy.

**Architecture:** Mirror `WfoViewer`: rule role `PLANNER` in `ohrm_wfo_role_rule`, resolved by `WfoRoleResolver`, mapped to a `WfoPlannerUserRole` class in `BasicUserRoleManager`; grants in `installer/Migration/Fork/Wfo/permission/*.yaml`; seeding and revocation in `Fork/Wfo/SchemaUpdate`.

**Tech Stack:** PHP 8.2, OrangeHRM data-group permissions, PHPUnit; Vue 3, Jest.

**Spec:** `docs/superpowers/specs/2026-12-28-wfo-planner-role-design.md`

## Global Constraints

- Names: rule role `PLANNER` (`WfoRoleRule::ROLE_PLANNER`), user role `WfoPlanner` (`WfoRoleResolver::ROLE_PLANNER`), display name `WFO Planner`, not assignable, predefined.
- Planner rules: add/delete by Admin only (as VIEWER). HR rules unchanged (HR, or Admin bootstrap).
- Planner grants exactly: screens `viewBulkAssignments`, `applyAssignmentRules`, `viewSchedules`, `scheduleUpload` (read); APIs `apiv2_wfo_assignment_rules` CRUD, `apiv2_wfo_default_policy` read+update, `apiv2_wfo_assignment_rules_apply` read+create, `apiv2_wfo_bulk_assignments` read, `apiv2_wfo_schedule_uploads` read+create+update, `apiv2_wfo_schedules` read, `apiv2_wfo_schedule_employees` read, `apiv2_wfo_lookups` read, plus read on any other data group those four pages call (employee/policy lookups); nothing else.
- Admin's grants on `apiv2_wfo_assignment_rules` and `apiv2_wfo_default_policy` are removed by the schema step (idempotent).
- File controllers `ScheduleTemplateController`, `ScheduleUploadFileController`, `CurrentScheduleExportController`: allowed for HR or Planner.
- Schedules page: Planner sees no edit/add/delete/posting controls (server already refuses: no create/update/delete on `apiv2_wfo_schedules`).
- Fork markers `Fork patch (WFO)`; one PHPUnit run at a time (container command as in `docs/superpowers/plans/2026-12-28-dated-leave-tiles.md` Global Constraints); `php-cs-fix` before each commit, reverting its five unrelated Attendance/Time edits.

## Review Focus

1. An Admin page that calls the rules or default-policy API (WFO Policies, WFO Settings) breaks after Admin loses the grant → grep `assignment-rules` / `default-policy` in Admin-only Vue pages; Task 3 test `testAdminCannotWriteAssignmentRules` plus a check that Admin pages still load (Task 3 Step 4).
2. A user who is both Viewer and Planner gets the union (Requests read + Bulk Assignments) → Task 1 test `testViewerAndPlannerRoles`.
3. A Planner applying rules over their own record → skipped with reason, as for HR (Task 3 test `testPlannerApplyRunSkipsOwnRecord`).
4. Re-running `wfo:schema` after Admin re-added a grant by hand → revoked again (Task 3 test `testRevocationIsIdempotent`).
5. Planner on Add Employee does not get the WFO policy picker (`canChooseOnAddEmployee` stays HR-only) → Task 1 test `testPlannerCannotChooseOnAddEmployee`.

---

### Task 1: The role

**Files:** Modify `src/plugins/orangehrmWfoPlugin/entity/WfoRoleRule.php` (+`ROLE_PLANNER = 'PLANNER'`), `Authorization/WfoRoleResolver.php` (`ROLE_PLANNER = 'WfoPlanner'`, `ROLE_NAMES` entry, `isPlanner(int $userId): bool`), `Service/WfoVisibilityService.php` (Planner sees WFO), `src/plugins/orangehrmCorePlugin/Authorization/Manager/BasicUserRoleManager.php` (map `WfoPlanner` → `WfoPlannerUserRole`), `installer/Migration/Fork/Wfo/SchemaUpdate.php` (`ROLE_PLANNER`, `seedUserRoles` adds `WfoPlanner`/`WFO Planner`); Create `Authorization/WfoPlannerUserRole.php` (copy of `WfoViewerUserRole`).
**Tests:** `test/Authorization/WfoRoleResolverTest.php` (`testPlannerRuleByUser`, `testPlannerRuleBySubunit`, `testViewerAndPlannerRoles`), `test/Authorization/WfoVisibilitySubscriberTest.php` (`testPlannerSeesWfo`), `test/Migration/SchemaUpdateTest.php` (`testPlannerUserRoleSeededOnce`), `test/Service/AssignmentServiceTest.php` (`testPlannerCannotChooseOnAddEmployee`).

**Interfaces:** Produces `WfoRoleRule::ROLE_PLANNER`, `WfoRoleResolver::ROLE_PLANNER`, `WfoRoleResolver::isPlanner(int $userId): bool`.

- [ ] Step 1: write the tests; Step 2: run, FAIL; Step 3: implement; Step 4: run the Wfo suite (`--testsuite Wfo`), PASS; Step 5: commit `feat(wfo): WFO Planner role`.

### Task 2: Managing Planner rules

**Files:** Modify `Api/WfoRoleRuleAPI.php` (`ROLES` += `PLANNER`), `Service/WfoRoleRuleService.php` (PLANNER add/delete Admin only, same branch as VIEWER; error message as VIEWER's), `src/client/src/orangehrmWfoPlugin/pages/Settings.vue` (third `<role-rule-list role="PLANNER" :title="$t('wfo.planner_rules')" />` with a one-line hint), `installer/Migration/Fork/Wfo/lang-string/wfo.yaml` (`planner_rules` 'WFO Planner rules', `planner_rules_hint` 'Planners manage bulk assignment rules, the default policy and schedule uploads.' — check each value is unique in `ohrm_i18n_lang_string` first).
**Tests:** `test/Service/WfoRoleRuleServiceTest.php` (`testAdminAddsPlannerRule`, `testHrCannotAddPlannerRule`, `testAdminDeletesPlannerRule`), `test/Api/WfoRoleRuleAPITest.php` (role `PLANNER` accepted), Jest `pages/__tests__/Settings.spec.ts` (three lists rendered).

- [ ] Steps 1–5 as above; commit `feat(wfo): Admin manages WFO Planner rules`.

### Task 3: Permissions and Admin revocation

**Files:** Modify `installer/Migration/Fork/Wfo/permission/api.yaml` and `screen.yaml` (Planner grants per Global Constraints; remove the Admin lines of `apiv2_wfo_assignment_rules` and `apiv2_wfo_default_policy`), `SchemaUpdate.php` (+`REVOKED_GRANTS = [['apiv2_wfo_assignment_rules', 'Admin'], ['apiv2_wfo_default_policy', 'Admin']]` and `revokeGrants()` deleting those `ohrm_user_role_data_group` rows, called after `seedPermissions`), `Controller/File/ScheduleTemplateController.php`, `ScheduleUploadFileController.php`, `CurrentScheduleExportController.php` (HR or Planner), `Controller/SchedulesController.php` + `src/client/src/orangehrmWfoPlugin/pages/Schedules.vue` (prop `can-edit` = isHr; hide edit/add/delete/posting controls when false; follow the `RequestsController` pattern).
**Tests:** `test/Authorization/WfoApiPermissionTest.php` (`testPlannerGrants` — exact list, nothing more; `testAdminCannotWriteAssignmentRules`; `testAdminCannotUpdateDefaultPolicy`), `test/Migration/SchemaUpdateTest.php` (`testRevocationIsIdempotent`: re-add the Admin row by hand, re-apply, gone), controller tests for the three file controllers (Planner 200, Viewer 403), `test/Service/AssignmentRuleApplyServiceTest.php` or the run test (`testPlannerApplyRunSkipsOwnRecord`), Jest `Schedules.spec.ts` (`hides edit controls when canEdit is false`).

- [ ] Step 1: tests; Step 2: FAIL; Step 3: implement; Step 4: Wfo suite + Jest PASS, and grep Admin-only Vue pages for `assignment-rules` / `default-policy` calls (fix by removing the call or moving it behind HR/Planner); Step 5: commit `feat(wfo): WFO Planner permissions; Admin no longer edits rules or the default policy`.

### Task 4: Docs, build, test server

- [ ] Update `docs/fork-wfo.md` (Roles table row, Who sees WFO, Assignment rules "who", deploy note: `wfo:schema` revokes Admin's two grants); `yarn build`; full `Wfo` and `Core` suites; commit `docs(wfo): WFO Planner role`.
- [ ] Deploy to the test server (incremental, DB backup first), add a Planner rule for a test user, click through Bulk Assignments, Apply Rules preview, Schedules (read-only), Schedule Upload, and confirm Requests/HR Team are Forbidden.
