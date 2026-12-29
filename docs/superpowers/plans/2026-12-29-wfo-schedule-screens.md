# WFO Schedules screens rework Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace WFO › Schedules "Set schedule" with Today's Schedule, Manage Schedule (with a Set new schedule popup), and rename Uploads to Schedule Uploads.

**Architecture:** Manage Schedule extends the existing `schedule-employees` API with "shown" (in force today, else first upcoming) and "next change" data. Today's Schedule is a new API backed by a new one-date engine method `WfoEngine::dueOn()` over inputs loaded for today only (new optional range on `WfoInputLoader::load()`), storing nothing. The Vue side splits `SetScheduleTab.vue` into `ManageScheduleTab.vue` + `SetScheduleDialog.vue` and adds `TodayScheduleTab.vue`.

**Tech Stack:** PHP 8.2, Doctrine ORM, OrangeHRM REST API v2, PhpSpreadsheet (existing xlsx export), Vue 3 + oxd components, Jest, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-29-wfo-schedule-screens-design.md`

## Global Constraints

- Every PHP and `.vue` file starts with the GPL header block; new PHP files carry the `Fork patch (WFO)` docblock note like their neighbours.
- `php devTools/core/console.php php-cs-fix` before every commit; then `git checkout` any Attendance/Time plugin files it touched.
- Conventional Commits; every commit ends with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Fictional names only in fixtures, tests and docs. No real names, clients, hostnames or IPs.
- No schema change. No change to `ScheduleBulkService::saveMany()`, `getPoliciesInForce()` or `ScheduleService::save()`.
- One request per tab load; no per-row queries (load all policy versions of involved policies in one query).
- `today` is always `WfoClock::today()` (Asia/Kolkata).
- Existing response fields of `GET /api/v2/wfo/schedule-employees` keep their meaning; new fields are additive. Legacy `notSetOnly=true` keeps its old meaning.
- Lang strings live in `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`; changed labels keep their unitIds.
- Tests: PHPUnit via `.superpowers/rel/run.sh "cd .. && php src/vendor/bin/phpunit --testsuite Wfo --filter <X>"` (never two PHPUnit runs at once; rebuild the test DB with `.superpowers/rel/run.sh "php ../bin/console orangehrm:wfo:schema && cd .. && php devTools/core/console.php i:create-test-db -p root --dump-options=--ssl=0"` if tests fail with "JobTitle not found"/missing tables). Jest: `cd src/client && npx jest src/orangehrmWfoPlugin`.
- Frontend build (`cd src/client && yarn build`) is committed separately as `build: rebuild frontend for schedule screens`.

## Review Focus

1. An employee whose only schedule starts after today (the whole company before 4 Jan): Manage shows those days with their From date, not "Not set"; Today's Schedule lists nobody.
2. An employee on approved leave, a holiday at their location, home town, or a waived/approved make-up exception today: not on Today's Schedule, even before 23:30; same for a posting or make-up day.
3. A client-posted employee on a weekend/holiday: not listed; on a working day: listed once as Client posting with the client name, even if also scheduled.
4. A new version of the shown policy starting later (FIXED 3 days → FLEX): shows as the policy's next change.
5. WFO Planner: sees Today and Manage read-only (no ticks, no Set new schedule); the today xlsx export refuses a user who is neither WFO HR nor Planner.

---

### Task 1: Manage Schedule back end (shown / next data, `show` filter, export Type column)

**Files:**
- Modify: `src/plugins/orangehrmWfoPlugin/Service/ScheduleBulkService.php`
- Modify: `src/plugins/orangehrmWfoPlugin/Api/WfoScheduleEmployeeAPI.php`
- Modify: `src/plugins/orangehrmWfoPlugin/Service/CurrentScheduleExport.php`
- Modify (if needed for one-query version load): `src/plugins/orangehrmWfoPlugin/Dao/WfoPolicyDao.php` (`getPolicyVersionsOf()` already exists — reuse it)
- Test: `src/plugins/orangehrmWfoPlugin/test/Service/ScheduleBulkServiceTest.php`, `test/Api/WfoScheduleEmployeeAPITest.php`, `test/Service/CurrentScheduleExportTest.php`

**Interfaces:**
- Produces, added to every row of `ScheduleBulkService::getEmployees()` / `GET /api/v2/wfo/schedule-employees`:
  ```
  'shown' => [
      'policy' => null | ['name' => string, 'period' => 'W'|'M'|'Q'|null, 'scheduleType' => 'FIXED'|'FLEX'|'BLOCK'|'EXEMPT'|'NONE', 'requiredDays' => ?int, 'from' => 'Y-m-d'],
      'schedule' => null | ['weekdays' => string[] /* 'Mon'.. */, 'from' => 'Y-m-d', 'source' => <same shape as existing 'source'>],
  ],
  'next' => [
      'policy' => null | <same shape as shown.policy>,
      'schedule' => null | ['weekdays' => string[], 'from' => 'Y-m-d'],
  ],
  ```
  `scheduleType` EXEMPT for an exempt assignment (policy null; name 'Exempt', period null, requiredDays null); NONE when the assignment's policy has no version on the resolved date. `requiredDays` is set for FIXED and FLEX (the version's required days), null otherwise.
- Produces: query param `show` = `all` (default) | `notSet` | `changesComing` on `schedule-employees`. Validation: `Rules::IN` of those three, not required.
- Consumes: existing `getMatchingEmpNumbers()`, `getSchedulesOf()`, `getAssignmentsOf()`, `WfoPolicyDao::getPolicyVersionsOf(int[] $policyIds)`.

Rules (spec § Manage Schedule):
- shown schedule = last schedule with `from <= today`, else the earliest with `from > today`; next schedule = earliest with `from >` shown schedule's `from`.
- shown assignment = last with `from <= today`, else earliest `from > today`; its version = the policy's last version with `from <=` max(today, assignment from). next policy = the earlier of (next assignment after the shown one: its policy's version on its own start) and (the shown policy's first version with `from >` the shown version's `from` and `from >` today); `from` = that start date.
- `notSet` = shown policy scheduleType FIXED and shown schedule null. `changesComing` = next.policy or next.schedule non-null, or shown policy/schedule `from > today`.

- [ ] **Step 1: Write failing service tests** in `ScheduleBulkServiceTest`:
  - `testShownScheduleIsFirstUpcomingWhenNoneInForce`: schedule Mon/Wed/Fri from 2027-01-04, clock 2026-12-29 → `shown.schedule.weekdays == ['Mon','Wed','Fri']`, `shown.schedule.from == '2027-01-04'`, `next.schedule === null`, existing `weekdays === []` (unchanged meaning).
  - `testNextScheduleAfterShown`: schedules from 2027-01-04 (Mon,Tue,Thu) and 2027-01-11 (Tue,Thu,Fri), clock 2027-01-05 → shown from 2027-01-04, `next.schedule == ['weekdays'=>['Tue','Thu','Fri'],'from'=>'2027-01-11']`.
  - `testShownPolicyUpcomingAndType`: assignment to a FLEX monthly 8-day policy from 2027-01-01, clock 2026-12-29 → `shown.policy == ['name'=>…, 'period'=>'M', 'scheduleType'=>'FLEX', 'requiredDays'=>8, 'from'=>'2027-01-01']`.
  - `testNextPolicyFromNewVersion`: FIXED weekly 3-day policy assigned from 2027-01-04; same policy gets a FLEX version from 2027-02-01 → `next.policy.scheduleType == 'FLEX'`, `next.policy.from == '2027-02-01'`.
  - `testExemptShownPolicy`: exempt assignment → `shown.policy.scheduleType == 'EXEMPT'`, `name == 'Exempt'`.
  - `testShowNotSetAndChangesComing`: three employees (FIXED no schedule; FIXED with schedule in force; FIXED with in-force + later schedule) → `show=notSet` returns only the first; `show=changesComing` returns only the third.
  - `testLegacyNotSetOnlyUnchanged`: existing behaviour (no schedule in force today) still holds with an upcoming-only schedule.
- [ ] **Step 2: Run** `--filter ScheduleBulkServiceTest` → new tests FAIL (missing keys).
- [ ] **Step 3: Implement** in `ScheduleBulkService`: a private resolver (e.g. `resolveShownAndNext(array $empNumbers, DateTimeInterface $today): array`) loading schedules, assignments and all versions of the involved policies once; extend `getEmployees(array $filters)` to accept `'show' => ?string` (applied before the MAX_EMPLOYEES check; with legacy `notSetOnly` both apply) and add `shown`/`next`. `shown.policy.from` is the assignment start. Do not touch `getPoliciesInForce()`.
- [ ] **Step 4: Run** `--filter ScheduleBulkServiceTest` → PASS.
- [ ] **Step 5: API**: in `WfoScheduleEmployeeAPI` add `FILTER_SHOW = 'show'`, pass it through, validation `Rules::IN` `[['all','notSet','changesComing']]` not required; update the OpenAPI docblock. Test `WfoScheduleEmployeeAPITest::testShowParameter` (valid value filters; `show=bogus` → invalid param). Run `--filter WfoScheduleEmployeeAPITest` → PASS.
- [ ] **Step 6: Export**: `CurrentScheduleExport` header gains `'Type'` right after `'Policy'`; Policy / Office days / Effective from and Set by / Upload / Remark use the shown rules (reuse the resolver, not `getPoliciesInForce()`); existing "Next change"/"Next office days" use next.schedule. Type text: `Weekly · Fixed` / `Monthly · Flexible` / `Quarterly · Block` etc. (period W→Weekly, M→Monthly, Q→Quarterly; FIXED→Fixed, FLEX→Flexible, BLOCK→Block), `Exempt`, empty for none. Office days for FLEX: `{n} days a {week|month|quarter}, any days`; BLOCK: `Block`; Exempt: `—`. Update `CurrentScheduleExportTest` for the new header and an upcoming-only row. Run `--filter CurrentScheduleExportTest` → PASS.
- [ ] **Step 7: Commit** `feat(wfo): schedule employees show upcoming schedules, policy type and next changes`.

### Task 2: Today's Schedule back end (engine `dueOn`, API, xlsx export)

**Files:**
- Modify: `src/plugins/orangehrmWfoPlugin/Evaluation/WfoEngine.php` (new public `dueOn`)
- Modify: `src/plugins/orangehrmWfoPlugin/Evaluation/WfoInputLoader.php` (optional range; posting `clientName`)
- Create: `src/plugins/orangehrmWfoPlugin/Service/TodayScheduleService.php`
- Create: `src/plugins/orangehrmWfoPlugin/Api/WfoScheduleTodayAPI.php`
- Create: `src/plugins/orangehrmWfoPlugin/Service/TodayScheduleExport.php`, `src/plugins/orangehrmWfoPlugin/Controller/File/TodayScheduleExportController.php`
- Modify: `src/plugins/orangehrmWfoPlugin/config/routes.yaml` (route `apiv2_wfo_schedule_today` path `/api/v2/wfo/schedule-today`; route `wfo_export_today_schedule` path `/wfo/export/today-schedule.xlsx`)
- Modify: `installer/Migration/Fork/Wfo/permission/api.yaml` (entry `apiv2_wfo_schedule_today`, copy of `apiv2_wfo_schedule_employees`: WfoHr + WfoPlanner read)
- Test: `test/Evaluation/` engine test file for `dueOn` (follow the existing engine test style/location), `test/Service/TodayScheduleServiceTest.php`, `test/Api/WfoScheduleTodayAPITest.php`, `test/Authorization/WfoApiPermissionTest.php`, export controller test (style of any existing export controller test; else export service test)

**Interfaces:**
- Produces: `WfoInputLoader::load(array $empNumbers, string $today, ?string $from = null, ?string $to = null): array<int, EmployeeInputs>` — when `$from`/`$to` are given, date-ranged inputs (leave, holidays, exceptions, home town, presence, corrections) are loaded only for that range; non-dated inputs (assignments, versions, schedules, postings, employment, module switches, settings) as now. Default (null) behaviour unchanged. Postings gain `'clientName' => string`.
- Produces: `WfoEngine::dueOn(EmployeeInputs $in, string $date): ?array{why: 'SCHEDULE'|'MAKEUP'|'POSTING', leavePending: bool, clientName: ?string}` — null when not due. Rules, in order (spec § Today's Schedule "Who is listed"): null before go-live, when not employed or module off on `$date`; null when excused on `$date` (approved leave, holiday by the same rule `applyExcuse` uses incl. half-day setting, home town, approved exception WAIVED or APPROVED_MAKEUP); POSTING when a posting covers `$date` and the work-week value for `$date` is not non-working; SCHEDULE when the FIXED version's valid schedule in force includes `$date`'s weekday; MAKEUP when an approved exception names `$date` as its make-up date; else null. `leavePending` true when pending leave covers `$date` (SCHEDULE/MAKEUP). Reuse the engine's private helpers (`isEmployed`, `isModuleOn`, `isPosted`, `isValidSchedule`, `isNamedMakeupDate`, excuse checks); refactor `applyExcuse` into a reusable "excuse for date" helper if needed, without changing `evaluate()` results (all existing engine tests must still pass).
- Produces: `TodayScheduleService::getToday(array $filters): array{date: string, rows: array, counts: array{dueInOffice: int, makeup: int, atClient: int}}`; rows sorted by `employeeId` ascending (natural compare), each `['empNumber'=>int,'employeeId'=>?string,'name'=>string,'jobTitle'=>?string,'subunit'=>?string,'locations'=>string[],'why'=>'SCHEDULE'|'LEAVE_PENDING'|'MAKEUP'|'POSTING','leavePending'=>bool,'clientName'=>?string,'weekdays'=>string[]]` (`why` LEAVE_PENDING = SCHEDULE with pending leave; MAKEUP keeps `leavePending`). Loads inputs with `$from = $to = today`.
- Consumes: `ScheduleBulkService::getMatchingEmpNumbers()` made reusable (public or moved; behaviour unchanged), `WfoEmployeeSetupDao::getScheduleEmployeeRows()`, `getLocationNamesOf()`.
- API: `GET /api/v2/wfo/schedule-today?locationId&subunitId&jobTitleId&empNumber` → `data` = rows, `meta` = `{total, date, dueInOffice, makeup, atClient}`.

- [ ] **Step 1: Failing engine tests** for `dueOn` (in-memory `EmployeeInputs`, like existing engine tests): scheduled weekday → SCHEDULE; other weekday → null; approved leave → null; pending leave → SCHEDULE + leavePending; holiday → null; half-day holiday follows the half-day setting; home town → null; waived exception → null; approved make-up exception for the date → null; named make-up date (not scheduled) → MAKEUP; posting on a working day (also scheduled) → POSTING with clientName; posting on a non-working day → null; before go-live → null; module off → null; terminated → null; FLEX version → null; no presence source configured → still SCHEDULE.
- [ ] **Step 2: Run** engine test filter → FAIL.
- [ ] **Step 3: Implement** `dueOn` (+ loader range + clientName).
- [ ] **Step 4: Run** the engine test filter and the whole evaluation tests (`--filter 'Engine|Evaluation|InputLoader|MakeUp'`) → PASS (no regressions).
- [ ] **Step 5: Service tests** `TodayScheduleServiceTest` (DB fixtures, clock on a Monday): scheduled listed with weekdays; filters (location) narrow; counts; sort by Id; upcoming-only schedule not listed; terminated not listed; loader called with range (assert via a test double or query count is constant for 1 vs 5 employees). Run → FAIL, implement, → PASS.
- [ ] **Step 6: API + route + permission**: `WfoScheduleTodayAPI` (CollectionEndpoint, `getAll`; others NotImplementedException; positive-int filters not required). `WfoScheduleTodayAPITest::testGetAll` (shape + meta). Add the API to `WfoApiPermissionTest` (HR read, Planner read, Viewer none). Rebuild the test DB first (permission seed). Run → PASS.
- [ ] **Step 7: Export**: header `Employee Id, Name, Job title, Location(s), Sub-unit, Why today, Office days this week`; Why text `Schedule` / `Schedule · leave pending` / `Make-up day` / `Client posting · {client}`; office days for POSTING `Client site`. Controller repeats the HR/Planner check of `CurrentScheduleExportController` (403 otherwise) and accepts the four filters. Tests: non-HR/non-Planner → 403; HR → xlsx with expected header and first row. Run → PASS.
- [ ] **Step 8: Commit** `feat(wfo): today's schedule API and Excel export`.

### Task 3: Schedules page tabs, Today's Schedule tab, Manage Schedule tab, Set new schedule popup

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/pages/Schedules.vue`
- Create: `src/client/src/orangehrmWfoPlugin/components/TodayScheduleTab.vue`
- Create: `src/client/src/orangehrmWfoPlugin/components/ManageScheduleTab.vue` (from `SetScheduleTab.vue`, which is then deleted)
- Create: `src/client/src/orangehrmWfoPlugin/components/SetScheduleDialog.vue`
- Modify: `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`
- Modify: `src/client/src/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang.ts` (test lang map)
- Tests: `pages/__tests__/Schedules.spec.ts`, new `components/__tests__/TodayScheduleTab.spec.ts`, `ManageScheduleTab.spec.ts`, `SetScheduleDialog.spec.ts` (replace `SetScheduleTab.spec.ts`)

**Interfaces:**
- Consumes: Task 1 `shown`/`next`/`show`, Task 2 `schedule-today` and `/wfo/export/today-schedule.xlsx`, existing `/api/v2/wfo/schedules/bulk` (dry run + save, unchanged), existing `EmployeeScheduleHistory` (History button).
- Tabs: ids `today`, `manage`, `uploads`, `postings`; default `today`; `?tab=set` → `manage`; `empNumber` prop → `manage` with the employee filter prefilled (as `SetScheduleTab` does today); Planner (`canEdit` false): no postings tab, Manage without ticks/button.

Screens exactly as the spec and the approved mockups:
- Today: hint "Employees due in the office today, {Weekday, d Mon yyyy}. People on leave, a holiday, an approved exception or a home town period are left out.", Download (Excel) (link to the xlsx with the current filters), filters Location/Sub Unit/Job Title/Employee Name, three count tiles "Due in office", "Make-up days", "At a client site" + note "Flexible and block policies don't fix a day, so they are not listed here.", table Id, Employee Name, Job Title, Location (locations joined ", "), Sub Unit, Why today (Schedule / Schedule · leave pending / Make-up day / Client posting · {client}), Office days this week (posting: "Client site"); footer "Date is always today; to look at another day use Daily Report." (link to `/wfo/dailyReport`). Empty state: "Nobody is due in the office today."
- Manage: hint, Download (Excel) (existing current-schedule link), filters + Show employees (Show all / Office days not set / Changes coming → `show`), header "Employees (N) · k selected", button "Set new schedule (k)" (disabled at 0), columns [tick], Id, Employee Name, Job Title, Location, Policy, Type, Office days, From, Set by, Actions (History). Next changes as an orange line "From {d Mon}: {days}" under Office days and "From {d Mon}: {policy name}" under Policy. "Not set" chip for FIXED with no shown schedule. Footer note as mockup.
- Popup (`SetScheduleDialog`, oxd dialog): title "Set new schedule for {k} employees"; table Id, Employee Name, Policy, Office days now (+ next change); office day tiles (existing `WeekdayTiles`), Effective From (Monday, default next Monday), Remark; dry-run preview (as the side panel does now); note "Saving sets each person's office days from the effective date. A change already saved for that same date is overwritten; changes saved for later dates stay."; Cancel / Save. After save the same dialog shows "Schedule saved for {saved} of {k} employees", table Id, Employee Name, Result (Saved/Skipped), Detail (new days or skip reason), buttons "Set schedule for skipped ({n})" (back to the form with only the skipped employees) and "Done" (close, reload list, keep saved rows ticked).
- Lang: `tab_set_schedule` value → "Manage Schedule", `tab_uploads` → "Schedule Uploads", new unitIds for every new string (e.g. `tab_today_schedule` "Today's Schedule"), `set_schedule_hint` value replaced with the Manage hint text. Remove unitIds the UI no longer uses only if nothing references them (grep).

- [ ] **Step 1: Write failing Jest tests**:
  - `Schedules.spec.ts`: opens Today's Schedule by default; `?tab=set` opens Manage; `empNumber` opens Manage with the employee prefilled; Planner has no Client Postings tab; tab labels.
  - `TodayScheduleTab.spec.ts`: renders rows in API order with Why text for each `why`; counts; filter change refetches with params; empty state; Excel link carries filters.
  - `ManageScheduleTab.spec.ts`: shown days + From for an upcoming-only row (not "Not set"); orange next-change lines; Type text for FIXED/FLEX/BLOCK/EXEMPT; FLEX office days text; `show` select sends `show`; button label/disabled; Planner: no ticks, no button.
  - `SetScheduleDialog.spec.ts`: dry run called on input; save posts the same payload as today's panel; result view counts; "Set schedule for skipped" returns to form with only skipped employees; Done emits close + saved ids.
- [ ] **Step 2: Run** `npx jest src/orangehrmWfoPlugin` → new tests FAIL.
- [ ] **Step 3: Implement** the components and lang strings.
- [ ] **Step 4: Run** Jest → all PASS (whole WFO Jest suite).
- [ ] **Step 5: Commit** source `feat(wfo): today's schedule and manage schedule tabs with set schedule popup`; then `yarn build` and commit the build separately.

### Task 4: Docs

**Files:** Modify `docs/fork-wfo.md` (fix `:218` "`WfoHr` only" and `:839` `SetScheduleTab` mentions; Schedules section: tabs, Today's rules and counts, Manage shown/next rules, popup text and save semantics, `show` param, new API + export + permission entry, `?tab=today|manage|uploads|postings`, `set` alias).

- [ ] **Step 1:** Update the section; verify every link/path named exists (`grep`/`ls` each). 
- [ ] **Step 2: Commit** `docs(wfo): schedules screens`.
