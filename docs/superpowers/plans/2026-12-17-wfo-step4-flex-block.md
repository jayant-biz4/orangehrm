# WFO Step 4: Flexible-Count and Block Policies Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Evaluate employees on FLEX policies (any *N* office days per week, month or quarter) and BLOCK policies (*N* days in planned blocks per month or quarter), so their results get period results, show on My WFO and the reports, and feed into the compliance report. Block-policy employees plan their blocks from My WFO, and WFO HR approves them.

**Architecture:**
- **Engine:** today FLEX and BLOCK days are never expected and get no period row (step 2a ruling 9).
  - Block days become expected (`expected = BLOCK`) from the APPROVED block plan in `EmployeeInputs`.
  - `PeriodBuilder` builds periods from the version's period (W, M or Q) instead of weeks only.
  - FLEX and BLOCK periods use pro-rata required, FLEX pace and BLOCK coverage (§5.2 step 9).
- **Block plans:** `ohrm_wfo_block_plan` + `ohrm_wfo_block_range`. `BlockPlanService` owns validation, the deadline, supersede and the status machine. It works under `WfoEmployeeLock`, evaluates after commit (`EvaluateAfterWriteTrait`), writes history and sends emails, like `ExceptionService`.
- **Screens:**
  - My WFO gets FLEX and BLOCK layouts; the BLOCK layout includes the plan editor.
  - Requests gets a "Block plans" tab.
  - Needs Setup gets two block reasons.
  - The compliance report counts FLEX and BLOCK by period (FR-9.4).

**Tech Stack:** PHP 8.2, Doctrine/DBAL 3, Vue 3 Options API + oxd, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md`:
- §4.2: `ohrm_wfo_block_plan`, `ohrm_wfo_block_range` (T-R33)
- §5.2: steps 2, 5, 9 (T-R15, T-R17, T-R22, T-R24)
- §6: `/my/block-plans`, `/block-plans`
- §7: My WFO BLOCK layout, Requests tabs
- §9: upload `Block start`
- §10: `wfo.blockplan.submitted`, `wfo.blockplan.decided`

Requirements: FR-2.2, FR-2.10 (block bullet), FR-3.4 (block start), FR-3.6, FR-3.7, FR-5.3, FR-5.6, FR-5.7, FR-6.2 (Block day), FR-7.1 (block days), FR-9.4, FR-10.1/10.2 (block plan emails), FR-11.1. Scenarios: S11, S12, S12a, S13, S17, S25, and the glossary pro-rata example.

**Branch:** `feat/wfo-evaluation`, after step 2b (HEAD `a9588467c`).

**Out of scope (step 5):** home town. Where §5.2 subtracts home-town days, step 4 subtracts nothing for home town. The Requests "Home town" tab comes in step 5.

## Global Constraints

- GPL header and the `Fork patch (WFO)` marker apply, as in earlier steps.
- Run `php-cs-fix` before each commit.
- Dates use Asia/Kolkata through `WfoClock`.
- Run one test suite at a time against the shared test DB.
- Lang values must be unique across all installer lang yaml files, because `LangStringHelper` matches by value across groups.
- `/my/*` (T-R26, T-R48):
  - looks records up by `(id, authUser.empNumber)`, and a mismatch → 404;
  - a user with no employee → 403;
  - `/my/block-plans` POST for an employee whose version on `periodStart` isn't BLOCK → 422.
- Self-decision is refused with 403 (T-R25). HR can't decide or enter a block plan for their own record.
- Every write runs under `WfoEmployeeLock` and evaluates after commit.
- A 422 carries the specific message in `error.message` (step 3 note).
- Mail does nothing when email isn't configured.
- `SchemaUpdate` stays idempotent: run twice → same rows, one menu item, one email row each.

## Decisions (rulings, binding)

1. **Work day** for block lengths and coverage means a full work-week day that isn't a full holiday for the employee's location (glossary). Half work-week days and half holidays count as work days.
2. **Pro rata** (Q5c, FR-5.10) for a FLEX or BLOCK period:
   - `total` = work-week days (full or half) in the period where the employee is employed, the module is on, the date is ≥ go-live, the version in force is this period's version, and there's no client posting.
   - `available` = `total` − full holidays − full-day leave (approved or pending) − half holidays/half-day leave when `half_day_excuses` is on.
   - `required` = floor(N × available ÷ total), and 0 when total is 0.
   - Glossary check: N=7, total=22, one holiday → 6.
3. **Partial periods:** a period is cut where the version in force changes (first assignment on joining/go-live, a version change, a move to FIXED or Exempt). Only the days under this version count in `total`. Version effective dates are period starts (FR-2.8), so cuts happen only at the first assignment and at moves between period lengths.
4. **FLEX:**
   - `achieved` = present work days in the period (corrections count). A presence that makes up an older FIXED miss still counts (T-R22).
   - FLEX days stay unexpected. Present days keep their `EXTRA` rows.
   - `pace` (only while IN_PROGRESS) = BEHIND when achieved < floor(required × availableSoFar ÷ available); otherwise ON_TRACK. `availableSoFar` counts available days up to asOf.
   - Status:
     - VIOLATION (V3) when the period has ended (end ≤ asOf), every day is final, and achieved < required;
     - COMPLIANT when it has ended, every day is final, and achieved ≥ required;
     - otherwise IN_PROGRESS.
5. **BLOCK expected days:** work-week days inside the ranges of the period's **APPROVED** plan, with `expected = BLOCK`. Holidays and leave inside a block stay expected and are excused by the existing excuse step (FR-5.7). No approved plan → no expected days.
6. **BLOCK windows:** a block-day miss's `window_end` = min(§5.2 window, end of the miss's period) (FR-5.3, Q19). For a monthly BLOCK policy that is the month end. Make-up candidates must therefore fall in the same period.
7. **BLOCK period:**
   - `required` = pro rata (ruling 2).
   - `coverage` = work days in approved ranges.
   - `achieved` = attended + made up block days; `excused` = excused block days.
   - Progress shown as (achieved + excused) of required (FR-5.7).
   - V1 = any block day ending VIOLATION.
   - V4 = (period ended and coverage < required), or (asOf > deadline date and no APPROVED plan).
   - Status:
     - VIOLATION on V1 or V4;
     - COMPLIANT when ended, all final and no violation;
     - otherwise IN_PROGRESS.
8. **No presence source:** a FLEX or BLOCK period with an obliged work day on or after `noPresenceSourceSince` is NOT_EVALUATED and never a VIOLATION. Same rule as FIXED days.
9. **Deadline date** = period start + `wfo.block_plan_deadline_days` − 1 (default 14 → the 14th day). It applies to monthly BLOCK periods too.
10. **Block plan rules** (FR-3.6, T-R33):
    - Statuses: `PENDING`, `APPROVED`, `REJECTED`, `CANCELLED`, `SUPERSEDED`.
    - At most one APPROVED and one PENDING plan per (emp, period start).
    - **Ranges:** one or more per plan. Each range has start ≤ end, lies inside the period, has ≥ `wfo.block_min_days` work days, and doesn't overlap another range of the plan.
    - **Coverage:** work days across the ranges must be ≥ the period's `required` from an in-memory evaluation that includes the submitted ranges (same path as `ExceptionService::evaluateInMemory`).
    - **Employee submits** (`/my/block-plans`):
      - for the current period on or before the deadline date, or for the next period;
      - every new range starts after today;
      - a replacement for an APPROVED plan must keep every block day before today from the approved plan, unchanged.
      - Submitting while a PENDING plan exists replaces it: the old one → CANCELLED.
    - **Employee cancels** only a PENDING plan, on or before the deadline date.
    - **After the deadline**, `/my` writes → 422 "The plan deadline for this period has passed. Ask WFO HR." (S25).
    - **HR decides** a PENDING plan:
      - Approve takes an optional comment, and sets the period's previous APPROVED plan → SUPERSEDED in the same transaction.
      - Reject needs a comment. The approved plan stays in force (FR-3.6).
    - **HR enters** a plan for an employee (`POST /block-plans`):
      - any period, ranges may be in the past, no deadline, `raised_by_hr = 1`;
      - range and coverage rules still apply;
      - the plan is saved as APPROVED at once, superseding the previous one and cancelling a PENDING one.
11. **Needs Setup** (FR-2.10, FR-3.6), from stored period results of each BLOCK employee's current period:
    - `BLOCK_PLAN_MISSING`: today > deadline date and no APPROVED plan;
    - `BLOCK_PLAN_SHORT`: an APPROVED plan with coverage < required, and today ≥ period end − 21 days.
12. **Exceptions:** an expected day is `SCHEDULED` **or** `BLOCK` (FR-7.1, Q11). The make-up date for a block miss must be ≤ its window end, which ruling 6 caps at the period end.
13. **Compliance report** (FR-9.4):
    - FIXED stays day-based.
    - FLEX/BLOCK periods add `required`, `achieved` (+ `madeUp` for BLOCK) and `excused` only for periods with `period_end` inside the range and `status` ≠ NOT_EVALUATED. A VIOLATION period adds 1 to `violations`.
    - A period ending after the range adds 1 to a new `inProgressPeriods` count and nothing else.
    - An employee with both FIXED and FLEX/BLOCK time in the range gets the sums.
14. **Daily report "why expected":** `Block` (existing key `wfo.expected_block`). "Block day x/N" numbering is deferred.
15. **Upload `Block start`** (FR-3.4, §9):
    - The column is optional. When set, the row's version on that date must be BLOCK.
    - HR enters an APPROVED plan (ruling 10, HR path) for the period containing the date. It has one range from that date over the next `required` work days of the period.
    - When the range would run past the period end → row error "The block does not fit in the period."
16. **History:** entity `block_plan` in `WfoHistoryService` records create, decision, cancel and supersede. The Requests panel shows it like exceptions.

## Review Focus

1. **An employee re-plans to dodge a past miss** (moves a missed block day into the future): refused. A replacement must keep past block days (Task 5 test `testReplacementMustKeepPastBlockDays`).
2. **A period that starts before go-live or the joining date** (first quarter after go-live 14 Dec 2026, joined 1 Feb): `total` counts only days from the later date, and `required` is pro-rated, not *N* (Task 3 test `testBlockFirstQuarterProRatedFromGoLive`, Task 4 test `testFlexMonthProRatedFromJoining`).
3. **A FIXED → FLEX change at a month start** with an open FIXED miss: one extra office day both makes up the miss and counts toward FLEX achieved (Task 4 test `testFixedToFlexDoubleCount`, T-R22).
4. **Two HR users decide the same pending plan at once:** the second gets 422 "already decided". The lock plus a status re-check inside it ensures at most one APPROVED plan (Task 5 test `testDecideTwiceRefused`).
5. **A monthly BLOCK miss on the 30th:** the window is capped at the month end, so a presence on the 2nd of the next month doesn't make it up (Task 3 test `testBlockWindowCappedAtPeriodEnd`).

---

### Task 1: Block plan schema, entities, DAO

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php`
  - tables `ohrm_wfo_block_plan` and `ohrm_wfo_block_range` per §4.2, plus `raised_by_hr` TINYINT default 0 and index (`emp_number`, `period_start`, `status`);
  - FKs: emp CASCADE, `replaces_plan_id` SET NULL, range `plan_id` CASCADE;
  - emails `wfo.blockplan.submitted` (HR) and `wfo.blockplan.decided` (employee) in `EMAILS`.
- Modify: `permission/api.yaml` (`apiv2_wfo_block_plans`: WfoHr CRUD, WfoViewer R; `apiv2_wfo_my_block_plans`: ESS CRUD) and `lang-string/wfo.yaml` (block plan statuses, Needs Setup reasons, page copy).
- Create:
  - `src/plugins/orangehrmWfoPlugin/entity/WfoBlockPlan.php` and `WfoBlockRange.php`;
  - `Dao/WfoBlockPlanDao.php`;
  - `Mail/templates/en_US/blockPlanSubmitted{Subject.txt,Body.html}.twig` and `blockPlanDecided{Subject.txt,Body.html}.twig`.
- Test: `test/Migration/SchemaUpdateTest.php`, `test/Dao/WfoBlockPlanDaoTest.php`, fixture `test/fixtures/WfoBlockPlanDao.yaml`.

**Interfaces:**
- Produces:
  - `WfoBlockPlan`:
    - constants `STATUS_PENDING|APPROVED|REJECTED|CANCELLED|SUPERSEDED`;
    - getters and setters for emp, periodStart, status, replacesPlan, note, raisedByHr, decidedBy, decidedAt, decisionComment, audit columns;
    - `getRanges(): Collection<WfoBlockRange>`, cascade persist.
  - `WfoBlockPlanDao`:
    - `getPlan(int $id, ?int $empNumber = null): ?WfoBlockPlan`;
    - `getActivePlan(int $empNumber, string $periodStart, string $status): ?WfoBlockPlan`;
    - `getPlanList(WfoBlockPlanSearchFilterParams $f): array`, `getPlanCount(...)`;
    - `getApprovedRanges(array $empNumbers): array<int, list<array{periodStart:string, from:string, to:string}>>`;
    - `savePlan(WfoBlockPlan): WfoBlockPlan`.
  - `Dto/WfoBlockPlanSearchFilterParams`: empNumber, status, periodStart; sort by periodStart desc then id desc.
  - `WfoMailer` event names `wfo.blockplan.submitted` and `wfo.blockplan.decided`.

- [ ] Test `SchemaUpdateTest::testBlockPlanTablesAndEmailsIdempotent`: `apply()` twice. Both tables exist; `ohrm_email` has exactly 1 row each for `wfo.blockplan.submitted` and `wfo.blockplan.decided`; `ohrm_data_group` has `apiv2_wfo_block_plans` and `apiv2_wfo_my_block_plans` once each.
- [ ] Test `WfoBlockPlanDaoTest`:
  - `getApprovedRanges([1,2])` returns only APPROVED plans' ranges, keyed by emp, ascending by `from`;
  - `getActivePlan(1,'2027-01-01','PENDING')` returns the pending one;
  - `getPlan(id, otherEmp)` → null.
- [ ] Run (`tev.sh "--filter 'SchemaUpdateTest|WfoBlockPlanDaoTest'"`) → FAIL. Implement. Run → PASS. Run `orangehrm:wfo:schema` on the dev DB, then `testdbev.sh`.
- [ ] Commit `feat(wfo): block plan tables, entities and DAO`.

### Task 2: Engine inputs carry approved block ranges

**Files:**
- Modify: `Evaluation/EmployeeInputs.php` (new last ctor arg `public readonly array $blockRanges = []`), `Evaluation/WfoInputLoader.php`, `Dao/WfoInputDao.php` (or reuse `WfoBlockPlanDao::getApprovedRanges`)
- Test: `test/Evaluation/WfoInputLoaderTest.php`, `test/Evaluation/EmployeeInputsBuilder.php` (`block(string $periodStart, string $from, string $to)`)

**Interfaces:**
- Consumes: `WfoBlockPlanDao::getApprovedRanges`.
- Produces: `EmployeeInputs::$blockRanges` = list of `['periodStart'=>, 'from'=>, 'to'=>]`, ascending; and `EmployeeInputsBuilder::block()`.

- [ ] Test `WfoInputLoaderTest::testLoadsApprovedBlockRangesOnly`: for an emp with one APPROVED plan (2 ranges) and one PENDING plan, `blockRanges` has 2 entries with the approved dates.
- [ ] FAIL → implement in the batch loader (one query per batch of 50, no N+1) → PASS.
- [ ] Commit `feat(wfo): load approved block ranges into engine inputs`.

### Task 3: Engine — BLOCK expected days, windows, periods

**Files:**
- Modify: `Evaluation/WfoEngine.php` (`buildCalendar`: BLOCK branch, `expected = BLOCK`), `Evaluation/MakeUpMatcher.php` (cap per ruling 6), `Evaluation/PeriodBuilder.php` (version-period grouping + BLOCK metrics), `Evaluation/EngineSupport.php` (pro-rata helpers shared with Task 4)
- Test: create `test/Evaluation/WfoEngineBlockTest.php`; modify `WfoEnginePeriodTest.php` (`testNoPeriodsForExemptPostingOrFlexWeeks` → drop FLEX from it)

**Interfaces:**
- Produces:
  - `EngineSupport::workDayCounts(EmployeeInputs $in, array $periodDays): array{total:int, available:int}` (ruling 2);
  - `EngineSupport::proRata(int $n, int $available, int $total): int`;
  - `EngineSupport::deadlineDate(EmployeeInputs $in, string $periodStart): string` (ruling 9);
  - `PeriodBuilder::build(EmployeeInputs $in, array $calendar, array $days, string $asOf, callable $isFinal): array` (gains `$in`; FIXED weeks unchanged).
- The calendar day carries `version` (with `period`, `scheduleType`, `requiredDays`, `id`), as today.

- [ ] Write the tests in `WfoEngineBlockTest` (Q policy, N=10, block_min_days 5, deadline 14, go-live 2026-12-14; dates in Q1 2027):
  - `testS11QuarterCompliantWithLeaveExcused`: approved blocks 11–15 Jan and 8–12 Mar; present on 9 of those days; full-day leave on the 10th. Asserts: rows `expected=BLOCK`, 9 ATTENDED, 1 EXCUSED/LEAVE; period `coverage=10`, `required=10`, `achieved=9`, `excused=1`, status COMPLIANT (asOf 2027-04-05, all final).
  - `testS12CoverageShortIsViolation`: approved block of 5 days only, all attended. Period VIOLATION at asOf 2027-04-05, `coverage=5`.
  - `testS17BlockMissMadeUpSameQuarter`: block day Wed 13 Jan missed; present Mon 25 Jan (not a block day). Jan 13 → MADE_UP, `makeupDay=2027-01-25`.
  - `testBlockWindowCappedAtPeriodEnd`: monthly BLOCK, N=5. Block 25–29 Jan 2027; miss Fri 29 Jan; present Tue 2 Feb. `windowEnd=2027-01-31`; Jan 29 ends VIOLATION once final; Feb 2 is EXTRA.
  - `testNoApprovedPlanAfterDeadlineIsViolation`: no plan, asOf 2027-01-15 → period VIOLATION, `coverage=0`. Same at asOf 2027-01-14 → IN_PROGRESS.
  - `testBlockFirstQuarterProRatedFromGoLive`: Q4 2026 with go-live 2026-12-14. `required` = floor(10 × available ÷ total), where total = work-week days 14–31 Dec; assert the exact number for the test's work week and holidays.
  - `testBlockNoPresenceSourceNotEvaluated`: `noPresenceSourceSince` inside the quarter → period NOT_EVALUATED, no VIOLATION.
- [ ] Run (`tev.sh "--filter 'WfoEngine'"`) → FAIL. Implement. Run the whole Evaluation group → PASS, including the existing FIXED and invariant tests unchanged.
- [ ] Commit `feat(wfo): evaluate block policies`.

### Task 4: Engine — FLEX periods

**Files:**
- Modify: `Evaluation/PeriodBuilder.php`
- Test: create `test/Evaluation/WfoEngineFlexTest.php`; add FLEX to `WfoEngineInvariantTest` (period sums: `achieved` = count of present work days in period)

**Interfaces:**
- Consumes: Task 3's `EngineSupport::workDayCounts`/`proRata` and `PeriodBuilder::build` signature.

- [ ] Tests:
  - `testGlossaryProRata`: monthly FLEX N=7; a 22-work-day month with 1 full holiday → `required=6`.
  - `testS13MonthlySixOfSevenIsViolation`: no holidays, 6 office days, month ended and final → VIOLATION, `achieved=6`, `required=7`.
  - `testFlexCompliantAndOnTrack`: 7 office days → COMPLIANT after the end. Mid-month with achieved ≥ the pace target → IN_PROGRESS + ON_TRACK.
  - `testFlexBehindPace`: day 15 of a 22-work-day month, `available` 22, 11 available days so far, required 7 → target floor(7×11÷22)=3; achieved 2 → BEHIND.
  - `testFlexMonthProRatedFromJoining`: joined on the 11th work day of a 22-day month → total=12, required=floor(7×12÷22)=3.
  - `testFixedToFlexDoubleCount`: FIXED until 31 Jan with a miss on Thu 28 Jan; FLEX monthly from 1 Feb; present Mon 1 Feb. Jan 28 MADE_UP with `makeupDay=2027-02-01`, and the Feb period `achieved` includes 1 Feb.
  - `testFlexPresenceOnHolidayNotCounted`: present on a full holiday → not in `achieved`.
  - `testWeeklyFlex`: W FLEX N=2 → one period per week, required pro-rated by holidays.
- [ ] FAIL → implement → whole Evaluation group PASS.
- [ ] Commit `feat(wfo): evaluate flexible-count policies`.

### Task 5: BlockPlanService and APIs

**Files:**
- Create:
  - `Service/BlockPlanService.php`;
  - `Api/WfoMyBlockPlanAPI.php` (`/api/v2/wfo/my/block-plans`, GET list, POST, PUT `{id, action:"cancel"}`);
  - `Api/WfoBlockPlanAPI.php` (`/api/v2/wfo/block-plans`, GET paged with empNumber/status filters, POST enter, PUT `{id, action:"approve"|"reject", comment}`);
  - `Api/Model/WfoBlockPlanModel.php` (id, empNumber, employee name, periodStart, periodEnd, deadlineDate, status, ranges[{from,to,workDays}], coverage, required, note, raisedByHr, decidedBy name, decidedAt, decisionComment, replacesPlanId).
- Modify: `config/routes.yaml`, `config/WfoPluginConfiguration.php` (service), `Service/WfoHistoryService.php` (`ENTITY_BLOCK_PLAN = 'block_plan'`), `Mail/WfoMailer.php` + `WfoMailProcessor.php` (detail keys `periodStart`, `ranges`, `status`, `comment`)
- Test: `test/Service/BlockPlanServiceTest.php`, `test/Api/WfoMyBlockPlanAPITest.php`, `test/Api/WfoBlockPlanAPITest.php`

**Interfaces:**
- Consumes: Task 1 DAO/entities; `EvaluationService` in-memory evaluation with an override for block ranges. Add `EvaluationService::evaluateInMemory(int $empNumber, string $from, string $to, ?array $blockRangesOverride = null)` if absent. `ExceptionService` already has a private one, so lift it into `EvaluationService` and make `ExceptionService` call it.
- Produces:
  - `BlockPlanService::submit(int $empNumber, string $periodStart, array $ranges, ?string $note): WfoBlockPlan`;
  - `cancel(int $empNumber, int $id): WfoBlockPlan`;
  - `decide(int $id, string $action, ?string $comment): WfoBlockPlan`;
  - `enter(int $empNumber, string $periodStart, array $ranges, ?string $note): WfoBlockPlan`;
  - `getPeriodInfo(int $empNumber, string $periodStart): array{periodEnd, deadlineDate, required, blockMinDays}` (for My WFO).

- [ ] Service tests (ruling 10 values):
  - `testS12aShortRangeRefused`: a 3-day range → 422 message containing "at least 5 work days".
  - `testCoverageBelowRequiredRefused`.
  - `testRangeOutsidePeriodRefused`.
  - `testOverlappingRangesRefused`.
  - `testS25AfterDeadlineRefusedForEmployeeButHrCanEnter`: submit on 2027-01-18 for Q1 → 422 "The plan deadline for this period has passed. Ask WFO HR."; `enter()` by HR → APPROVED.
  - `testRangeStartingTodayOrEarlierRefusedForEmployee`.
  - `testReplacementMustKeepPastBlockDays`.
  - `testSecondSubmitCancelsPending`.
  - `testApproveSupersedesPreviousApproved`: the old plan → SUPERSEDED, the new → APPROVED, in one transaction.
  - `testRejectNeedsCommentAndKeepsApproved`.
  - `testDecideTwiceRefused`.
  - `testSelfDecisionRefused` (403).
  - `testNotBlockPolicyRefused` (422).
  - `testWritesHistoryAndQueuesEmails`: submit → 1 `wfo.blockplan.submitted`; decide → 1 `wfo.blockplan.decided`.
  - `testEvaluatesAfterCommit`: approving creates BLOCK day rows.
- [ ] API tests:
  - `/my/block-plans` GET returns only own plans; PUT cancel of another employee's id → 404; no employee → 403.
  - `/block-plans`: ESS → 403; WfoViewer GET 200, PUT 403.
- [ ] FAIL → implement → `tev.sh "--group Wfo"` PASS. Run `php-cs-fix`.
- [ ] Commit `feat(wfo): block plans service and API`.

### Task 6: Exceptions on block days and Needs Setup reasons

**Files:**
- Modify: `Service/ExceptionService.php` (`isExpectedDay`, make-up window lookup and make-up-date check accept `EXPECTED_BLOCK`), `Dao/WfoExceptionDao.php` (`getExpectedDatesWithoutActiveException` includes BLOCK), `Dao/WfoNeedsSetupDao.php` (`BLOCK_PLAN_MISSING`, `BLOCK_PLAN_SHORT` per ruling 11), `src/client/src/orangehrmWfoPlugin/pages/NeedsSetup.vue` (labels), lang strings
- Test: `test/Service/ExceptionServiceTest.php`, `test/Dao/WfoNeedsSetupDaoTest.php`

- [ ] Tests:
  - `testApplyOnBlockDayAllowed`.
  - `testBlockMakeupDateMustBeInSamePeriod`: a make-up date in the next quarter → 422 (the window message).
  - `testNeedsSetupBlockPlanMissingAfterDeadline`: on 2027-01-15, no plan → reason; on 2027-01-14 → none.
  - `testNeedsSetupBlockPlanShortThreeWeeksBeforeEnd`: coverage 5 < required 10 → reason on 2027-03-10, none on 2027-03-09.
- [ ] FAIL → implement → PASS (Wfo group). Jest for NeedsSetup if its spec checks labels.
- [ ] Commit `feat(wfo): exceptions on block days and block Needs Setup reasons`.

### Task 7: Compliance report and My summary for FLEX/BLOCK

**Files:**
- Modify:
  - `Dao/WfoComplianceDao.php` + `Service/ComplianceReportService.php` (ruling 13; new `inProgressPeriods`);
  - `Api/Model` for compliance rows; CSV columns in `WfoCsvExportController` (add `In progress periods`);
  - `Api/WfoMySummaryAPI.php` (`toPeriod` adds `coverage`, `pace`, `scheduleType`; adds `blockPlans` for the current and next period: approved and pending plan models from Task 5 plus `getPeriodInfo`).
- Test: `test/Service/ComplianceReportServiceTest.php`, `test/Api/WfoMySummaryAPITest.php`

- [ ] Tests:
  - `testFlexPeriodsEndingInRangeCounted`: two monthly FLEX periods ending in range (required 7 and 6; achieved 7 and 4; second VIOLATION) → required 13, attended 11, violations 1.
  - `testPeriodEndingAfterRangeOnlyInProgress`.
  - `testMixedFixedThenFlexSummed`.
  - `testNotEvaluatedPeriodIgnored`.
  - `testMySummaryBlockFields`: BLOCK employee → `currentPeriod.coverage`, `blockPlans.current.approved.ranges`, `blockPlans.current.deadlineDate`.
- [ ] FAIL → implement → PASS (Wfo group).
- [ ] Commit `feat(wfo): FLEX and BLOCK in compliance report and My summary`.

### Task 8: My WFO FLEX and BLOCK layouts with plan editor

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/pages/MyWfo.vue`
- Create: `components/BlockPlanEditor.vue`, `components/__tests__/BlockPlanEditor.spec.ts`
- Modify: `pages/__tests__/MyWfo.spec.ts`; lang strings

**Interfaces:**
- Consumes: Task 7 `/my/summary` shape; Task 5 `/my/block-plans` POST `{periodStart, ranges:[{from,to}], note}` and PUT `{id, action:"cancel"}`.

- [ ] Jest:
  - FLEX: the period card shows "x of required" and the pace label (On track / Behind) while in progress.
  - BLOCK:
    - the period card shows coverage, and progress (achieved+excused) of required;
    - the approved plan's ranges are listed;
    - a pending plan shows "Awaiting approval" with Cancel;
    - "Plan blocks" or "Change plan" opens the editor only on or before `deadlineDate` (otherwise the text "The plan deadline has passed. Ask WFO HR.");
    - the editor adds and removes ranges and shows each range's work days and the total against required;
    - Submit POSTs the exact body and reloads;
    - a 422 shows `error.message`.
  - The next period's plan can be submitted too.
- [ ] FAIL → implement → `yarn jest` (WFO) PASS, eslint, `yarn build`.
- [ ] Commits `feat(wfo): My WFO flexible and block layouts` and `build: rebuild frontend for WFO block plans`.

### Task 9: Requests "Block plans" tab and daily report label

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/pages/Requests.vue` (tabs "Exceptions" | "Block plans", each with its pending-count badge, T-R41), `pages/DailyReport.vue` (confirm `wfo.expected_block` renders "Block")
- Create: `components/BlockPlanList.vue`, `components/BlockPlanDecisionDialog.vue`, `components/BlockPlanEntryDialog.vue` (HR enters for an employee; reuses `BlockPlanEditor`), specs under `components/__tests__/`

- [ ] Jest:
  - The tabs switch lists; badges show PENDING counts.
  - The Block plans list shows employee, period, ranges, coverage/required and status; PENDING first.
  - Approve and Reject are visible only for `isHr` and never on the user's own row (`authEmpNumber`). Reject requires a comment.
  - "Enter plan" (HR) POSTs `/block-plans` `{empNumber, periodStart, ranges, note}`.
  - The history panel opens with entity `block_plan`.
- [ ] FAIL → implement → Jest PASS, eslint, `yarn build`.
- [ ] Commits `feat(wfo): block plans on the Requests page` and `build: rebuild frontend for the block plans tab`.

### Task 10: Upload `Block start` column

**Files:**
- Modify: `Service/ScheduleUploadReader.php` (column `Block start`, optional), `Service/ScheduleUploadService.php` (ruling 15, through `BlockPlanService::enter` in dry-run validation and on save), `Controller/File/ScheduleTemplateController.php` (template header)
- Test: `test/Service/ScheduleUploadServiceTest.php`, `test/Service/ScheduleUploadReaderTest.php`

- [ ] Tests:
  - `testBlockStartCreatesApprovedPlan`: BLOCK Q N=10, start 2027-02-01 → APPROVED plan with one range 2027-02-01..(10th work day).
  - `testBlockStartOnNonBlockPolicyRowError`.
  - `testBlockStartNotFittingPeriodRowError`: start 2027-03-25 → "The block does not fit in the period."
  - Reader: the template has `Block start` after `Weekdays`; old files without the column still parse.
- [ ] FAIL → implement → PASS (Wfo group).
- [ ] Commit `feat(wfo): block start column in schedule upload`.

### Task 11: Docs

- [ ] Update `docs/fork-wfo.md`:
  - FLEX/BLOCK evaluation (rulings 2–9);
  - block plans (rules, deadline, APIs, emails);
  - the Needs Setup reasons;
  - compliance counting;
  - the upload column;
  - schema + rollback rows for the two tables, data groups and emails;
  - Files.
- [ ] Remove "FLEX and BLOCK versions are not evaluated yet" and "Not yet: the block start column".
- [ ] `git add -f docs/fork-wfo.md`. Commit `docs(wfo): flexible and block policies`.
