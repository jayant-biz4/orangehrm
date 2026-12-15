# WFO Step 2a: Evaluation Engine Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Evaluate every WFO employee's fixed-weekday days (attended, excused, missed, made up, violation) and weekly periods, store the results, and keep them current nightly, on every WFO write, on demand, and after HR corrections.

**Architecture:** A pure, DB-free engine (`WfoEngine`) takes one employee's inputs (`EmployeeInputs`) and a cut-off date and returns day and period results. `WfoInputLoader` builds the inputs from the database in batches; `EvaluationService` runs loader → engine → replace rows under the existing per-employee lock. Triggers: the nightly command, the setup services after commit, `POST /evaluations`, and the new corrections API.

**Tech Stack:** PHP 8.2, Doctrine ORM/DBAL 3, Symfony Console, PHPUnit; OrangeHRM fork plugin `orangehrmWfoPlugin`.

**Spec:** `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md` (§4.2 correction/employment gap, §4.4 results, §5 engine, §6 `/corrections` and `/evaluations`, §12 testing), requirements `docs/superpowers/specs/2026-12-12-wfo-requirements.md` (FR-1.6, FR-4.4, FR-4.5, FR-5.1–5.5, FR-5.8–5.11, scenarios §9), attendance sources `docs/superpowers/specs/2026-12-14-attendance-sources-design.md` §4.2.

**Branch:** `feat/wfo-evaluation`, cut from `feat/wfo-setup`, in `/Volumes/work/orangehrm/.worktrees/wfo-evaluation`. Merge back into `feat/wfo-setup` with `--no-ff` (spec §13).

**Not in this plan (step 2b):** live overlay, daily report and its CSV, My WFO summary/days pages, corrections UI. **Not in step 2 at all:** exceptions (step 3), FLEX and BLOCK evaluation (step 4), home-town requests (step 5), FR-10.3 reminders and emails (step 3).

## Global Constraints

- Every PHP file starts with the GPL header; new code carries `Fork patch (WFO)` in its class docblock. Run `php-cs-fix` before each commit (revert churn in files you didn't touch).
- Status/enum columns are `VARCHAR(16)` with entity class constants, not ENUM (T-R10).
- User FKs nullable, `ON DELETE SET NULL`; employee FK `emp_number` → `hs_hr_employee` `ON DELETE CASCADE`; snapshot columns `location_id`, `subunit_id`, `job_title_id` have **no** FK (spec §4).
- Dates are local `Asia/Kolkata` via `WfoClock`; timestamps stored UTC. Engine dates are `Y-m-d` strings.
- Every write to an employee's WFO data runs inside `WfoEmployeeLock::run($empNumber, …)` (`GET_LOCK('wfo_emp_<n>', 10)`), including the evaluation's row replacement (T-R40, T-R54).
- Schema changes go in `installer/Migration/Fork/Wfo/SchemaUpdate.php`, idempotent piece by piece; `php bin/console orangehrm:wfo:schema` re-runs it.
- Week = Mon–Sun. Weekdays bitmask bit 0 = Mon (as `ohrm_wfo_schedule.weekdays`).
- Work week from `ohrm_work_week`: length 0 = full, 4 = half, 8 = non-working (`WorkWeek::WORKWEEK_LENGTH_*`). Holiday `length` uses the same values.
- Leave per spec §5.1: **full** if any status 2/3 row has `duration_type = 0` or SUM(`length_days`) over status 2/3 ≥ 1; **half** if status 2/3 rows exist but aren't full; **pending** if a status-1 row exists and no excusing row; statuses −1, 0, 4, 5 ignored.
- Scenario dates: Standard = Weekly FIXED 2, schedule Tue+Thu, `makeup_weeks` 2, January 2027 (Mondays 4, 11, 18, 25).
- Tests run one suite at a time on the shared test DB; rebuild it when polluted.

## Decisions the spec leaves open (rulings, binding for this plan)

1. **Cut-off (`asOf`).** Days ≤ `asOf` are past. `asOf` = today when local time ≥ 23:30 (`EvaluationService::DAY_CLOSES_AT`), else yesterday. Days after `asOf`: expected and present → ATTENDED; expected otherwise → NOT_YET. Finality counts from `asOf`.
2. **Finality.** Day *d* is final when the number of work-week working days (full or half) in (*d*, `asOf`] ≥ `settling_work_days` (setting on *d*). S19: Thu 7 is final at the Mon 11 run.
3. **No valid schedule.** For FIXED weeks with no schedule, the wrong day count, or a non-full weekday, no day rows are written. The week's period row has status `NOT_EVALUATED`, `required` 0 (Needs Setup already lists the employee).
4. **Employment.** The employee is employed on *d* when *d* ≥ joined date (or joined is null), and *d* is not inside a gap: `terminated_on` < *d* < `reactivated_on` (open gap: no end). The termination date itself is still employed.
5. **Module on.** For *d*, the status of the last `ohrm_wfo_module_log` row whose local date of `changed_at` < *d*; no such row → off (FR-1.6: a switch counts from the next day).
6. **No presence source.** `noPresenceSourceSince`: null while any configured presence source is active. Otherwise it is the latest local date on which one of the configured sources was switched off (attendance source status log), or `1970-01-01` when none of them has a log row. For *d* ≥ that date, an expected day that isn't present, corrected or excused is `NOT_EVALUATED` / `NO_PRESENCE_SOURCE`, and is never final.
7. **Open-ended extensions.** The window extension loop (§5.2 step 5) stops once `window_end` passes the evaluation range end (today + 28). An open-ended client posting otherwise never settles. The miss then stays MISSED_OPEN.
8. **Exceptions don't exist yet.** Every miss has `flag_no_approval = 1`, and `makeup_named = 0`. `allow_makeup_before` has no effect, because it needs an approved exception.
9. **FLEX and BLOCK versions.** Step 4 handles them. In step 2a those days are not expected and get no period rows. Present work days on them are still candidates and EXTRA rows.
10. **Snapshots (FR-5.11).** When a final day is rewritten, keep its stored `location_id`/`subunit_id`/`job_title_id`. Non-final days take the employee's current values.
11. **Presence day and times.** A record belongs to the work day DATE(`punch_in_user_time` − day start). Day start is that of the punch-in's source if it's a presence source, else the punch-out's source. `device_in` / `device_out` are the earliest and latest presence-source punch user times (H:i:s) across the day's records; `device_out` is null when there is only one punch.

## Review Focus

1. **A correction on a final, already-violated day.** HR corrects Tue 5 to "in office" after it became a VIOLATION. Expect ATTENDED_MANUAL at once, and the period no longer in violation (Task 7 test).
2. **An employee with no assignment, or go-live not set.** Evaluation writes nothing and throws nothing. It also deletes stale rows when an assignment is removed (Task 5 test).
3. **Two make-up candidates on the same day** (two records, a web punch-in and a device punch-out): one candidate, used once (Task 3 invariant test plus Task 4 DAO test).
4. **A policy change mid-window.** An open miss from the old version keeps its window. New expected days follow the new version (S18, Task 2).
5. **The nightly run with the module off** does nothing; with an employee locked by a concurrent write, it skips that employee and carries on (Task 6 test).

---

### Task 1: Results, correction and employment-gap tables

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (new `create…Table()` methods called from `apply()`; data groups `apiv2_wfo_corrections`, `apiv2_wfo_evaluations` granted to `WfoHr` through `permission/api.yaml`/`data_group.yaml`; `wfo` lang strings for the new statuses)
- Create entities in `src/plugins/orangehrmWfoPlugin/entity/`: `WfoDayResult.php`, `WfoPeriodResult.php`, `WfoCorrection.php`, `WfoEmploymentGap.php`
- Modify: `src/plugins/orangehrmMaintenancePlugin/config/gdpr_purge_employee_strategy.yaml`, `gdpr_access_employee_strategy.yml` (the four entities)
- Modify: `docs/fork-wfo.md` (schema list, rollback SQL in FK order)
- Test: `src/plugins/orangehrmWfoPlugin/test/Migration/SchemaUpdateTest.php`

**Interfaces — Produces:**
- `ohrm_wfo_day_result`: columns exactly as spec §4.4, plus unique (`emp_number`, `date`), indexes (`date`, `status`) and (`date`, `location_id`).
  `WfoDayResult` constants:
  - `STATUS_ATTENDED`, `STATUS_ATTENDED_MANUAL`, `STATUS_EXCUSED`, `STATUS_EXCUSED_PENDING`, `STATUS_MISSED_OPEN`, `STATUS_MADE_UP`, `STATUS_VIOLATION`, `STATUS_NOT_EVALUATED`, `STATUS_EXTRA`, `STATUS_NOT_YET`;
  - `REASON_HOLIDAY`, `REASON_LEAVE`, `REASON_HOMETOWN`, `REASON_WAIVED`, `REASON_CLIENT_POSTING`, `REASON_NO_SCHEDULE`, `REASON_TERMINATED`, `REASON_NO_PRESENCE_SOURCE`;
  - `EXPECTED_NONE`, `EXPECTED_SCHEDULED`, `EXPECTED_BLOCK`;
  - `SOURCE_DEVICE`, `SOURCE_MANUAL`.
- `ohrm_wfo_period_result` as spec §4.4, unique (`emp_number`, `period_start`). `WfoPeriodResult::STATUS_IN_PROGRESS|COMPLIANT|VIOLATION|NOT_EVALUATED`, `PACE_ON_TRACK|BEHIND`.
- `ohrm_wfo_correction`: id, emp, `date`, `present` BOOL, `reason` VARCHAR(255), audit columns, unique (emp, `date`).
- `ohrm_wfo_employment_gap`: id, emp, `terminated_on` DATE, `reactivated_on` DATE NULL.

- [ ] **Step 1:** Test `testEvaluationTablesExist`: after `apply()` twice, all four tables exist with the unique keys above. Also, `ohrm_wfo_day_result` has no FK on `location_id`, and `emp_number` cascades. Run: `--filter testEvaluationTablesExist` → FAIL.
- [ ] **Step 2:** Implement the tables (pattern: `createScheduleTable()`), the entities (pattern: `WfoSchedule`), the data groups and the GDPR entries. Run the Wfo suite → PASS.
- [ ] **Step 3:** Commit `feat(wfo): tables for evaluation results, corrections and employment gaps`.

### Task 2: Engine — calendar, expected days, presence, excuses

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Evaluation/EmployeeInputs.php` (plain value object, public readonly properties)
- Create: `src/plugins/orangehrmWfoPlugin/Evaluation/WfoEngine.php`
- Create: `src/plugins/orangehrmWfoPlugin/Evaluation/DayResult.php`, `PeriodResult.php`, `EvaluationResult.php`
- Modify: `src/composer.json` PSR-4 already covers `OrangeHRM\Wfo\` (check; no change expected)
- Test: `src/plugins/orangehrmWfoPlugin/test/Evaluation/EmployeeInputsBuilder.php`, `test/Evaluation/WfoEngineDayTest.php`

**Interfaces — Produces:**
```php
// all dates 'Y-m-d'
final class EmployeeInputs {
  public function __construct(
    public readonly int $empNumber,
    public readonly ?string $joinedDate,
    public readonly string $goLiveDate,
    public readonly array $gaps,            // [['from' => terminatedOn, 'to' => ?reactivatedOn]]
    public readonly array $moduleSwitches,  // [['date' => local date of change, 'on' => bool]] ascending
    public readonly array $assignments,     // [['from' => date, 'policyId' => ?int]] ascending; null = Exempt
    public readonly array $versions,        // policyId => [['from','id','period','scheduleType','requiredDays']] ascending
    public readonly array $schedules,       // [['from' => date, 'weekdays' => int bitmask]] ascending
    public readonly array $postings,        // [['from' => date, 'to' => ?date]]
    public readonly array $workWeek,        // 1..7 (ISO N) => 0|4|8
    public readonly array $holidays,        // date => 0|4  (full|half), recurring already expanded
    public readonly array $leave,           // date => 'FULL'|'HALF'|'PENDING'
    public readonly array $presence,        // date => ['in' => ?'H:i:s', 'out' => ?'H:i:s', 'webOnly' => bool] (webOnly: records exist, none from a presence source)
    public readonly array $corrections,     // date => bool present
    public readonly array $settings,        // name => [['from' => date, 'value' => string]] ascending
    public readonly ?string $noPresenceSourceSince,
  ) {}
}
final class WfoEngine { public function evaluate(EmployeeInputs $in, string $asOf, string $today): EvaluationResult; }
final class EvaluationResult { /** @var DayResult[] by date */ public array $days; /** @var PeriodResult[] by periodStart */ public array $periods; }
```
`DayResult` has public props matching the `ohrm_wfo_day_result` columns (camelCase, no snapshots, no id). `PeriodResult` matches `ohrm_wfo_period_result` (no snapshots).
Range = max(`goLiveDate`, first assignment `from`) to `today` + 28 days. Rows are produced for expected days, for EXTRA days (present work days that aren't expected) and for NOT_YET days.

- [ ] **Step 1:** Write `EmployeeInputsBuilder`. Its defaults: emp 1, go-live 2027-01-04, Standard (policy 1, version id 10, W FIXED 2 from 2027-01-04), schedule Tue+Thu (`0b0001010`) from 2027-01-04, Mon–Fri full, module on since 2027-01-01, `makeup_weeks` 2, `settling_work_days` 2, `half_day_excuses` 0, no presence. Fluent methods: `present(date, in='09:00:00', out='18:00:00')`, `webOnly(date)`, `holiday(date, half=false)`, `leave(date, kind)`, `correction(date, present)`, `joined(date)`, `terminated(from, to=null)`, `moduleOff(from, to)`, `posting(from, to=null)`, `policyFrom(date, policyId, versionId, requiredDays, weekdays)`, `exempt(from)`, `setting(name, value, from='1970-01-01')`, `noPresenceSourceSince(date)`, `build()`.
- [ ] **Step 2:** Write `WfoEngineDayTest`. Each test calls `evaluate($in, $asOf, $today)` and asserts `status`, `reason`, `expected`, `presentSource`:
  - S1: present Tue 5 and Thu 7, asOf 2027-01-12 → both `ATTENDED` / `DEVICE`, `expected` = `SCHEDULED`.
  - S6: holiday Tue 5 → `EXCUSED` / `HOLIDAY`.
  - S7: leave FULL Thu 7 → `EXCUSED` / `LEAVE`.
  - Pending leave Thu 7 → `EXCUSED_PENDING` / `LEAVE`.
  - S8: leave HALF Thu 7, not present → not excused (miss). With `half_day_excuses` = 1 from 1970 → `EXCUSED` / `LEAVE`. The same pair for a half-day holiday.
  - S10: correction Tue 5 present → `ATTENDED_MANUAL` / `MANUAL`. A correction `false` on a day with device presence → not attended (miss).
  - S14: joined Wed 6 → no row for Tue 5, Thu 7 expected.
  - S18: `policyFrom('2027-01-18', 2, 20, 3, Mon|Wed|Fri)` → weeks 4 and 11 expect Tue+Thu, the week of 18 expects Mon, Wed and Fri, and Thu 21 is not expected.
  - S24: posting from Mon 11 open-ended → no expected days from 11 Jan.
  - Exempt from 18 Jan → no expected days from 18 Jan.
  - Module off 11–17 Jan → no rows dated 11–17 (S15 part).
  - Not employed after a termination on Fri 8 → no rows after 8 Jan.
  - Present Wed 6 (not scheduled) → `EXTRA` row.
  - asOf 2027-01-06, today 2027-01-06: Thu 7 → `NOT_YET`; future NOT_YET rows reach today + 28 (2027-02-03).
  - `noPresenceSourceSince('2027-01-11')`: Tue 12 not present → `NOT_EVALUATED` / `NO_PRESENCE_SOURCE`, `isFinal` false; a holiday on Thu 14 → still `EXCUSED`.
  - No schedule from go-live → no day rows. Wrong day count (3 days on Standard) → no day rows.
- [ ] **Step 3:** Run `--filter WfoEngineDayTest` → FAIL (class missing).
- [ ] **Step 4:** Implement `WfoEngine` steps 1–4 of spec §5.2 and rulings 1, 3–6, 9, 11. Misses are left as `MISSED_OPEN` with `windowEnd` null here (Task 3 fills them in). Finality follows ruling 2.
- [ ] **Step 5:** Run → PASS. Commit `feat(wfo): evaluation engine for expected days, presence and excuses`.

### Task 3: Engine — windows, make-up matching, violations

**Files:**
- Modify: `src/plugins/orangehrmWfoPlugin/Evaluation/WfoEngine.php`
- Test: `test/Evaluation/WfoEngineMakeUpTest.php`, `test/Evaluation/WfoEngineInvariantTest.php`

- [ ] **Step 1:** Tests (`windowEnd`, `makeupDay`, `makeupFor`, `status`, `flagNoApproval`, `isFinal`):
  - S2: miss Tue 5, present Mon 11, asOf 2027-01-12 → Tue 5 `MADE_UP`, `makeupDay` 2027-01-11, `windowEnd` 2027-01-24, `flagNoApproval` true; Mon 11 `EXTRA` with `makeupFor` 2027-01-05.
  - S4 without the exception: miss Tue 5, never made up. asOf 2027-01-25 → `MISSED_OPEN`, because Sun 24 isn't final until two work days after it (ruling 2). asOf 2027-01-26 → `VIOLATION`.
  - S15: module off 11–17 Jan → Tue 5 `windowEnd` 2027-01-31.
  - The holiday counterpart of S21: full holidays Mon 11–Fri 15 → Tue 5 `windowEnd` = Fri 2027-01-29 (24 Jan + 5 work days; spec §5.2).
  - S24: posting from Mon 11 open-ended, `today` 2027-01-20 → Tue 5 stays `MISSED_OPEN`, and `windowEnd` > range end (ruling 7).
  - Earliest window end first (S16a without the named date): misses Tue 5 and Tue 12 (no make-ups by then), present Mon 18 and Mon 25 → Tue 5 made up by 18, Tue 12 by 25.
  - Counter-example: misses Tue 5 (window 24 Jan) and Thu 14 (window 31 Jan), present only Mon 25 → Mon 25 goes to Thu 14 (Tue 5's window has ended), Tue 5 → `VIOLATION` at asOf 2027-01-27.
  - A window beyond 35 days: module off 11–24 Jan plus holidays 25–29 Jan → Tue 5 `windowEnd` 2027-02-14 (24 Jan + 14 calendar days = 7 Feb, then + 5 work days = 12 Feb, landing… implementer: compute by the spec loop and assert the date in the test comment; the test pins whatever the loop gives as > 35 days after Tue 5).
  - A miss with a termination inside its window (terminated Fri 15) → `NOT_EVALUATED` / `TERMINATED`.
  - A candidate before the miss never matches (setting off).
- [ ] **Step 2:** `WfoEngineInvariantTest::testSeededRandomInvariants`: `mt_srand(20270104)`, 50 runs. Each run builds 12 weeks starting 2027-01-04 with two schedules (Tue+Thu, then Mon+Wed from week 7), 0–3 misses a week and random presence on other days. Assert:
  - every EXTRA's `makeupFor` is unique;
  - no `VIOLATION` with `isFinal` false;
  - every MADE_UP miss's `makeupDay` lies in (miss, `windowEnd`].
- [ ] **Step 3:** Run both → FAIL.
- [ ] **Step 4:** Implement spec §5.2 steps 5–8 (windows with the loop and ruling 7; matching by earliest window end; status; `flagNoApproval` per ruling 8).
- [ ] **Step 5:** Run → PASS. Commit `feat(wfo): make-up windows, matching and violations`.

### Task 4: Engine — weekly periods

**Files:**
- Modify: `src/plugins/orangehrmWfoPlugin/Evaluation/WfoEngine.php`
- Test: `test/Evaluation/WfoEnginePeriodTest.php`, and extend `WfoEngineInvariantTest`

- [ ] **Step 1:** Tests (FIXED weeks only; spec §5.2 step 9):
  - S1, asOf 2027-01-12 → week 2027-01-04 has `required` 2, `achieved` 2, status `COMPLIANT`.
  - S14 → week 4 Jan `required` 1.
  - S7 → `required` 1, `excused` 1.
  - S2, asOf 2027-01-12 → week 4 `IN_PROGRESS` (made-up day's week is final but Mon 11 isn't final yet). At asOf 2027-01-14 → `COMPLIANT`, `made_up` 1, `no_approval_flags` 1.
  - A violation → `VIOLATION`, `violations` 1.
  - The current week → `IN_PROGRESS`.
  - No valid schedule → `NOT_EVALUATED`, `required` 0 (ruling 3).
  - S18 → week 11 Jan `required` 2, week 18 Jan `required` 3, each with its own `policyVersionId`.
  - No period rows for Exempt weeks, posting weeks or FLEX/BLOCK weeks.
- [ ] **Step 2:** Invariant addition: for every FIXED period, `required` = count of its expected days − excused days, and `achieved` = ATTENDED + ATTENDED_MANUAL + MADE_UP days in it.
- [ ] **Step 3:** Run → FAIL. Implement: periods from Monday to Sunday with `period_start` ≤ `asOf`. Statuses as spec §5.2 step 9: COMPLIANT needs the period ended (≤ asOf), all days final, and no `MISSED_OPEN`/`NOT_YET`/`NOT_EVALUATED` day. Run → PASS. Commit `feat(wfo): weekly period results`.

### Task 5: Inputs from the database

**Files:**
- Modify: `src/plugins/orangehrmAttendancePlugin/Service/AttendanceQueryService.php` and `Dao/AttendanceDao.php` (add the spec §4.2 method):
  `getRecordsFromSources(string[] $keys, int[] $empNumbers, string $fromUserTime, string $toUserTime): AttendanceRecordView[]` — records of those employees punched in from `$fromUserTime` (inclusive) to `$toUserTime` (exclusive), **any source**, by id, with `inSource`/`outSource`. The method name is kept from the spec; WFO filters by the keys itself, so `webOnly` can be computed.
- Create: `src/plugins/orangehrmWfoPlugin/Dao/WfoInputDao.php`, `src/plugins/orangehrmWfoPlugin/Evaluation/WfoInputLoader.php`
- Test: `src/plugins/orangehrmAttendancePlugin/test/Service/AttendanceQueryServiceSourcesTest.php` (extend), `src/plugins/orangehrmWfoPlugin/test/Dao/WfoInputDaoTest.php` + fixture `WfoInputDao.yaml`, `test/Evaluation/WfoInputLoaderTest.php`

**Interfaces — Produces:**
- `WfoInputLoader::load(int[] $empNumbers, string $today): array<int, EmployeeInputs>` (only employees with an assignment, and only when go-live is set; others are absent from the result). Bulk queries per batch of 50.
- `WfoInputDao` methods (one query each, all employees of the batch):
  - `getHolidays(?int $locationId, string $from, string $to): array<date, 0|4>`;
  - `getLeave(int[] $empNumbers, string $from, string $to): array<emp, array<date, 'FULL'|'HALF'|'PENDING'>>`;
  - `getWorkWeek(): array<1..7, int>`;
  - `getEmployeeFacts(int[] $empNumbers): array<emp, {joined, locationId, subunitId, jobTitleId, terminatedOn}>`;
  - `getModuleSwitches(): list`;
  - `getGaps(int[]): array<emp, list>`;
  - `getCorrections(int[], from, to)`.
  Assignments, versions, schedules and postings come from `WfoEmployeeSetupDao` / `WfoPolicyDao` (reuse existing methods; add bulk variants only if missing).
- Location rule: same as `HolidayService::getEmployeeLocationId()` (`$employee->getDecorator()->getLocation()`).
- Presence (ruling 11), using `WfoSettingsService::getPresenceSources()` and `AttendanceSourceService::getDayStart()`.
- `noPresenceSourceSince` per ruling 6, from `WfoSettingsService::hasActivePresenceSource()` and `AttendanceSourceService::getStatusChanges()`.
- An employee terminated now with no open gap row gets an implicit gap from `termination_date` (safety net, spec §4.2).

- [ ] **Step 1:** Attendance test `testRecordsFromSourcesInRange`: two employees, records on both sides of the range, sources essl/web → only in-range records of the given employees, each with `inSource`/`outSource`.
- [ ] **Step 2:** DAO tests (spec §12 DAO row):
  - presence: a device record only;
  - a web record with a device punch-out;
  - a device record plus a later web record with a device punch-out on the same day → one presence day, `in` = earliest;
  - web only → `webOnly` true;
  - a 07:30 device punch-in → belongs to the previous day (eSSL day starts 08:00).
  - leave: AM + PM status 2 → FULL; status 4 and 5 rows ignored; status 1 only → PENDING; one half status 2 → HALF.
  - holidays: recurring 26 Jan expanded into 2027 and 2028; half-day kept; a location holiday applies only to that location; an org-wide holiday applies to all.
  - an employee with two `hs_hr_emp_locations` rows gets the decorator's location.
- [ ] **Step 3:** `WfoInputLoaderTest`:
  - an employee without an assignment, and go-live empty → absent;
  - settings history ordered;
  - module switches converted to local dates.
- [ ] **Step 4:** Run → FAIL. Implement. Run Attendance and Wfo suites → PASS. Commit `feat(wfo): load evaluation inputs`.

### Task 6: EvaluationService, nightly command, re-run API

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/EvaluationService.php`, `Dao/WfoResultDao.php`, `Command/WfoEvaluateCommand.php`, `Api/WfoEvaluationAPI.php`, `Traits/Service/EvaluationServiceTrait.php`
- Modify: `src/lib/framework/Services.php` (`WFO_EVALUATION_SERVICE`), `config/WfoPluginConfiguration.php` (register the service, the command, and `SchedulerConfigurationInterface::schedule()` adding `CommandInfo('orangehrm:wfo:evaluate')->cron('30 23 * * *')->timezone('Asia/Kolkata')`), `config/routes.yaml` (`/api/v2/wfo/evaluations`)
- Test: `test/Service/EvaluationServiceTest.php`, `test/Command/WfoEvaluateCommandTest.php`, `test/Api/WfoEvaluationAPITest.php`

**Interfaces — Produces:**
- `EvaluationService::evaluate(int[] $empNumbers): int` (employees evaluated). Per employee inside `WfoEmployeeLock::run`:
  - delete that employee's day and period rows;
  - insert the new ones in multi-row INSERTs of ≤ 500;
  - snapshots per ruling 10;
  - `evaluated_at` = now UTC.
  It skips a locked employee (catches `WfoEmployeeLockedException`, logs a warning) and returns the count.
- `EvaluationService::evaluateAll(): int` — every employee with any assignment.
- `EvaluationService::getAsOf(): string` per ruling 1.
- `WfoEvaluateCommand` (`orangehrm:wfo:evaluate`, option `--emp=<n>`): exits 0 with "WFO module is off" when it is off; otherwise runs the employment-gap safety check (`WfoEmploymentGapService::sync()`, Task 8) and `evaluateAll()`, and prints the count.
- `POST /api/v2/wfo/evaluations {empNumber?}` (WfoHr; data group `apiv2_wfo_evaluations`): synchronous; returns `{evaluated: n}`.

- [ ] **Step 1:** Tests:
  - S2 end to end on a fixture: rows stored;
  - a re-run replaces rows (no duplicates);
  - a final day keeps its snapshot after the employee's location changes;
  - an employee whose assignment was deleted → their old rows deleted;
  - module off → the command does nothing;
  - with a lock held by another connection (`GET_LOCK('wfo_emp_1', 0)` on a second DBAL connection) → that employee is skipped, the others are evaluated;
  - API as WfoHr → 200 `{evaluated: 1}`; as ESS → 403.
- [ ] **Step 2:** Run → FAIL. Implement. Run → PASS. Commit `feat(wfo): evaluate results nightly and on demand`.

### Task 7: Corrections API and on-write evaluation

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/CorrectionService.php`, `Api/WfoCorrectionAPI.php`, `Api/Model/WfoCorrectionModel.php`
- Modify: `AssignmentService`, `ScheduleService`, `ClientPostingService`, `ScheduleUploadService` (after each successful committed write, call `EvaluationService::evaluate([$empNumber])`; for bulk assignment and upload, evaluate the affected employees once at the end), `config/routes.yaml`
- Test: `test/Service/CorrectionServiceTest.php`, `test/Api/WfoCorrectionAPITest.php`, plus one on-write test per modified service

**Interfaces — Produces:**
- `GET /api/v2/wfo/corrections?empNumber&fromDate&toDate`, `POST {empNumber, date, present, reason}` (upsert on (emp, date)), `DELETE {ids}`; WfoHr only (data group `apiv2_wfo_corrections`).
- Self-correction is refused with 403 (`AssignmentService::SELF_CHANGE_MESSAGE` pattern, T-R25).
- `reason` is required, 1–255 characters. Future dates → 422.
- History entity `correction`. Each write evaluates the employee.

- [ ] **Step 1:** Tests:
  - POST present on a VIOLATION day → `ATTENDED_MANUAL` and the period not `VIOLATION` (Review Focus 1);
  - DELETE restores the miss;
  - self → 403;
  - future date → 422;
  - history written;
  - saving a schedule evaluates at once (day rows exist after `ScheduleService::save` without running the command).
- [ ] **Step 2:** Run → FAIL. Implement. Run the Wfo suite → PASS. Commit `feat(wfo): corrections and evaluation on every write`.

### Task 8: Employment gaps

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/WfoEmploymentGapService.php`, `Subscriber/WfoEmploymentSubscriber.php`
- Modify: `config/WfoPluginConfiguration.php` (subscriber on `EmployeeEvents::EMPLOYEE_SAVED`)
- Test: `test/Service/WfoEmploymentGapServiceTest.php`, `test/Subscriber/WfoEmploymentSubscriberTest.php`

**Interfaces — Produces:**
- `WfoEmploymentGapService::onEmployeeSaved(int $empNumber)`. It opens a gap (`terminated_on` = `ohrm_emp_termination.termination_date`) when the employee is terminated and has no open gap. When the employee is active and an open gap exists, it closes the gap with `reactivated_on` = today. Then it evaluates the employee.
- `sync()`: the same for every employee, as the nightly safety net.

- [ ] **Step 1:** Tests:
  - terminate → open gap, and days after the termination have no rows;
  - re-activate → gap closed with today;
  - a second save while terminated → no new gap;
  - `sync()` repairs a missing gap.
- [ ] **Step 2:** Run → FAIL. Implement. Run → PASS. Commit `feat(wfo): record employment gaps`.

### Task 9: Docs and deploy notes

**Files:**
- Modify: `docs/fork-wfo.md`: the evaluation section; the cron/scheduler; `orangehrm:wfo:evaluate`; `POST /evaluations`; `/corrections`; the rulings above in short; deploy steps (schema, `cache:clear`, check that `orangehrm:run-schedule` runs every minute from cron); rollback SQL for the four new tables.
- Modify: `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md` §5.2: record rulings 1–3, 6 and 7 next to the steps they settle.

- [ ] **Step 1:** Write the docs. Commit `docs(wfo): evaluation engine`.
