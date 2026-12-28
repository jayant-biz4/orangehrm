# WFO Assignment Rules Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace per-job-title default policies with an ordered list of assignment rules (sub-units, job titles any/only/all-except, locations, employment statuses → policy). The first matching rule decides a new employee's policy. HR can preview and apply the rules to current employees. Needs Setup flags employees whose policy differs from the rules.

**Architecture:** A new table `ohrm_wfo_assignment_rule` and a pure matcher (`AssignmentRuleMatcher`) over employee facts. `AssignmentRuleService` owns CRUD, ordering, history and the preview/apply. Apply reuses the bulk-assignment run so it shows under Bulk Assignments. The "Everyone else" fallback is the existing `wfo.default_policy` setting.

**Tech Stack:** PHP 8.2, Doctrine, Vue 3 + oxd, PHPUnit, Jest.

**Decision:** The user chose this design (option 2) on 2026-12-15 from the mockups at https://claude.ai/artifact/68a2NKBtnYH2saknzPnMdn (screens: Assignment rules list, Add/edit a rule, Apply rules preview). The mockups are the UI reference.

**Spec:** `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md` §4.1 (`ohrm_wfo_job_title_default`, FR-2.9: replaced by this plan), §6 (`/job-title-defaults`: replaced), §8 roles; requirements FR-2.6–2.10.

**Branch:** `feat/wfo-evaluation`, after step 2a is complete (Tasks 2–3 here change `AssignmentService`, as does 2a Task 7).

## Global Constraints

- Same as step 2a: GPL header, `Fork patch (WFO)`, `php-cs-fix`, Asia/Kolkata dates through `WfoClock`, `WfoEmployeeLock` for every employee write, history through `WfoHistoryService`, and one test run at a time.
- Rules are edited by **Admin** (as the job-title defaults were: FR-2.9). Preview and Apply are **WfoHr** (assignments are HR-only: spec §6 `/assignments`). A user can't apply rules to their own record: it's skipped, as in bulk assign (T-R25).
- Matching uses the same semantics as `WfoLookupDao::getCurrentEmpNumbersMatching()`. A sub-unit includes its descendants (lft/rgt) when `include_children` is set. Each empty criterion means "any".
- Job title mode: `ANY` | `ONLY` (title ∈ list) | `EXCEPT` (title ∉ list; an employee with **no** job title matches `EXCEPT`).
- The first rule by `sort_order` that matches wins. No rule matches → the `wfo.default_policy` setting ("Everyone else": a policy, Exempt, or not set → no assignment).

## Decisions (rulings, binding)

1. **Storage.** `ohrm_wfo_assignment_rule`: id, `sort_order` INT, `policy_id` NULL (NULL = Exempt, FK ON DELETE RESTRICT), `subunit_ids` JSON, `include_children` BOOL default 1, `job_title_mode` VARCHAR(16), `job_title_ids` JSON, `location_ids` JSON, `emp_status_ids` JSON, audit columns. Id lists are JSON arrays of ints; the matcher is PHP. The rules are few (≤ 50) and employees about 150.
2. **Migration from job-title defaults.** `SchemaUpdate` converts each policy's job-title defaults into one rule `ONLY [titles] → policy`, in policy-name order, once (guard: config `wfo.assignment_rules_migrated`). `ohrm_wfo_job_title_default` is kept but no longer read or written (rollback safety). Its route `/api/v2/wfo/job-title-defaults` and `WfoJobTitleDefaultAPI` are removed, along with their data group's API permission.
3. **Policy in use.** A policy named by a rule can't be deactivated or deleted. This replaces the job-title-default check in `PolicyService` and `WfoPolicyDao::isPolicyInUse`.
4. **New employees.** `AssignmentService::assignNewEmployee` uses the rules then the default setting. An HR choice on Add Employee still wins. The history `source` is `"rule"` with `ruleId`, or `"default"`.
5. **Apply.** The preview compares each current employee's assignment in force on `effectiveFrom` with the rules' result. It lists only the employees who would change: `{empNumber, employeeId, name, subunit, jobTitle, currentPolicy, newPolicy, rule}`, plus counts `{total, changing, unchanged, skipped}`. Apply runs one bulk-assignment run (`WfoBulkAssignment`) whose `filters` is `{"assignmentRules": true}`, assigning each changing employee through `AssignmentService` (so validation, lock, history and step 2a's evaluation all apply). Skipped employees are reported as in bulk assign.
6. **Needs Setup.** `REASON_DIFFERS_FROM_JOB_TITLE_DEFAULT` is renamed `REASON_DIFFERS_FROM_RULES`, label "Differs from assignment rules". It applies when the employee's policy in force (or next) differs from what the rules give. It is not given when the rules give nothing (no rule matches and the default is not set).
7. **Pages.** "Assignment Rules" is a section on the existing Admin › Configuration › WFO Policies page, under the default-policy control. The default-policy control becomes the fixed last row "Everyone else". The rule dialog follows the mockup. "Apply rules…" is a button on WFO › Bulk Assignments (WfoHr) that opens the preview page `/wfo/applyAssignmentRules`.

## Review Focus

1. **An employee with no job title and an `EXCEPT` rule** matches the rule (ruling and Global Constraints). Task 1 test.
2. **Reordering rules** changes the outcome for an employee matched by two rules. Task 2 test.
3. **Apply when an employee already has a later dated assignment**: it is skipped with a reason, not overwritten. Task 3 test.
4. **Deleting a policy used only by a rule** is refused with a clear message. Task 2 test.
5. **The migration run twice** creates the converted rules once. Task 1 test.

---

### Task 1: Table, entity, matcher, migration of job-title defaults

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (the table; data group `apiv2_wfo_assignment_rules`: Admin CRUD; `apiv2_wfo_assignment_rules_apply`: WfoHr read and create; the conversion per ruling 2; removal of the job-title-defaults API permission)
- Create: `src/plugins/orangehrmWfoPlugin/entity/WfoAssignmentRule.php` (constants `JOB_TITLES_ANY`, `JOB_TITLES_ONLY`, `JOB_TITLES_EXCEPT`), `Evaluation/AssignmentRuleMatcher.php`
- Modify: GDPR yaml (not needed: no employee data), `docs/fork-wfo.md` rollback rows
- Test: `test/Migration/SchemaUpdateTest.php`, `test/Evaluation/AssignmentRuleMatcherTest.php`

**Interfaces — Produces:**
```php
final class AssignmentRuleMatcher {
  /** @param WfoAssignmentRule[] $rules sorted by sortOrder
   *  @param array{subunitLft: ?int, subunitRgt: ?int, jobTitleId: ?int, locationIds: int[], empStatusId: ?int} $employee (Ruling D: any listed location matches)
   *  @param array<int, array{lft:int, rgt:int}> $subunits by id */
  public function match(array $rules, array $employee, array $subunits): ?WfoAssignmentRule;
}
```
- [ ] Tests: each criterion alone; `include_children` on and off; ONLY / EXCEPT / ANY; no job title with EXCEPT → match (Review Focus 1), with ONLY → no match; first match wins; the migration converts two defaults of policy A and one of B into two rules, idempotent (Review Focus 5).
- [ ] RED → implement → GREEN (Wfo suite). Commit `feat(wfo): assignment rules table and matcher`.

### Task 2: AssignmentRuleService and `/api/v2/wfo/assignment-rules`

**Files:**
- Create: `Service/AssignmentRuleService.php`, `Dao/WfoAssignmentRuleDao.php`, `Api/WfoAssignmentRuleAPI.php`, `Api/Model/WfoAssignmentRuleModel.php`, `Traits/Service/AssignmentRuleServiceTrait.php`
- Modify: `config/routes.yaml` (remove job-title-defaults; add `/api/v2/wfo/assignment-rules`, `/api/v2/wfo/assignment-rules/order`), `config/WfoPluginConfiguration.php`, `Service/PolicyService.php` + `Dao/WfoPolicyDao.php` (ruling 3), delete `Api/WfoJobTitleDefaultAPI.php`, `Api/Model/WfoJobTitleDefaultModel.php` and their tests
- Test: `test/Service/AssignmentRuleServiceTest.php`, `test/Api/WfoAssignmentRuleAPITest.php`

**Interfaces — Produces:**
- `GET` list (ordered), with `matches` = the number of current employees this rule decides (first-match counted);
- `POST`, `PUT /{id}`, `DELETE {ids}`;
- `PUT /order {ids: int[]}` renumbers `sort_order` 1..n;
- the body `{policyId|null, subunitIds[], includeChildren, jobTitleMode, jobTitleIds[], locationIds[], empStatusIds[]}`.

Validation:
- active policy or null;
- ids exist;
- `jobTitleIds` non-empty unless the mode is `ANY`.

History entity `assignment_rule`. `AssignmentRuleService::getPolicyFor(int $empNumber): array{decided: bool, policy: ?WfoPolicy, rule: ?WfoAssignmentRule}` (rules, then the default setting).

- [ ] Tests:
  - CRUD as Admin; WfoHr and ESS → 403;
  - reorder changes `getPolicyFor` (Review Focus 2);
  - delete or deactivate of a policy used by a rule → 422 (Review Focus 4);
  - `matches` counts;
  - history written.
- [ ] RED → implement → GREEN. Commit `feat(wfo): manage assignment rules`.

### Task 3: New employees, preview and apply

**Files:**
- Modify: `Service/AssignmentService.php` (`assignNewEmployee` via `getPolicyFor`, ruling 4), `Service/AssignmentRuleService.php` (`preview(DateTimeInterface $from): array`, `apply(DateTimeInterface $from): array` per ruling 5)
- Create: `Api/WfoAssignmentRuleApplyAPI.php` (`GET /api/v2/wfo/assignment-rule-preview?effectiveFrom` and `POST /api/v2/wfo/assignment-rule-runs {effectiveFrom}`, WfoHr)
- Test: extend `test/Service/AssignmentServiceTest.php` (new employee by rule, history source), `test/Service/AssignmentRuleServiceApplyTest.php`, `test/Api/WfoAssignmentRuleApplyAPITest.php`

- [ ] Tests:
  - a new employee in Delivery with a new job title gets rule 2's policy;
  - the Add Employee choice wins;
  - preview lists only changing employees with correct counts;
  - apply creates a bulk run with `{"assignmentRules": true}`, assigns, writes history and skips own record;
  - a later dated assignment → skipped (Review Focus 3);
  - an `effectiveFrom` that isn't a valid period start → 422 per assignment rules.
- [ ] RED → implement → GREEN. Commit `feat(wfo): apply assignment rules`.

### Task 4: Needs Setup "Differs from assignment rules"

**Files:** `Dao/WfoNeedsSetupDao.php`, `Api/WfoNeedsSetupAPI.php` (rules via `AssignmentRuleService`, loaded once, no per-employee queries), `client/src/orangehrmWfoPlugin/pages/NeedsSetup.vue` (reason list), lang string `reason_differs_from_rules` ("Differs from assignment rules"), tests (`WfoNeedsSetupDaoTest`, API test).
- [ ] Tests: an employee whose policy differs from the rules → reason; same policy → none; rules give nothing → none (ruling 6).
- [ ] RED → implement → GREEN. Commit `feat(wfo): needs setup compares against assignment rules`.

### Task 5: Pages

**Files:**
- Create: `client/src/orangehrmWfoPlugin/components/AssignmentRuleList.vue`, `components/AssignmentRuleDialog.vue`, `pages/ApplyAssignmentRules.vue`, `Controller/ApplyAssignmentRulesController.php`, Jest specs for the three
- Modify: `pages/Policies.vue` (rules section; default policy as "Everyone else" row), `components/BulkRunList.vue` or `pages/BulkAssignments.vue` ("Apply rules…" button; a run with `assignmentRules` filter shows "Assignment rules"), `index.ts`, `routes.yaml`, SchemaUpdate (screen for the apply page, WfoHr; no menu item), lang strings
- [ ] Jest:
  - list order and drag/arrow reorder calls `PUT /order`;
  - the dialog's Any/Only/All except switch sends `jobTitleMode` and hides the titles for Any;
  - the preview shows counts and rows, and Assign posts `effectiveFrom`.
- [ ] RED → implement → eslint → `yarn build`. Commits `feat(wfo): assignment rules pages`, `build: rebuild frontend for assignment rules`.

### Task 6: Docs

- [ ] `docs/fork-wfo.md` (rules, migration of defaults, apply, rollback). Spec §4.1/§6/FR-2.9 notes. Commit `docs(wfo): assignment rules`.

### Task 7: Rules move to Bulk Assignments; job titles filtered by sub-unit (user feedback, 2026-12-16)

The user tested the deploy and decided:
- The rules section moves from Admin › Configuration › WFO Policies to WFO › Bulk Assignments. WFO Policies is for policies only. The "Everyone else" (default policy) row moves with the rules.
- Both Admin and WfoHr may edit rules and the default policy. Bulk Assignments stays a WfoHr-only page, and that is fine.
- In the rule dialog, once sub-units are chosen, the job-title list shows only titles mapped to those sub-units (`ohrm_job_title_subunit`, fork "job titles by sub-unit"), with `include_children` respected. With no sub-unit chosen, all titles are listed. Ids already on the rule stay selectable.

**Files:**
- Modify: `installer/Migration/Fork/Wfo/permission/api.yaml` + SchemaUpdate:
  - `apiv2_wfo_assignment_rules` → Admin and WfoHr CRUD;
  - the default-policy API data group → also WfoHr read/update.
  Re-running must grant this on installed systems too.
- Modify: `client/src/orangehrmWfoPlugin/pages/Policies.vue` (remove the rules section and the default-policy row/editor if they now live with the rules), `pages/BulkAssignments.vue` (rules section with the Everyone-else row, next to Apply Rules…), `components/AssignmentRuleList.vue`, `components/AssignmentRuleDialog.vue` (job-title options filtered by the chosen sub-units).
- The sub-unit → job title source: reuse the existing job-title/sub-unit API if one serves "titles for sub-units" (check `orangehrmAdminPlugin` for the job-title-subunit fork's endpoint). Otherwise add `GET /api/v2/wfo/lookups/...` (WfoLookupAPI pattern) returning job titles mapped to given sub-unit ids, descendants included when asked.
- Tests: SchemaUpdateTest / WfoApiGateTest (WfoHr can CRUD rules and update the default policy; ESS 403), Jest for the dialog filtering and the moved sections, and the build commit.

- [ ] RED → implement → eslint → Wfo suite → `yarn build`. Commits `feat(wfo): rules live under Bulk Assignments; job titles follow the sub-units`, `build: rebuild frontend for the rules move`.

### Task 8: Remove the Bulk Assign form and the employment-status criterion; searchable job titles (user feedback, 2026-12-16)

The user decided:
- **Remove the one-time Bulk Assign form.** Rules plus Apply Rules replace it. WFO › Bulk Assignments keeps the Rules section (with "Everyone else"), Apply Rules…, and the Previous runs list with its run detail. Old manual runs stay viewable.
- **Remove "Employment Status" from rules.** Rules always match current (active, not terminated) employees only, which they already do. Drop it from the dialog, the API body and validation, the matcher, the match counts, Needs Setup expected policies, and the list's columns.
  - On upgrade, existing rules lose their status criterion. SchemaUpdate sets `emp_status_ids` to `[]` once, and the column stays for rollback.
  - Tell the user if any rule on the test server had statuses.
- **Searchable job-title picker in the rule dialog.** The list can be long, so type-to-filter, multi-select, with chips. It keeps the sub-unit filtering from Task 7. Make sub-units searchable too if the same component fits.

Backend bulk-assign API (`POST /api/v2/wfo/assignments` with filters): remove the filters path if nothing else uses it (AssignmentService::assignBulk may stay as the internal engine of rule apply). Keep the bulk-run list/detail APIs. Update the tests that covered the manual bulk form and API, and the OpenAPI annotations.

- [ ] RED → implement → eslint → Wfo suite → yarn build. Commits `feat(wfo): rules replace the bulk assign form; drop employment status from rules; searchable job titles`, plus a build commit.

### Task 9: Clickable count tiles on Apply Rules (user feedback, 2026-12-16)

The four tiles on the Apply Rules page (current employees, will change policy, already on the right policy, skipped) act as filters for the table below them:
- "Will change policy" is selected by default and shows the current table.
- "Already on the right policy" lists those employees: employee, sub-unit, job title, policy, and "Because of" (the rule, "Everyone else", or "Rules decide nothing").
- "Skipped" lists the skipped employees with their reasons, in the same table.
- "Current employees" lists everyone with a Status column (Will change / Unchanged / Skipped).

The selected tile is highlighted. Tiles are real buttons with `aria-pressed`. Assign still assigns only the changing employees.

The backend preview (`AssignmentRuleService::preview`, `GET /api/v2/wfo/assignment-rule-preview`) also returns `unchanged` rows in the same shape as `employees`, plus `rule`. The counts are unchanged. Update the OpenAPI annotation.

- [ ] RED → implement → eslint → Wfo suite → yarn build. Commits `feat(wfo): count tiles filter the apply-rules preview` + build.
