# WFO Home-Town Periods Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Employees apply for (and WFO HR records) home-town periods; only WFO HR decides; approved periods excuse expected office days; HR/Viewers see all, supervisors see direct reportees read-only.

**Architecture:** New entity `WfoHometownRequest` (table `ohrm_wfo_hometown_request`) with `HometownService` holding every rule, two REST endpoints (HR/viewer/supervisor list + decisions; employee "my" list + apply/cancel) and two attachment endpoints reusing `AttachmentService` with owner type `HOMETOWN`. The engine reads approved periods like client postings and excuses expected days with `REASON_HOMETOWN`. Vue: a "Home town" tab on WFO › Requests and an "Other requests" link on My WFO.

**Tech Stack:** PHP 8.2, Doctrine ORM 2, OrangeHRM REST v2 endpoints, Vue 3 (oxd components), PHPUnit 9, Jest.

**Spec:** `docs/superpowers/specs/2026-12-28-wfo-hometown-design.md` (requirements FR-8.x / FR-10.x in `docs/superpowers/specs/2026-12-12-wfo-requirements.md`).

## Global Constraints

- All new PHP/Vue files carry the GPL header and the `Fork patch (WFO)` marker used by sibling files.
- Table `ohrm_wfo_hometown_request`, created idempotently in `installer/Migration/Fork/Wfo/SchemaUpdate.php` (`orangehrm:wfo:schema`); employee FK `ON DELETE CASCADE` (purge), user FKs `SET NULL`, audit columns via `createWithAuditColumns`.
- Statuses exactly `PENDING`, `APPROVED`, `REJECTED`, `CANCELLED`; source `EMPLOYEE` or `HR`.
- `home_town` max 100 chars, required; `reason` required, max 5000 chars; decision comment max 1000, required to reject.
- Up to 5 documents per request, PDF/JPG/PNG, size limit from settings (reuse `AttachmentService` checks).
- Only WFO HR decides, records, ends early; HR never acts on their own request (403, as `assertNotOwnRecord`).
- Read-only visibility: WfoHr and WfoViewer see all; any other user sees requests of employees who report **directly** to them (`hs_hr_emp_reportto.erep_sup_emp_number = me`), never the chain.
- Documents readable only by applicant, WfoHr, WfoViewer (existing `WfoAttachmentController::canRead`); supervisors see file names only.
- Employee apply refused (403) when `wfo.hometown_visibility` is `approvers_only`.
- Pending never excuses. Approved period excuses expected FIXED days, future ones included (not `NOT_YET`); holiday/leave/waived keep their own reason; checked before pending leave.
- BLOCK policy on any day of the range → 422 for both apply and record (Q21).
- Back-dating: employee ≤ `exception_backdate_days` (existing setting) before today; HR any date ≥ go-live.
- Warning (non-blocking) when approved range > `wfo.hometown_warn_days` calendar days.
- Lang strings: new values must be unique across all groups (`LangStringHelper` matches by value).
- Run `php devTools/core/console.php php-cs-fix` before each commit, then `git checkout -- src/plugins/orangehrmAttendancePlugin src/plugins/orangehrmTimePlugin` (unrelated files it touches).
- Never run two PHPUnit runs at once (shared test DB).
- Tests: `.superpowers/rel/run.sh "cd .. && php src/vendor/bin/phpunit --testsuite Wfo [--filter X]"`; after schema/permission changes first `.superpowers/rel/run.sh "php ../bin/console orangehrm:wfo:schema && cd .. && php devTools/core/console.php i:create-test-db -p root --dump-options=--ssl=0"`. Jest: `cd src/client && npx jest src/orangehrmWfoPlugin`.
- Commits: Conventional Commits, scope `wfo`, ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Frontend build (`yarn build` in `src/client`) committed separately as `build: …`.

## Review Focus

1. A supervisor whose own reportee is also a supervisor must not see that reportee's team (chain leak) — Task 4 test `testSupervisorSeesDirectReporteesOnly`.
2. Two overlapping requests submitted at once must not both become active — overlap check runs inside `WfoEmployeeLock` — Task 3 test `testOverlapRefusedForPendingAndApproved`.
3. Approving a period that contains PENDING/APPROVED exceptions and a named make-up date of an outside exception — Task 3 test `testApproveCancelsExceptionsAndReleasesMakeups`.
4. End early to a date before `from_date` makes it CANCELLED and re-requires the days — Task 3 test `testEndEarlyBeforeStartCancels`.
5. Exception apply/raise on a date inside an approved period, and a make-up date inside one — Task 3 test `testExceptionRefusedInsideApprovedPeriod`.

---

### Task 1: Table, entity, DAO, permissions, emails seed

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/entity/WfoHometownRequest.php`
- Create: `src/plugins/orangehrmWfoPlugin/Dao/WfoHometownDao.php`
- Create: `src/plugins/orangehrmWfoPlugin/Dto/WfoHometownSearchFilterParams.php`
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (table step, `EMAILS`)
- Modify: `installer/Migration/Fork/Wfo/permission/api.yaml`, `permission/screen.yaml`
- Test: `src/plugins/orangehrmWfoPlugin/test/Dao/WfoHometownDaoTest.php`, update `test/Migration/SchemaUpdateTest.php` counts

**Interfaces:**
- Produces: entity `WfoHometownRequest` with constants `STATUS_PENDING|APPROVED|REJECTED|CANCELLED`, `ACTIVE_STATUSES = [PENDING, APPROVED]`, `SOURCE_EMPLOYEE|HR`; getters/setters for every column in the spec's Data table (`consulted` as `?int[]` JSON).
- Produces: `WfoHometownDao::save(WfoHometownRequest): WfoHometownRequest`, `find(int $id): ?WfoHometownRequest`, `getRequests(WfoHometownSearchFilterParams): array`, `getRequestCount(WfoHometownSearchFilterParams): int`, `getActiveOverlapping(int $empNumber, string $from, string $to, ?int $excludeId): array`, `getApprovedPeriodsOf(int[] $empNumbers): array<int, array{from:string,to:string}[]>`.
- Produces: filter params `empNumber`, `empNumbers` (?int[] scope; `[]` = none visible), `status`, `fromDate`, `toDate` (overlap of range), `locationId`; sort newest `from_date` first, pending first when `pendingFirst`.
- Produces: data groups `apiv2_wfo_hometown_requests` (WfoHr r/c/u, WfoViewer r, Supervisor r), `apiv2_wfo_hometown_request_attachments` (WfoHr r/c/d, WfoViewer r, Supervisor r), `apiv2_wfo_my_hometown_requests` (ESS r/c/u), `apiv2_wfo_my_hometown_request_attachments` (ESS r/c/d); screen `viewRequests` also granted to `Supervisor` read.
- Produces: emails `wfo.hometown.submitted` (recipient `hr`) and `wfo.hometown.decided` (recipient `employee`) with twig templates under `Mail/templates/en_US/hometown*`.

- [ ] **Step 1:** Write `WfoHometownDaoTest`: `testOverlapFindsPendingAndApprovedOnly` (REJECTED/CANCELLED ignored, `excludeId` honoured, touching ranges `to = from-1` don't overlap), `testApprovedPeriodsOf` (only APPROVED, from/to `Y-m-d`), `testScopeEmptyListReturnsNothing`, `testFilterByRangeAndStatus`. Use fixtures in `test/fixtures/` style of `WfoEmployeeSetupDaoTest`.
- [ ] **Step 2:** Run it; expect FAIL (class not found).
- [ ] **Step 3:** Implement entity (Doctrine annotations like `WfoException`), filter params, DAO, the `createHometownRequestTable()` step called from `apply()`, permissions, emails + templates (subject/body like the exception ones; body variables: employee name, from, to, home town, status, comment, cancelled dates list).
- [ ] **Step 4:** Rebuild test DB (Global Constraints command); run `--filter 'WfoHometownDaoTest|SchemaUpdateTest|WfoApiPermissionTest'`; expect PASS (adjust count assertions in `SchemaUpdateTest` to the new data-group/email totals).
- [ ] **Step 5:** php-cs-fix, commit `feat(wfo): home-town request table, entity and DAO`.

### Task 2: Engine excuses approved periods

**Files:**
- Modify: `Evaluation/EmployeeInputs.php` (new trailing ctor param `public readonly array $hometown = []`, `[['from','to']]`)
- Modify: `Evaluation/WfoInputLoader.php` (load via `WfoHometownDao::getApprovedPeriodsOf`)
- Modify: `Evaluation/WfoEngine.php` (`evaluateDay`, new `isHometown(EmployeeInputs, string): bool`)
- Modify: `Evaluation/MakeUpMatcher.php` (`windowEnd`)
- Modify: `test/Evaluation/EmployeeInputsBuilder.php` (`hometown(string $from, string $to): self`)
- Test: `test/Evaluation/WfoEngineHometownTest.php`

**Interfaces:**
- Consumes: `WfoHometownDao::getApprovedPeriodsOf` (Task 1).
- Produces: day rows with `status = EXCUSED`, `reason = HOMETOWN` for expected days inside an approved period without presence.

Engine order in `evaluateDay` for an expected day: presence → attended (unchanged); else if `date > asOf`: hometown → EXCUSED/HOMETOWN, otherwise NOT_YET; else `applyExcuse` with hometown inserted after the waived check and before pending leave.

- [ ] **Step 1:** Write tests: `testExpectedDayInPeriodExcusedHometown`, `testFutureDayInPeriodExcusedNotNotYet`, `testHolidayInPeriodKeepsHolidayReason`, `testFullLeaveInPeriodKeepsLeaveReason`, `testAttendedInPeriodStaysAttended`, `testUnscheduledOfficeDayInPeriodIsExtraAndMakesUp`, `testPeriodExtendsMakeupWindow` (S21: miss Tue 2027-01-05, period 2027-01-11..15, makeup_weeks 2 → window end moves by 5 work days), `testPendingLeaveInPeriodIsHometown`.
- [ ] **Step 2:** Run `--filter WfoEngineHometownTest`; expect FAIL.
- [ ] **Step 3:** Implement. In `MakeUpMatcher::windowEnd` count a work day when `$day['posting'] || $this->isWholeDayOff($in, $date) || $this->isHometown($in, $date)` (shared helper may live in `EngineSupport::inHometown(EmployeeInputs, string): bool`, used by both).
- [ ] **Step 4:** Run full `Wfo` suite; expect PASS (existing engine invariant tests included).
- [ ] **Step 5:** Commit `feat(wfo): approved home-town periods excuse office days`.

### Task 3: HometownService (rules, side effects, mails) + exception guard

**Files:**
- Create: `Service/HometownService.php`, `Traits/Service/HometownServiceTrait.php`
- Modify: `Service/ExceptionService.php` (refuse date / make-up date inside an approved period)
- Modify: `Mail/WfoMailer.php` (`queueHometownSubmitted`, `queueHometownDecided`), `Mail/WfoMailProcessor.php` if replacements need the new details
- Test: `test/Service/HometownServiceTest.php`, add case to `test/Service/ExceptionServiceTest.php`

**Interfaces:**
- Consumes: Task 1 DAO/entity.
- Produces:
  - `apply(int $empNumber, array $data): WfoHometownRequest` — employee; `$data` keys `fromDate`, `toDate`, `homeTown`, `reason`.
  - `record(int $empNumber, array $data, ?array $consulted): WfoHometownRequest` — HR; APPROVED at once with side effects.
  - `decide(int $id, string $decision /* APPROVED|REJECTED */, ?string $comment, ?string $fromDate, ?string $toDate, ?array $consulted): WfoHometownRequest`.
  - `endEarly(int $id, string $newToDate, ?string $comment): WfoHometownRequest`.
  - `cancel(int $id, ?string $reason, bool $byHr): WfoHometownRequest`.
  - `preview(int $empNumber, string $from, string $to, ?int $excludeId): array{exceptions: string[], makeups: string[], warn: bool, workDays: int}` — dates of exceptions that approval would cancel, make-up dates it would release, warning flag.
  - `getOwnRequest(int $id): WfoHometownRequest`, `getRequest(int $id): WfoHometownRequest` (404 if missing).
- Error mapping: validation → `InvalidParamException` (422); not allowed (own record, setting `approvers_only`, wrong status) → `ForbiddenException` (403) — match `ExceptionService`.

Rules exactly as the spec's "Rules" section. All writes for one employee inside `WfoEmployeeLock::run($empNumber, …)`; overlap re-checked inside the lock. Approval/record/end/cancel of an approved period re-evaluate the employee from the affected start date the same way `PostingUploadService::evaluateSaved` / `ClientPostingService` do. Each change writes a `WfoHistoryService` row (entity type `hometown`, old/new snapshot). Cancelled exceptions use the existing `ExceptionService` cancellation path with system reason "Covered by home-town period" and are not mailed individually; released make-ups set `makeupDate = null` on APPROVED_MAKEUP exceptions dated outside the period, with history. One `queueHometownDecided` mail carries `cancelledDates` and `releasedDates`.

- [ ] **Step 1:** Write `HometownServiceTest`: `testApplyCreatesPendingAndMailsHr`, `testApplyRefusedWhenSettingApproversOnly`, `testApplyBackdateLimit`, `testRecordBeforeGoLiveRefused`, `testOverlapRefusedForPendingAndApproved`, `testBlockPolicyRefused`, `testApproveCanShortenButNotExtend`, `testRejectNeedsComment`, `testHrCannotDecideOwn`, `testApproveCancelsExceptionsAndReleasesMakeups`, `testEndEarlyBeforeStartCancels`, `testEndEarlyReevaluates`, `testEmployeeCancelApprovedOnlyBeforeStart`, `testPreviewWarnsOverWarnDays`, `testReasonAndHomeTownLimits`. In `ExceptionServiceTest`: `testExceptionRefusedInsideApprovedPeriod` (date and make-up date).
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run full `Wfo` suite; expect PASS.
- [ ] **Step 5:** Commit `feat(wfo): home-town request rules and decisions`.

### Task 4: Visibility scope and REST endpoints

**Files:**
- Create: `Api/WfoHometownRequestAPI.php`, `Api/WfoMyHometownRequestAPI.php`, `Api/WfoHometownAttachmentAPI.php`, `Api/WfoMyHometownAttachmentAPI.php`, `Api/WfoHometownPreviewAPI.php`, `Api/Model/WfoHometownRequestModel.php`
- Modify: `Service/AttachmentService.php` (generalise to owner type HOMETOWN: `getHometownAttachments`, `addHometownAttachment`, `deleteHometownAttachments`; pending-only for employee edits, HR may add on any non-final)
- Modify: `Dao/WfoHometownDao.php` (`getDirectReporteeEmpNumbers(int $supervisorEmpNumber): int[]`, active employees only)
- Modify: `config/routes.yaml`
- Test: `test/Api/WfoHometownRequestAPITest.php`, `test/Api/WfoMyHometownRequestAPITest.php`, `test/Api/WfoHometownAttachmentAPITest.php`

**Interfaces:**
- Consumes: Task 3 service.
- Routes: `GET|POST /api/v2/wfo/hometown-requests`, `GET|PUT /api/v2/wfo/hometown-requests/{id}` (PUT body `action` = `APPROVE|REJECT|END|CANCEL` + fields), `GET /api/v2/wfo/hometown-preview?empNumber&fromDate&toDate&excludeId`, `GET|POST|DELETE /api/v2/wfo/hometown-requests/{requestId}/attachments`; `GET|POST /api/v2/wfo/my/hometown-requests`, `GET|PUT /api/v2/wfo/my/hometown-requests/{id}` (PUT `action=CANCEL`), `GET|POST|DELETE /api/v2/wfo/my/hometown-requests/{requestId}/attachments`. Preview is also reachable by the employee for their own dates (`/api/v2/wfo/my/hometown-preview`), same data group as "my".
- Scope rule (in the HR API's `getAll`/`getOne`): WfoHr or WfoViewer → no restriction; otherwise `empNumbers = getDirectReporteeEmpNumbers(authEmp)`; a request outside scope → 404.
- Model fields: `id, employee{empNumber, firstName, lastName, employeeId, terminationId}, requestedFrom, requestedTo, fromDate, toDate, workDays, homeTown, reason, status, source, consulted[{empNumber, firstName, lastName}], decisionComment, decidedBy{…}, decidedAt, createdAt, attachmentCount`.

- [ ] **Step 1:** Write API tests: `testSupervisorSeesDirectReporteesOnly` (A→B→C chain: A sees B's request, not C's), `testViewerSeesAll`, `testViewerCannotDecide` (403), `testSupervisorGetOneOutsideScope404`, `testHrRecordAndDecide`, `testMyApplyAndCancel`, `testMyApplyApproversOnly403`, `testSupervisorSeesAttachmentNamesButFileRoute404` (via `WfoAttachmentController`).
- [ ] **Step 2:** Run; expect FAIL.
- [ ] **Step 3:** Implement with OpenAPI annotations like `WfoExceptionAPI`.
- [ ] **Step 4:** Rebuild test DB, run full `Wfo` suite; expect PASS.
- [ ] **Step 5:** Commit `feat(wfo): home-town request API`.

### Task 5: Vue screens

**Files:**
- Create: `src/client/src/orangehrmWfoPlugin/components/HometownTab.vue`, `HometownDetail.vue` (view + decide/end/cancel), `HometownRecord.vue` (HR record dialog), `HometownApply.vue` (employee form), `MyHometownRequests.vue`
- Modify: `pages/Requests.vue` (tabs Exceptions / Home town; supervisor-only users see only Home town), `pages/MyWfo.vue` ("Other requests" link when `hometownVisible`; list below), `Controller/RequestsController.php` (props `is-viewer`, `can-see-exceptions`)
- Modify: lang strings in `installer/Migration/Fork/Wfo/lang-string/*`
- Test: Jest specs under `components/__tests__/` for `HometownTab` (HR sees Record button, supervisor doesn't), `HometownDetail` (reject requires comment; decision controls hidden for non-HR; warning shown), `HometownApply` (preview warning listing exception dates).

**Interfaces:**
- Consumes: Task 4 routes and model.
- Layout follows the mockups (`hometown-screens.html`) and existing `Requests.vue`/`ExceptionDetail.vue` patterns; consulted field uses `WfoEmployeeAutocomplete` (multiple).

- [ ] **Step 1:** Write Jest specs; run; expect FAIL.
- [ ] **Step 2:** Implement components and wiring.
- [ ] **Step 3:** Jest PASS; `yarn build` succeeds; PHP `Wfo` suite still PASS (controller props test if one exists).
- [ ] **Step 4:** Commit `feat(wfo): home-town screens`, then `build: rebuild frontend for home-town periods`.

### Task 6: Docs

**Files:** Modify `docs/fork-wfo.md` (Home town section: who sees what, rules, endpoints, data groups, setting).

- [ ] **Step 1:** Write the section; commit `docs(wfo): home-town periods`.
