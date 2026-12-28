# WFO Named-Employee Assignment Rule Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An assignment rule may list employees by name instead of matching on sub-unit / job title / location.

**Architecture:** A nullable JSON column `emp_numbers` on `ohrm_wfo_assignment_rule` (NULL = organisation rule). The
matcher checks it first; the service validates it; the API and model carry it plus resolved names; the rule dialog
gains a "Match by" switch.

**Tech Stack:** PHP 8.2, Doctrine 2, OrangeHRM REST v2, Vue 3 + oxd, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-28-wfo-named-employee-rule-design.md`

## Global Constraints

- NULL `emp_numbers` = organisation rule; a list = named rule. Existing rules stay NULL.
- Named rule: 1–500 employees; `subunitIds`, `jobTitleIds`, `locationIds` empty and `jobTitleMode` `ANY`, else 422
  on the offending key; stored `includeChildren` true.
- Every listed number exists (422 `empNumbers` "No such record: …"); a number not already on the rule must be a
  current employee (422 `empNumbers` "Only current employees can be added: …"); the caller's own number is refused
  (422 `empNumbers` "You can't name yourself in a rule").
- Response adds `empNumbers` (null | int[]) and `employees` `[{empNumber, name, isPastEmployee}]` (list order; `[]`
  for organisation rules). History snapshots add `empNumbers`.
- Lang values must not duplicate values in other groups (LangStringHelper matches by value across groups).
- Fork patch comments (`Fork patch (WFO)`) on touched upstream-style files as the plugin already does.
- PHPUnit runs in Docker (`ohrm-php82-test`, network `ohrmtest-int`); never two PHPUnit runs at once.

## Review Focus

1. A terminated employee already on a named rule: saving the rule unchanged must succeed; the employee stops matching.
2. Editing an organisation rule into a named rule (and back) clears the other kind's criteria.
3. The caller named on a rule someone else created: the caller can't save that rule (accepted; documented).
4. Named rule above an organisation rule that also matches the person: the named rule wins (order).
5. A rule listing 0 current employees shows 0 matches and doesn't break Apply Rules preview.

---

### Task 1: Data + matching

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (new `addRuleEmpNumbersColumn()` called after `createAssignmentRuleTable()`)
- Modify: `src/plugins/orangehrmWfoPlugin/entity/WfoAssignmentRule.php` (`?array $empNumbers = null`, `getEmpNumbers(): ?array`, `setEmpNumbers(?array): self`, `isNamed(): bool`)
- Modify: `src/plugins/orangehrmWfoPlugin/Dao/WfoAssignmentRuleDao.php` (`getEmployeeFacts` rows add `'empNumber' => int`)
- Modify: `src/plugins/orangehrmWfoPlugin/Evaluation/AssignmentRuleMatcher.php`
- Test: `test/Evaluation/AssignmentRuleMatcherTest.php`, `test/Migration/SchemaUpdateTest.php`

**Interfaces — Produces:** `WfoAssignmentRule::getEmpNumbers(): ?array`, `setEmpNumbers(?array)`, `isNamed()`;
facts shape `{empNumber:int, subunitLft, subunitRgt, jobTitleId, locationIds}`.

- [ ] Step 1: Tests — `testNamedRuleMatchesListedEmployeeOnly` (rule empNumbers [3]: facts empNumber 3 → rule, 4 → null),
  `testNamedRuleIgnoresOrganisationFields`, `testNamedRuleBeforeOrganisationRuleWins`; SchemaUpdateTest
  `testRuleEmpNumbersColumnAdded` (column exists, nullable, apply twice OK).
- [ ] Step 2: Run, expect FAIL.
- [ ] Step 3: Implement. Matcher: `if ($rule->isNamed()) { if (in_array($employee['empNumber'] ?? null, $rule->getEmpNumbers(), true)) return $rule; continue; }`.
- [ ] Step 4: Run Wfo Evaluation + Migration tests, expect PASS.
- [ ] Step 5: Commit `feat(wfo): assignment rules can name employees (data + matching)`.

### Task 2: Service + API

**Files:**
- Modify: `Service/AssignmentRuleService.php` (`setValues` validation, snapshot, new `getEmployeeNames(int[]): array`)
- Modify: `Dao/WfoAssignmentRuleDao.php` (`getEmployeeSummaries(int[] $empNumbers): array<int, array{name:string, isPastEmployee:bool}>`)
- Modify: `Api/WfoAssignmentRuleAPI.php` (param `empNumbers`, OpenAPI), `Api/Model/WfoAssignmentRuleModel.php`
- Test: `test/Service/AssignmentRuleServiceTest.php`, `test/Api/WfoAssignmentRuleAPITest.php` (+ its test-case yaml if used), `test/Service/AssignmentRuleServiceApplyTest.php`

**Interfaces — Consumes:** Task 1 entity methods. **Produces:** values key `empNumbers` (?int[]); model row tuple stays
`[rule, matches]` plus employee summaries passed via a third element `[rule, matches, summaries]`.

- [ ] Step 1: Service tests: `testNamedRuleCreated` (empNumbers [3,'4',3] → [3,4], includeChildren true, history has empNumbers),
  `testNamedRuleValidation` (empty list; with subunitIds; with jobTitleMode ONLY; unknown 99; terminated 6 new; own number 1
  → 422 on the stated key), `testTerminatedEmployeeAlreadyListedMayStay`, `testNamedRuleSwitchesBackToOrganisation`
  (update with empNumbers null clears list), `testPolicyForNamedEmployee` (getPolicyFor), `testMatchCountsNamed`; Apply test
  `testApplyUsesNamedRule`. API test: create named rule → response has `empNumbers` and `employees` with names; list shows
  `isPastEmployee` true for a terminated listed employee.
- [ ] Step 2: Run, expect FAIL.
- [ ] Step 3: Implement. Caller's number via `getAuthUser()->getEmpNumber()`. Over 500 → 422 "At most 500 employees".
- [ ] Step 4: Run Wfo suite, expect PASS.
- [ ] Step 5: Commit `feat(wfo): name employees in assignment rules (API)`.

**Stage review:** independent review of Tasks 1–2 before Task 3.

### Task 3: Rule dialog + list

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/components/AssignmentRuleDialog.vue`, `AssignmentRuleList.vue`,
  `WfoEmployeeAutocomplete.vue` (pass `multiple` through; already via attrs — verify)
- Modify: `installer/Migration/Fork/Wfo/lang-string/wfo.yaml` (keys: `match_by` "Match by", `match_organisation`
  "Organisation criteria", `match_named` "Named employees", `named_employees_more` "{names} +{count} more",
  `rule_employees_required` "Choose at least one current employee, not yourself", `past_employee_suffix` "(Past Employee)"
  only if no core key exists — reuse `general.past_employee` style if present)
- Test: `components/__tests__/AssignmentRuleDialog.spec.ts`, `AssignmentRuleList.spec.ts`

- [ ] Step 1: Jest: dialog in named mode posts `{empNumbers:[..], subunitIds:[], jobTitleMode:'ANY', jobTitleIds:[], locationIds:[]}`;
  organisation mode posts `empNumbers: null`; editing a named rule opens in named mode with chips (past employee suffix);
  list renders first 5 names + "+N more" across a 3-column cell.
- [ ] Step 2: Run, expect FAIL. Step 3: Implement. Step 4: Run, PASS; `yarn lint`.
- [ ] Step 5: Build frontend (`yarn build`), commit source + build separately (`feat(wfo): …`, `build: rebuild frontend …`).

### Task 4: Docs + test-server check

- [ ] Update `docs/fork-wfo.md` (table row, Assignment rules section, deploy note).
- [ ] Full Wfo PHPUnit + Jest wfo green; php-cs-fix (revert the 5 unrelated files).
- [ ] Commit `docs(wfo): named-employee assignment rules`.

**Final review:** independent whole-branch review.
