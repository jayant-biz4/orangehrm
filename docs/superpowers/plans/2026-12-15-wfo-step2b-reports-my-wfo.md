# WFO Step 2b: Daily Report, My WFO and Corrections UI Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show the evaluation results: a daily report for WFO HR and viewers (with CSV and HR corrections), and each employee's own days and weekly summary on My WFO.

**Architecture:** `ReportService` reads stored day rows (step 2a) and overlays live presence and corrections for non-final dates (T-R11). REST endpoints serve the pages; a shared `CsvWriter` serves the export. Pages follow the existing WFO page pattern (controller + `routes.yaml` + `client/src/orangehrmWfoPlugin/index.ts`).

**Tech Stack:** PHP 8.2, Doctrine, Vue 3 (Options API) + oxd, Jest, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md` §5.3 (live overlay), §6 (`/reports/daily`, `/my/summary`, `/my/days`, `/corrections`, file routes, CSV rules T-R28), §7 (pages); requirements FR-3.8, FR-4.5, FR-6.1–6.5, FR-9.7.

**Depends on:** step 2a (`docs/superpowers/plans/2026-12-15-wfo-step2a-evaluation-engine.md`) merged into `feat/wfo-evaluation`: tables `ohrm_wfo_day_result`/`ohrm_wfo_period_result`/`ohrm_wfo_correction`, `WfoDayResult`/`WfoPeriodResult` constants, `EvaluationService::getAsOf()`, `WfoInputLoader` presence rules, `/api/v2/wfo/corrections`. Continue on `feat/wfo-evaluation`.

## Global Constraints

- Same as step 2a's Global Constraints (headers, `Fork patch (WFO)`, `php-cs-fix`, Asia/Kolkata dates, one test run at a time).
- Authorization only via data groups granted to roles (spec §8): `/reports/daily` → WfoHr, WfoViewer; `/my/*` → ESS; corrections → WfoHr.
- `/my/*` reads only `authUser.empNumber`; a user with no employee → 403 (T-R48).
- CSV (T-R28): UTF-8 BOM, every cell quoted, a cell starting with `=` `+` `-` `@` TAB or CR is prefixed with `'`.
- File routes are under `/wfo/...`, extend `AbstractFileController`, check access in the controller (T-R9), and send `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`.
- Status labels come from the `wfo.status_*` lang strings added in step 2a Task 1.
- Pages say "Results update nightly" (spec §5.3) where stored results are shown.

## Decisions (rulings, binding)

1. **Live overlay** (spec §5.3) applies to dates after `EvaluationService::getAsOf()` and to non-final stored rows. Corrections win. Present by a presence source → `ATTENDED` (or `ATTENDED_MANUAL` for a correction). Otherwise: a date ≤ asOf keeps its stored status; a later date shows `NOT_YET`. Leave and holidays are never queried live.
2. **Daily report rows** = stored rows of that date with `expected` ≠ `NONE` (tab "Expected"), or `status` = `EXTRA` (tab "Present, not expected"). "Why expected" = `Scheduled` in step 2 (Block and Make-up come with steps 3–4). Location, sub-unit and job title are the row's snapshots; the policy is the version's policy name.
3. **Totals** (FR-6.4) count the filtered Expected tab: expected, attended (incl. manual), excused (incl. pending), missed (`MISSED_OPEN` + `VIOLATION` + `MADE_UP`; made up still counts as missed *that day*).
4. **Missed – web/bot punch only** is the `MISSED_OPEN`/`VIOLATION` label when `web_punch_only` is set (FR-6.2).
5. **Corrections UI** lives on the daily report: an HR-only row action "Correct" opens a dialog (In office / Not in office, reason); a corrected row shows the correction with a remove action. No separate page.
6. **My WFO** (FR-3.8, FR-9.7): the current and previous week's period result, the next 4 weeks' `NOT_YET` days, open make-ups (day, window end), and a paged list of past days (`/my/days`). FLEX/BLOCK layouts come with step 4.

## Review Focus

1. **A viewer opening another date's report with no stored rows** (before go-live, or the module was off): an empty list with zero totals, not an error (Task 1 test).
2. **IDOR on `/my/days`**: an `empNumber` query parameter is ignored; only the caller's rows return (Task 3 test).
3. **CSV injection**: an employee name starting with `=` is exported as `'=...` (Task 2 test).
4. **A correction for a date after asOf** (today, during the day): the API refuses future dates only; today is allowed and shows `ATTENDED_MANUAL` at once through the overlay (Task 1 test).
5. **Report filters by snapshot**: an employee moved to another sub-unit after a final day still appears under the old sub-unit for that day (Task 1 test).

---

### Task 1: ReportService and `GET /api/v2/wfo/reports/daily`

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/ReportService.php`, `Dao/WfoReportDao.php`, `Dto/WfoDailyReportSearchFilterParams.php`, `Api/WfoDailyReportAPI.php`, `Api/Model/WfoDailyReportRowModel.php`
- Modify: `config/routes.yaml`; `installer/Migration/Fork/Wfo/SchemaUpdate.php` (data group `apiv2_wfo_reports_daily`, read for WfoHr and WfoViewer)
- Test: `test/Service/ReportServiceTest.php`, `test/Api/WfoDailyReportAPITest.php` + fixtures

**Interfaces — Produces:**
- `ReportService::getDailyRows(WfoDailyReportSearchFilterParams $p): array` (rows after overlay, filtered, sorted by employee last/first name) and `getDailyTotals(...)`: `{expected, attended, excused, missed}`.
- Filter params: `date` (required, Y-m-d), `tab` (`expected`|`extra`, default `expected`), `locationId`, `subunitId` (includes child sub-units), `jobTitleId`, `policyId`, `status`, `limit`, `offset`.
- Row: `{empNumber, employeeId, name, location, subunit, jobTitle, policy, reason ('SCHEDULED'), status, statusReason, webPunchOnly, deviceIn, deviceOut, final, correction: {id, present, reason}|null}`; meta `{total, totals, asOf, provisional}`.

- [ ] Tests: overlay (stored `NOT_YET` + live device record → `ATTENDED`; a correction today → `ATTENDED_MANUAL`); a final row is not overlaid; Review Focus 1, 4, 5; filters; totals per ruling 3; web/bot label flag; viewer 200, plain ESS 403.
- [ ] Run → FAIL. Implement. Run Wfo suite → PASS. Commit `feat(wfo): daily report API`.

### Task 2: CSV export of the daily report

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/CsvWriter.php`, `Controller/File/DailyReportExportController.php`
- Modify: `config/routes.yaml` (`/wfo/export/daily.csv`)
- Test: `test/Service/CsvWriterTest.php`, `test/Controller/DailyReportExportControllerTest.php`

**Interfaces — Produces:** `CsvWriter::write(string[] $header, array[] $rows): string` per Global Constraints; the controller takes the same query as Task 1 (no paging) and checks `WfoRoleResolver::isHr()` or `isViewer()` (403 otherwise).

- [ ] Tests: BOM, quoting, each of `= + - @ \t \r` escaped; Review Focus 3; headers; ESS → 403.
- [ ] Run → FAIL. Implement. Run → PASS. Commit `feat(wfo): daily report CSV`.

### Task 3: My WFO results — `GET /my/days` and the summary's period results

**Files:**
- Create: `Api/WfoMyDaysAPI.php`, `Api/Model/WfoMyDayModel.php`
- Modify: `Api/WfoMySummaryAPI.php` + `Api/Model/WfoMySummaryModel.php` (adds `currentPeriod`, `previousPeriod` `{periodStart, periodEnd, required, achieved, excused, madeUp, openMisses, violations, status}|null`, `upcomingDays` (next 28 days' NOT_YET dates), `openMakeUps` `[{date, windowEnd}]`, `resultsAsOf`); `config/routes.yaml`; SchemaUpdate (data group `apiv2_wfo_my_days`, read for ESS)
- Test: `test/Api/WfoMyDaysAPITest.php`, extend `test/Api/WfoMySummaryAPITest.php`

**Interfaces — Produces:** `GET /api/v2/wfo/my/days?fromDate&toDate&limit&offset` → the caller's rows with the overlay, newest first; `{date, status, statusReason, deviceIn, deviceOut, windowEnd, makeupDay, makeupFor, final}`.

- [ ] Tests: own rows only, Review Focus 2; user without employee → 403; overlay applied to today; summary periods from stored period rows; no rows yet → nulls and empty lists.
- [ ] Run → FAIL. Implement. Run → PASS. Commit `feat(wfo): my days and period summary`.

### Task 4: Daily report page with corrections

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Controller/DailyReportController.php`, `src/client/src/orangehrmWfoPlugin/pages/DailyReport.vue`, `components/CorrectionDialog.vue`, `pages/__tests__/DailyReport.spec.ts`
- Modify: `client/src/orangehrmWfoPlugin/index.ts` (`'wfo-daily-report'`), `config/routes.yaml` (`/wfo/dailyReport`), SchemaUpdate (screen `dailyReport`, menu item "Daily Report" under WFO after "Schedules", screen permissions WfoHr and WfoViewer), lang strings
- Test: Jest spec; `test/Migration/SchemaUpdateTest.php` (menu item exists once after two runs)

- [ ] Jest: date picker defaults to today and shows "provisional" for non-final dates; two tabs; totals render; the Correct action shows only when the user is WfoHr (page prop `isHr`); saving a correction POSTs `{empNumber, date, present, reason}` and reloads; CSV link carries the filters.
- [ ] Run → FAIL. Implement. eslint, `yarn build`. Commits `feat(wfo): daily report page`, `build: rebuild frontend for the WFO daily report`.

### Task 5: My WFO page results

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/pages/MyWfo.vue` (+ `__tests__/MyWfo.spec.ts`), lang strings
- [ ] Jest: current/previous week cards; upcoming days; open make-ups with window end; days list paging; "Results update nightly"; before go-live the existing "WFO starts on" text only.
- [ ] Run → FAIL. Implement. eslint, `yarn build`. Commits `feat(wfo): results on My WFO`, `build: rebuild frontend for My WFO results`.

### Task 6: Docs

- [ ] `docs/fork-wfo.md`: daily report, CSV, corrections UI, My WFO results, new data groups/screens/menu, rollback rows. Commit `docs(wfo): reports and My WFO`.
