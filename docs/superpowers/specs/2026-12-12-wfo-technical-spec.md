# Work From Office (WFO) Module — Technical Implementation Spec

Date: 2026-12-12
Status: Draft v2. Revised after the review (`2026-12-12-wfo-technical-spec-review.md`, 54 findings);
section 15 maps each finding to its fix.
Requirements: `2026-12-12-wfo-requirements.md` (v5). FR, NFR, Q and S numbers below refer to it.

## 1. Summary

A new plugin, `orangehrmWfoPlugin`, with module name `wfo`. It is built like the fork's other
plugins: Doctrine entities, DAOs, services, REST API v2 endpoints, Vue pages, and a fork migration
registered on the 5.9.1 entry of `AppSetupUtility::MIGRATIONS_MAP`.

Five design decisions shape everything else:

1. **Two dynamic user roles, `WfoHr` and `WfoViewer`.** They're computed per user like Supervisor,
   from WFO settings (sub-unit, job title, named users). OrangeHRM's existing screen, API and menu
   authorization then works unchanged: there's no custom menu filtering and no "ESS plus a service
   check" pattern.
2. **A pure evaluation engine.** It takes one employee's inputs and returns day and period results,
   with no database access. The requirement scenarios become plain unit tests.
3. **Whole-history evaluation.** Each run evaluates an employee from go-live to today + 28 days.
   That's about 40k rows a year for the whole company. No rolling windows and no change detection
   are needed.
4. **Stored results plus a live overlay.** The nightly run and every write store the results. For
   non-final days, the reports overlay presence live from attendance, so today's report is never
   empty.
5. **Admin configures, HR operates.** Admin pages hold only settings and policies (Admin >
   Configuration). Everything employee-specific belongs to `WfoHr`.

## 2. Changes outside the plugin

Each change is marked `// Fork patch (WFO)` and listed in `docs/fork-wfo.md`.

| Where | Change | Why |
|---|---|---|
| `src/composer.json` | <br>• PSR-4 `OrangeHRM\Wfo\` <br>• the entity path added to `OrangeHRM\Entity\` <br>• the test namespace <br>• require `phpoffice/phpspreadsheet` (^3), `ext-zip`, `ext-fileinfo` | Autoloading, Doctrine, .xlsx (Q8). Missing extensions should fail `composer install`, not a request (T-R44) |
| `phpunit.xml` | `Wfo` testsuite | Tests |
| `src/lib/framework/Services.php` | `WFO_*` service constants | DI, like WorkspaceNotifications |
| `orangehrmCorePlugin/Authorization/Manager/BasicUserRoleManager.php` | In `_init()` and `computeUserRoles()`, add `WfoHr` and `WfoViewer` when `WfoRoleResolver` says so | Dynamic roles (T-R2) |
| `orangehrmAdminPlugin/Api/ModulesAPI.php` | `PARAMETER_WFO = 'wfo'` with a not-required bool rule. **A missing `wfo` key keeps the current DB status**, not `false` | Module switch. Without this, an API client that PUTs `/admin/modules` without `wfo` would switch WFO off (T-R7) |
| `src/client/src/orangehrmAdminPlugin/pages/moduleConfiguration/EditModuleConfiguration.vue` | A WFO switch next to `modules.claim` | Module switch |
| `installer/Util/AppSetupUtility.php` | Register `Fork\Wfo\Migration` on `'5.9.1'` | Schema |
| `orangehrmMaintenancePlugin/config/gdpr_purge_employee_strategy.yaml`, `gdpr_access_employee_strategy.yml` | Every WFO entity that holds employee data | FR-11.3 (T-R34) |
| Attendance sources (`AttendanceSourceService`, `AttendanceQueryService`) | WFO reads each presence source's day start from the source registry (eSSL: 08:00) and its records through `AttendanceQueryService` | One source of truth for the device day (T-R51) |

`ModuleNotAvailableSubscriber` needs no change. It blocks `/wfo` and `/api/v2/wfo` for everyone
while `ohrm_module.wfo` is 0. Admins included, so setup happens with the module on and go-live in
the future (FR-1.2, T-R1).

## 3. Plugin layout

```
src/plugins/orangehrmWfoPlugin/
  config/WfoPluginConfiguration.php    PluginConfigurationInterface, ConsoleConfigurationInterface, SchedulerConfigurationInterface
  config/routes.yaml                    pages /wfo/*, API /api/v2/wfo/*
  Api/  Api/Model/                      Endpoints (section 6), Normalizable models
  Controller/                           page controllers; File/ for downloads (AbstractFileController)
  Command/WfoEvaluateCommand.php        orangehrm:wfo:evaluate [--emp=N]
  Command/WfoSchemaCommand.php          orangehrm:wfo:schema
  Authorization/WfoHrUserRole.php, WfoViewerUserRole.php, WfoRoleResolver.php
  Dao/                                  one DAO per aggregate, plus WfoInputDao (read-only bulk loads)
  Dto/                                  search params; EmployeeInputs, DayResult, PeriodResult
  Engine/                               pure evaluation (section 5)
  Mail/WfoMailProcessor.php, templates  section 10
  Menu/WfoAdminConfigurationMenuConfigurator.php
  Service/                              WfoSettingsService, PolicyService, ScheduleService, ClientPostingService,
                                        BlockPlanService, ExceptionService, HomeTownService, AttachmentService,
                                        CorrectionService, EvaluationService, ReportService, UploadService,
                                        CsvWriter, WfoClock
  Subscriber/WfoModuleStatusSubscriber.php     module on/off log (FR-1.6)
  Subscriber/WfoEmploymentSubscriber.php       termination and re-activation (FR-5.10)
  entity/  Traits/Service/  test/
src/client/src/orangehrmWfoPlugin/       pages/, components/
installer/Migration/Fork/Wfo/            Migration.php, SchemaUpdate.php, permission/{api,screen}.yaml, menu, lang-string, mail
```

`WfoClock` is the only place that knows the time zone: `today()` and `toLocalDate()` use
`Asia/Kolkata`. Timestamps are stored in UTC (T-R37).

## 4. Data model

Rules (T-R10, T-R32, T-R34):

- Status columns are `VARCHAR(16)` with entity class constants, not ENUM.
- Every user foreign key (`created_by`, `updated_by`, `decided_by`, `user_id`) is nullable with
  `ON DELETE SET NULL`. Maintenance purge deletes users.
- Every table with employee data has a surrogate `id` and a Doctrine `ManyToOne employee` association
  (FK `emp_number` → `hs_hr_employee` ON DELETE CASCADE), so the purge and access strategies work.
- Snapshot columns (`location_id`, `subunit_id`, `job_title_id`) have **no** FK.

"Audit columns" means `created_by`, `created_at`, `updated_by` and `updated_at`.

### 4.1 Configuration

| Table / store | Content | Notes |
|---|---|---|
| `ohrm_wfo_setting` | id, `effective_from` DATE, `name`, `value`, audit columns. Unique (`name`, `effective_from`) | **Evaluation settings only**, versioned (FR-1.5): `makeup_weeks`, `allow_makeup_before`, `settling_work_days`, `half_day_excuses`. A past `effective_from` is saved only together with a re-evaluation (T-R35) |
| `hs_hr_config` through `ConfigService` | `wfo.go_live_date`, `wfo.exception_backdate_days`, `wfo.attachment_max_mb`, `wfo.hometown_visibility`, `wfo.hometown_warn_days`, `wfo.block_min_days`, `wfo.block_plan_deadline_days` | Not versioned. They don't change the meaning of past days |
| `ohrm_wfo_role_rule` | id, `role` (`HR`\|`VIEWER`), `rule_type` (`SUBUNIT`\|`JOB_TITLE`\|`USER`), `ref_id`, audit columns. Unique (`role`, `rule_type`, `ref_id`) | Who holds `WfoHr` and `WfoViewer` (Q1, Q31, Q32). **HR rules can be changed only by a `WfoHr` user, or by an Admin while no HR rule exists** (bootstrap, Q33). Every change writes history and emails WFO HR (T-R31) |
| `ohrm_wfo_policy` | id, `name` UNIQUE, `description`, `is_active`, audit columns | FR-2.1 |
| `ohrm_wfo_policy_version` | id, `policy_id`, `effective_from`, `period` (`W`\|`M`\|`Q`), `schedule_type` (`FIXED`\|`FLEX`\|`BLOCK`), `required_days`, audit columns. Unique (`policy_id`, `effective_from`) | FR-2.5. The service checks: FIXED ⇒ W; BLOCK ⇒ M or Q; `effective_from` is a period start (FR-2.8) |
| `ohrm_wfo_job_title_default` | `job_title_id` PK (FK, CASCADE), `policy_id` | FR-2.9. **Replaced by assignment rules** (`ohrm_wfo_assignment_rule`: ordered, first match wins; sub-unit, job title ANY/ONLY/EXCEPT, location, employment status; "Everyone else" = the default policy). The defaults were converted once into `ONLY [titles]` rules; this table is kept but unused |

### 4.2 Per-employee setup (all HR-only)

| Table | Columns | Notes |
|---|---|---|
| `ohrm_wfo_assignment` | id, emp, `policy_id` NULL (NULL = Exempt), `effective_from`, audit columns. Unique (emp, `effective_from`) | FR-2.6–2.8 |
| `ohrm_wfo_schedule` | id, emp, `effective_from`, `weekdays` TINYINT (bit 0 = Mon), audit columns. Unique (emp, `effective_from`) | FR-3.1–3.3. Only full-day work-week days can be chosen |
| `ohrm_wfo_client_posting` | id, emp, `from_date`, `to_date` NULL, `client_name` VARCHAR(100), `note`, audit columns | FR-2.11. Postings for one employee can't overlap (service check) |
| `ohrm_wfo_block_plan` | id, emp, `period_start`, `status` (`PENDING`\|`APPROVED`\|`REJECTED`\|`CANCELLED`\|`SUPERSEDED`), `replaces_plan_id` NULL, `note`, decision columns (`decided_by`, `decided_at`, `decision_comment`), audit columns | FR-3.6 (T-R33). Approving a plan sets the period's previous APPROVED plan to SUPERSEDED in the same transaction. At most one APPROVED and one PENDING plan per (emp, period), checked under the employee lock |
| `ohrm_wfo_block_range` | id, `plan_id` (CASCADE), `start_date`, `end_date` | One or more per plan. Each range is ≥ `block_min_days` work days and inside the period. The plan covers ≥ N work days |
| `ohrm_wfo_correction` | id, emp, `date`, `present` BOOL, `reason`, audit columns. Unique (emp, `date`) | FR-4.5 |
| `ohrm_wfo_employment_gap` | id, emp, `terminated_on`, `reactivated_on` NULL | FR-5.10. Written by `WfoEmploymentSubscriber` on `EmployeeEvents::EMPLOYEE_SAVED` (termination set → open a row with `ohrm_emp_termination.termination_date`; cleared → close it with today). The nightly run also checks, as a safety net (T-R8) |
| `ohrm_wfo_module_log` | id, `status`, `changed_at` (UTC) | FR-1.6. A switch counts from the next local day |

### 4.3 Applications

| Table | Columns | Notes |
|---|---|---|
| `ohrm_wfo_exception` | id, emp, `date`, `category` (`PERSONAL`\|`ILLNESS`\|`OFFICIAL`\|`OTHER`), `reason` VARCHAR(1000), `makeup_date` NULL, `status` (`PENDING`\|`APPROVED_MAKEUP`\|`APPROVED_WAIVED`\|`REJECTED`\|`CANCELLED`), `cancel_reason`, `raised_by_hr` BOOL, decision columns, audit columns. Index (emp, `date`) | FR-7 |
| `ohrm_wfo_hometown_request` | id, emp, `from_date`, `to_date`, `approved_from`, `approved_to`, `ended_on` NULL, `home_town`, `justification` TEXT, `status`, decision columns, audit columns | FR-8 |
| `ohrm_wfo_attachment` | id, emp, `owner_type` (`EXCEPTION`\|`HOMETOWN`), `owner_id`, `file_name` VARCHAR(100), `file_type` (from finfo), `file_size`, `content` LONGBLOB, audit columns | Stored like `ohrm_claim_attachment` (NFR-10) |
| `ohrm_wfo_attachment_access` | id, `attachment_id` (CASCADE), `user_id` (SET NULL), `action` (`VIEW`\|`DOWNLOAD`), `accessed_at` | FR-8.2. Written in the same transaction that serves the file |

### 4.4 Results, reminders and history

> Step 3 note, Ruling C: the compliance report leaves `NOT_EVALUATED` (and `NOT_YET`) days out of required and of every count, so a day nobody could judge does not lower compliance. Compliance shows "–" when required is 0.

| Table | Columns | Notes |
|---|---|---|
| `ohrm_wfo_day_result` | id, emp, `date`, unique (emp, `date`); `policy_version_id`; `expected` (`NONE`\|`SCHEDULED`\|`BLOCK`); `makeup_named` BOOL; `status` (`ATTENDED`, `ATTENDED_MANUAL`, `EXCUSED`, `EXCUSED_PENDING`, `MISSED_OPEN`, `MADE_UP`, `VIOLATION`, `NOT_EVALUATED`, `EXTRA`, `NOT_YET`); `reason` (`HOLIDAY`\|`LEAVE`\|`HOMETOWN`\|`WAIVED`\|`CLIENT_POSTING`\|`NO_SCHEDULE`\|`TERMINATED`\|`NO_PRESENCE_SOURCE`); `present_source` (`DEVICE`\|`MANUAL`); `web_punch_only`; `device_in`, `device_out` TIME; `makeup_day`; `makeup_for`; `window_end`; `flag_no_approval`; `is_final`; snapshots; `evaluated_at` | Rows for every expected day, every EXTRA present day and every NOT_YET future expected day up to today + 28. Indexes (`date`, `status`) and (`date`, `location_id`) |
| `ohrm_wfo_period_result` | id, emp, `period_start`, unique (emp, `period_start`); `period_end`, `policy_version_id`, `required`, `achieved`, `excused`, `made_up`, `open_misses`, `violations`, `no_approval_flags`, `coverage` (BLOCK), `pace` (`ON_TRACK`\|`BEHIND`), `status` (`IN_PROGRESS`\|`COMPLIANT`\|`VIOLATION`\|`NOT_EVALUATED`), `is_final`, snapshots | One row per employee per period |
| `ohrm_wfo_reminder` | id, emp, `miss_date`, `sent_at`. Unique (emp, `miss_date`) | FR-10.3, sent once (T-R36) |
| `ohrm_wfo_history` | id, `entity`, `entity_id`, emp NULL, `action`, `old_value` JSON, `new_value` JSON, `user_id`, `created_at` | FR-11.1. Written by the services. Read through `GET /history` (T-R45) |

## 5. Evaluation engine

### 5.1 Inputs (`WfoInputDao`, bulk-loaded in batches of 50 employees)

| Input | Rule |
|---|---|
| Employee | Joined date. Location chosen by the same rule as `HolidayService::getEmployeeLocationId()`, because `hs_hr_emp_locations` may have several rows (T-R39). Sub-unit and job title as snapshots |
| WFO setup | Assignments, policy versions, schedules, client postings, APPROVED block plans with their ranges, corrections, exceptions, home-town requests (approved dates, cut at `ended_on`), employment gaps, module log, versioned settings |
| Work week | The single `ohrm_work_week` row. Full, half and non-working days |
| Holidays | Through one DAO method using `HolidayDao` semantics for the employee's location (org-wide plus location). It **expands recurring holidays** per year and keeps half days. Optional holidays aren't read (T-R16) |
| Leave | `ohrm_leave` by `emp_number` and `date`, grouped per date. **Full day** if any row with status 2 or 3 has `duration_type = FULL_DAY`, or SUM(`length_days`) over status 2 and 3 is ≥ 1. **Half** if 2–3 rows exist but aren't full. **Pending** if a status-1 row exists and no excusing row. Statuses 4 and 5 are ignored (T-R20) |
| Presence | Through `AttendanceQueryService` (attendance sources): the employee's records punched in or out from any source in `wfo.presence_sources` (default `["essl"]`), whatever that source's module status now: records made while it was on stay evidence. Edited punches count. Work day = the day start of the source, from the attendance source registry (eSSL 08:00), **the same rule as the import** (T-R51). `device_in` and `device_out` are the min and max presence-source times across the day's records, shown only. `web_punch_only` = records exist but none is from a presence source (T-R19 unchanged). `getRecordsFromSources($keys, ...)` returns the records of **all** sources; `$keys` only names the presence sources the caller looks for (it filters by them itself, so it can also tell web-only days) |

**No active presence source.** For days on or after the date the last configured presence source
became inactive (from the attendance source status log), the day is `NOT_EVALUATED` with reason
`NO_PRESENCE_SOURCE` and is not finalised, so it is evaluated again once a source is active. Needs
Setup leaves out "not seen" while no configured source is active, and WFO Settings and Needs Setup
show a banner.

**`wfo.presence_sources` is current-only** (a config value, not dated like the evaluation
settings). Re-evaluating a non-final day uses today's list; the WFO history keeps every change.

### 5.2 Algorithm (one employee, range = max(go-live, first assignment) to today + 28)

1. **Calendar day state** for each date:
   - which policy version applies (or Exempt);
   - whether there's a client posting;
   - employment (joined, gaps);
   - module on or off;
   - the work-week type (full, half, off);
   - holiday (full or half);
   - leave (full, half or pending);
   - home town.
2. **Expected** (FIXED and BLOCK only; T-R15).
   - FIXED: work-week days whose weekday is in the schedule in force.
   - BLOCK: work-week days inside approved ranges.
   - Holidays stay **expected** and get excused in step 4 (T-R16).
   - No expected days when the employee is Exempt, on a client posting, not employed, the module
     was off, or it's before go-live.
   - FIXED with no valid schedule (wrong day count for the version, or a weekday off the work week)
     → `NOT_EVALUATED/NO_SCHEDULE`, and the employee goes on Needs setup (T-R18).
   - `makeup_named` marks a date named in an approved exception. It's display only (FR-6.2) and
     doesn't make the day expected.
3. **Presence.** A correction wins; otherwise presence from a configured presence source (5.1).
4. **Excuses**, in order: home town → holiday → full-day leave → approved-waived exception. Half-day
   leave or holiday excuses only if `half_day_excuses` is on. Pending leave → `EXCUSED_PENDING`. An
   excused day counts as done.
5. **Misses and windows** (FR-5.4, FR-1.6; T-R13). For an expected, non-present, non-excused day
   *m* (a past day):
   - `end = Sunday(week of m) + 7 × makeup_weeks(setting on m)`.
   - Loop until stable:
     - `end += calendar days in (m, end] with the module off`;
     - `end += k work days`, where *k* = work days in (m, end] that are excused (home town,
       holiday, full-day leave) or under a client posting, and not counted before.
   - The loop stops once `end` passes the end of the evaluated range (today + 28); an open-ended
     client posting would otherwise never settle. The miss then stays MISSED_OPEN (plan ruling 7).
   - BLOCK misses are also capped at the end of their quarter (FR-5.3).
   - With requirement dates: S15 gives 31 Jan; S21 gives Fri 29 Jan.
6. **Make-up matching** (FR-5.2; T-R14).
   - Candidates: present work days that aren't expected, in date order.
   - First, a candidate that is an approved exception's named make-up date goes to that exception's
     miss.
   - Then each remaining candidate goes to the eligible open miss with the **earliest window end**.
     Eligible means:
     - candidate > miss, and candidate ≤ window end; or
     - candidate < miss, only if `allow_makeup_before` is on and the miss's exception was approved
       before the candidate date.
   - Each candidate is used at most once. Under FLEX a candidate may also count towards `achieved`
     (T-R22).
7. **Status.** (Plan rulings 1 and 6: *asOf* is today once local time is 23:30, else yesterday; days
   up to *asOf* are past. While none of the configured presence sources is active, an expected day
   that isn't present, corrected or excused is NOT_EVALUATED/NO_PRESENCE_SOURCE, never final, and never a
   VIOLATION.)
   - MADE_UP when matched.
   - VIOLATION when `window_end` < today, the miss is final, and every day up to `window_end` is
     final.
   - NOT_EVALUATED/TERMINATED when a gap or termination falls inside the window (T-R21).
   - MISSED_OPEN otherwise.
   - Future expected days → NOT_YET.
   - `flag_no_approval` when no APPROVED_* exception exists for the date.
8. **Finality.** A day is final when today is at least `settling_work_days` work days after it.
   (Plan ruling 2: work-week days, full or half, in (*d*, *asOf*].)
   FIXED weeks with no valid schedule write no day rows; the week's period is NOT_EVALUATED with
   `required` 0 (plan ruling 3). Until exceptions exist (step 3), every miss has `flag_no_approval`, and
   `allow_makeup_before` has no effect.
9. **Periods** (T-R17, T-R24). Definitions:
   - `total` = work-week days in the period where the employee is employed, the module is on, and
     there's no client posting;
   - `available` = `total` − (holiday, full-day leave and home-town days).
   - **FIXED:** required = expected − excused. Achieved = attended + made up.
   - **FLEX:** required = floor(N × available ÷ total). Achieved = present work days.
     - Pace = BEHIND when achieved < floor(required × available-so-far ÷ available).
   - **BLOCK:** required = floor(N × available ÷ total).
     - Coverage = work days (holidays excluded) in approved ranges.
     - V4 = coverage < required at the period end, or at the plan deadline with no approved plan.
     - V1 = any block-day miss that ends VIOLATION.
     - Progress = attended + made up + excused block days.
   - A period is a VIOLATION if it has any V1, V3 or V4; COMPLIANT when it has ended, all its days
     are final and there's no violation; IN_PROGRESS otherwise.

### 5.3 Running it

- **One entry point**, `EvaluationService::evaluate(empNumbers)`. Per employee it:
  - takes a lock: `GET_LOCK('wfo_emp_<n>', 10)`;
  - loads the inputs and runs the engine;
  - replaces that employee's day and period rows in one transaction;
  - releases the lock.

  The same lock guards every WFO write for that employee (T-R40, T-R54).
- **Nightly**: `orangehrm:wfo:evaluate`, run with `->cron('30 23 * * *')->timezone('Asia/Kolkata')`:
  - exits if the module is off;
  - evaluates all employees with any assignment;
  - runs the employment-gap safety check;
  - queues FR-10.3 reminders (using `ohrm_wfo_reminder`);
  - calls `EmailQueueService::sendAllPendingMails()`.
  - Budget: 150 employees × ≤ 400 days in memory, well under a minute.
- **On write**: every service write that changes an employee's inputs calls `evaluate([emp])` after
  commit. This covers schedule, assignment, posting, plan decision, exception or home-town decision
  and correction. My WFO is then current at once.
- **Re-run**: `POST /api/v2/wfo/evaluations {empNumber?}` (WfoHr). It runs synchronously, because
  whole-history evaluation needs no range (T-R53).
- **Live overlay** (T-R11): for non-final dates, `ReportService` takes the stored expected and
  NOT_YET rows and overlays presence and corrections queried live. This gives Attended, Not yet, or
  "Missed" for today after the day ends. My WFO upcoming days come from the stored future NOT_YET
  rows. Leave and holiday changes reach the results at the next write or nightly run; the pages say
  "results update nightly".

Step 2a notes: settings and policy-version edits don't evaluate on write; the nightly run or
`POST /evaluations` covers them. An employee is skipped in a batch when their stored `evaluated_at` is
later than the batch's load time. Clearing the go-live date makes the next run delete the stored results.

### 5.4 Side effects outside the engine (T-R45)

- **Approving a home-town period** (`HomeTownService`), in one transaction under the employee lock:
  - cancel PENDING and APPROVED exceptions dated inside it, with `cancel_reason = HOMETOWN`;
  - clear named make-up dates inside it;
  - email the employee once with the list.
- **Applying for a home-town period** is refused while the employee is on a BLOCK policy (Q21).
- **Self-decision is refused** (T-R25): HR can't decide, raise on behalf of, or correct their own
  records, or change their own assignment or posting. Another HR user must do it.

## 6. REST API (all under `/api/v2/wfo`)

Authorization comes only from data groups granted to roles (section 8). Services add:

- the self-decision rule;
- owner checks on `/my/*`.

Every `/my/*` lookup is by `(id, authUser.empNumber)` and returns 404 on a mismatch (T-R26).
Users with no employee get 403 on `/my/*` (T-R48).

Bodies are JSON. Files are base64 attachments (`RequestParams::getAttachmentOrNull`,
`Rules::BASE_64_ATTACHMENT`), sent **one per request**, like `ClaimAttachmentAPI` (T-R4).

| Endpoint | Methods | Roles | Req |
|---|---|---|---|
| `/settings` | GET, PUT | Admin | FR-1.4, 1.5 |
| `/role-rules` | GET; POST, DELETE: VIEWER rules Admin; HR rules WfoHr (Admin only while none exist) | Admin, WfoHr | Q33 |
| `/policies`, `/policies/{id}`, `/policies/{id}/versions` | CRUD (delete only when unused) | Admin | FR-2.1–2.5 |
| `/assignment-rules`, `/assignment-rules/{id}`, `/assignment-rules/order`, `/default-policy` | CRUD, reorder, GET/PUT | Admin, WfoHr | FR-2.9 (replaces `/job-title-defaults`) |
| `/assignment-rule-preview`, `/assignment-rule-runs` | GET `?effectiveFrom`; POST `{effectiveFrom}` | WfoHr | FR-2.9 |
| `/corrections` | GET, POST, DELETE | WfoHr | FR-4.5 |
| `/evaluations` | POST `{empNumber?}` | WfoHr | §5.3 |
| `/assignments` | GET, POST (single or bulk by filter) | WfoHr | FR-2.6–2.8 |
| `/employees/{empNumber}/schedules` | GET, POST | WfoHr (viewers GET) | FR-3.1–3.3 |
| `/client-postings` | GET, POST, PUT (end), DELETE | WfoHr | FR-2.11 |
| `/schedule-uploads` | POST `{file: base64}` → `{uploadId, rows}`; PUT `{uploadId, saveValidRows: true}` | WfoHr | FR-3.4, 3.5 |
| `/needs-setup` | GET | WfoHr, WfoViewer | FR-2.10 |
| `/my/summary`, `/my/days` | GET | ESS | FR-3.8, 9.7 |
| `/my/block-plans` | GET, POST `{periodStart, ranges[], note}`, PUT cancel | ESS (BLOCK policy only; after the deadline → 422) | FR-3.6 |
| `/block-plans` | GET, PUT decision, POST (enter for an employee) | WfoHr (viewers GET) | FR-3.6 |
| `/my/exceptions` | GET, POST, PUT cancel | ESS (not Exempt) | FR-7.1–7.3 |
| `/my/exceptions/{id}/attachments`, `/my/hometown-requests/{id}/attachments` | GET, POST (one file), DELETE (while pending) | ESS (owner) | FR-7.1, 8.1 |
| `/exceptions` | GET, PUT decision, POST on behalf | WfoHr (viewers GET) | FR-7.4–7.10 |
| `/my/hometown-requests` | GET, POST, PUT cancel | ESS. POST → 403 if `hometown_visibility = approvers_only`; 422 on a BLOCK policy | FR-8 |
| `/hometown-requests` | GET, PUT decision or end early, POST on behalf | WfoHr (viewers GET) | FR-8.3–8.6 |
| `/corrections` | GET, POST, DELETE | WfoHr | FR-4.5 |
| `/reports/daily`, `/reports/compliance`, `/reports/compliance/{empNumber}/days` | GET (paged) | WfoHr, WfoViewer | FR-6, 9 |
| `/history?entity&entityId` | GET | WfoHr, WfoViewer; ESS for own records | FR-11.1 |
| `/evaluations` | POST | WfoHr | FR-5.9 |

The Requests page uses three tabs: exceptions, home town, block plans. Each tab is a simple paged
query, with pending counts as badges (T-R41).

> Step 3 notes. Ruling D: CSV status and reason columns use readable English labels (language strings, code as fallback), not raw codes. Ruling E: the compliance report API and the CSVs refuse a range over 366 days (422). Validation failures (422) carry the specific validation message in `error.message`, not a generic one.

**File routes** (`AbstractFileController`, under `/wfo` so the module switch covers them). These
aren't covered by `ScreenAuthorizationSubscriber`, so **each controller checks access itself** (T-R9):

| Route | Access | Headers |
|---|---|---|
| `/wfo/attachments/{id}` | Owner, WfoHr, WfoViewer. Logs VIEW or DOWNLOAD | `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox`. `Content-Type` from finfo. PDFs always `attachment`; PNG/JPEG `inline` for the viewer (T-R27) |
| `/wfo/export/daily.csv`, `/wfo/export/compliance.csv`, `/wfo/export/compliance-days.csv` | WfoHr, WfoViewer | `CsvWriter`: UTF-8 BOM, every cell quoted, cells starting with `=` `+` `-` `@` TAB or CR prefixed with `'` (T-R28) |
| `/wfo/export/schedule-template.xlsx` | WfoHr | Policy names are escaped the same way |

**File handling** (T-R29):

- **Attachments:**
  - the type is detected with finfo and must agree with the extension;
  - the file name is stripped of any path and cut to 100 characters;
  - the size and type limits come from settings;
  - at most 5 files per request, checked in the service.
- **Spreadsheet** (base64, at most 2 MB):
  - .xlsx is read with `setReadDataOnly(true)`, `setReadEmptyCells(false)` and a read filter that
    stops after 2,000 rows;
  - the decompressed size of `xl/worksheets/*` is capped at 20 MB, checked with `ZipArchive` before
    loading, as zip-bomb protection;
  - .csv is read with `fgetcsv` and BOM handling.
- **Upload handshake:**
  - the result is stored in the cache under a `bin2hex(random_bytes(16))` key with
    `{userId, rows}`, for 1 hour;
  - PUT rejects another user's key;
  - PUT **re-validates** every row before saving.

## 7. Pages and menu

> Step 3 note: the Requests page is at `/wfo/viewRequests` (not `/wfo/requests`); the compliance report is at `/wfo/complianceReport`. Ruling G: Apply for Exception offers dates from today minus the backdate days to today + 28 (the stored range); the API still accepts later dates. Revisit if users ask.

| Route | Page | Menu | Roles |
|---|---|---|---|
| `/wfo/myWfo` | `my-wfo` (FIXED, FLEX or BLOCK layout; BLOCK includes plan editing) | WFO > My WFO | ESS |
| `/wfo/applyException` | `apply-exception` | WFO > Apply for exception | ESS |
| `/wfo/otherRequests` | `hometown-request`. No menu item; linked from My WFO only. Redirects to My WFO when `hometown_visibility = approvers_only` (T-R47) | — | ESS |
| `/wfo/requests` | `wfo-requests` (3 tabs, document viewer, history panel) | WFO > Requests | WfoHr, WfoViewer |
| `/wfo/dailyReport` | `wfo-daily-report` | WFO > Daily report | WfoHr, WfoViewer |
| `/wfo/complianceReport` | `wfo-compliance-report` | WFO > Compliance report | WfoHr, WfoViewer |
| `/wfo/schedules` | `wfo-schedules` (policy, weekdays, client posting, upload) | WFO > Schedules | WfoHr |
| `/wfo/needsSetup` | `wfo-needs-setup` | WFO > Needs setup | WfoHr, WfoViewer |
| `/wfo/hrTeam` | `wfo-hr-team` (WFO HR list, Q33) | WFO > HR team | WfoHr |
| `/wfo/policies` | `wfo-policies` | Admin > Configuration > WFO Policies | Admin |
| `/wfo/settings` | `wfo-settings` (settings and the viewer list) | Admin > Configuration > WFO Settings | Admin |

How the menu behaves:

- The menu shows each item to the roles granted its screen. A plain ESS user therefore sees only My
  WFO and Apply for exception.
- Both Admin items' screens belong to the `wfo` module, so they're hidden while it's off
  (`MenuDao` filters on module status).
- Both Admin items use `WfoAdminConfigurationMenuConfigurator`, so they're highlighted under Admin,
  following the `OptionalHolidayMenuConfigurator` pattern (T-R3).
- The menu is cached per session, so a user who gains or loses an HR or viewer role sees the change
  at their next login. This is documented, and the migration calls
  `MenuService::invalidateCachedMenuItems()` (T-R42).

Pages follow `frontend-pages` and use the oxd components. The layouts are in the mock UI canvas.
Before go-live, My WFO and Apply show "WFO starts on <date>" (T-R1).

## 8. Roles and permissions

**`WfoRoleResolver::rolesFor(user)`**:

- `WfoHr` if the user's employee is in an HR-rule sub-unit (or a descendant, using the `ohrm_subunit`
  nested set `lft`/`rgt`), or the user is listed by name;
- `WfoViewer` likewise, from VIEWER rules (job title, sub-unit, user).

Users referenced by `ohrm_oauth2_client.client_credentials_user_id` (service accounts such as
`essl-sync`) never get either role (T-R30). The result is cached for the request.

`ohrm_user_role` gets two rows: `WfoHr` and `WfoViewer`, with `is_assignable = 0` and
`is_predefined = 1`.

| Data group | Admin | WfoHr | WfoViewer | ESS |
|---|---|---|---|---|
| `apiv2_wfo_settings`, `apiv2_wfo_policies`, `apiv2_wfo_job_title_defaults` (removed: see `apiv2_wfo_assignment_rules`) | CRUD | — | — | — |
| `apiv2_wfo_role_rules` | CRUD (VIEWER; HR only to bootstrap) | CRUD | — | — |
| `apiv2_wfo_assignments`, `apiv2_wfo_schedules`, `apiv2_wfo_client_postings`, `apiv2_wfo_schedule_uploads`, `apiv2_wfo_corrections`, `apiv2_wfo_evaluations` | — | CRUD | R (schedules) | — |
| `apiv2_wfo_block_plans`, `apiv2_wfo_exceptions`, `apiv2_wfo_hometown_requests` | — | CRUD | R | — |
| `apiv2_wfo_reports`, `apiv2_wfo_needs_setup`, `apiv2_wfo_history` | — | R | R | R (own history only, service check) |
| `apiv2_wfo_my_*` | — | — | — | CRUD |

Admins who have an employee record also hold ESS (`computeUserRoles`), so they get the `my_*`
endpoints that way (T-R48). Screens are granted with the same split.

## 9. Spreadsheet upload

- `UploadService` checks each row through the same service methods as a single save, in dry-run
  mode, so the rules can't drift.
- Columns: `Employee Id`, `Policy` (name or `Exempt`), `Weekdays`, `Block start`, `Client`,
  `Client from`, `Client to`, `Effective from`. Dates may be `YYYY-MM-DD`, `DD-MM-YYYY` or Excel
  serial numbers.
- Each row is saved in its own transaction under the employee lock, then evaluated. The upload
  writes a history entry (`UPLOAD`).

## 10. Email (T-R5)

> Step 3 note, Ruling F: the templates live in `src/plugins/orangehrmWfoPlugin/Mail/templates/en_US/` (EmailService reads plugin paths only), not in the migration folder. Step 3 seeds only `wfo.exception.submitted`, `wfo.exception.decided` and `wfo.makeup.reminder`.

Seeded rows:

- `ohrm_email`: `wfo.exception.submitted`, `wfo.exception.decided`, `wfo.hometown.submitted`,
  `wfo.hometown.decided`, `wfo.blockplan.submitted`, `wfo.blockplan.decided`,
  `wfo.request.auto_cancelled`, `wfo.makeup.reminder`, `wfo.roles.changed`;
- `ohrm_email_template` (en_US subject and body files in `installer/Migration/Fork/Wfo/mail/`);
- `ohrm_email_processor` → `OrangeHRM\Wfo\Mail\WfoMailProcessor`.

`WfoMailProcessor` resolves recipients:

- "WFO HR" expands the HR rules to employees with a work email, de-duplicated, excluding the person
  who acted;
- "employee" is the request owner.

`queueEmailNotifications` does nothing when mail isn't configured. The settings page shows a
warning in that case.

## 11. Migration (`installer/Migration/Fork/Wfo/`)

`SchemaUpdate::apply()` is idempotent piece by piece. Each seed is checked before it's inserted,
using the helpers in `Fork/LeavePolicy/SchemaUpdate.php`.

| Piece | Existence key |
|---|---|
| Tables (section 4) | Table name |
| `ohrm_module` `wfo`, status 0 | Name |
| `ohrm_user_role` `WfoHr`, `WfoViewer` | Name |
| Data groups and permissions (section 8) | Data group name, plus (role, data group) |
| Screens | (module, action URL) |
| Menu items | (title, parent) |
| Menu configurators | Screen |
| `ohrm_i18n_group` `wfo`, created **before** the lang strings (T-R6) | Name |
| Lang strings | Helper upsert |
| Email rows and processor (section 10) | Name |
| Default `ohrm_wfo_setting` rows (`effective_from` = 1970-01-01) | (name, effective_from) |
| `hs_hr_config` keys | Key |
| Policies "Standard", "Managers", "Remote – quarterly block", **inactive and with no versions**. HR or an Admin adds versions on period starts (T-R38) | Name |

Other points:

- `orangehrm:wfo:schema` re-runs the update; production is already on 5.9.1.
- The migration ends with `MenuService::invalidateCachedMenuItems()`.
- `docs/fork-wfo.md` has the rollback SQL in FK order, covering tables, module, roles, data groups,
  screens, menus, i18n group and strings, email rows and config keys. It's tested in step 1:
  install, roll back, install again (T-R43).

## 12. Testing

The engine tests use an `EmployeeInputsBuilder`, so each test reads like a row of the requirement
scenarios.

| Layer | Cases |
|---|---|
| Engine | <br>• S1–S25, S16a with exact dates (S15 → 31 Jan, S21 → 29 Jan); <br>• the earliest-window-end counter-example; <br>• a window extended beyond 35 days; <br>• FIXED with no valid schedule; <br>• FLEX pro-rata against the glossary example (6); <br>• BLOCK pro-rata and V4 at the deadline; <br>• FIXED → FLEX double count; <br>• recurring and half-day holidays; <br>• a half-day work-week day; <br>• seeded random invariants (a fixed seed; two schedules; 0–3 misses a week; random presence): each candidate used at most once; no VIOLATION on a non-final day; period sums equal day sums (T-R50) |
| DAO | <br>• presence: device record only; web record with a device punch-out; device record plus a later web record with a device punch-out on the same day (`b55aba85b`); web only; a 07:30 punch; <br>• leave grouping (AM + PM, statuses 4 and 5, pending); <br>• location holidays, including multiple location rows; <br>• optional holidays not read |
| Roles | Sub-unit descendant; job title; named user; service account excluded; menu items per role; Admin items hidden while the module is off and highlighted when on |
| Services | <br>• period-start validation; <br>• overlaps, and one active application per date; <br>• block plan supersede and the deadline; <br>• self-decision refused; <br>• home-town approval auto-cancels exceptions; <br>• HR-rule bootstrap and lock-out |
| API | <br>• the permission matrix (non-HR ESS → 403 on HR endpoints; Admin → 403 on HR endpoints); <br>• IDOR with another employee's ids on every `/my/*` and attachment route; <br>• module off → 403 |
| File controllers | Owner, other employee, viewer, Admin; headers; access log written |
| CSV | Formula escaping |
| Purge and access | Purge an employee who decided requests (FK SET NULL) and one who applied; the access export includes attachments |
| Migration | Run twice; run after a simulated partial failure |
| Command | Module off → no-op; reminders sent once; concurrent write and nightly run under the lock |

## 13. Delivery plan

| Step | Content |
|---|---|
| 1 | Skeleton, module switch, migration and rollback, roles and resolver, menu, settings, HR team, policies, assignments, schedules, client postings, Needs setup |
| 2 | Engine and inputs, nightly command, on-write evaluation, live overlay, daily report, My WFO (FIXED), corrections |
| 3 | Exceptions with attachments and decisions, compliance report, CSV exports, emails, history panel |
| 4 | FLEX and BLOCK: block plans, deadline, period results |
| 5 | Home-town requests (hidden entry), documents, access log, spreadsheet upload and template |

Each step goes on its own `feat/wfo-*` branch, with tests and `php-cs-fix`, and is merged `--no-ff`.

**Deploying:**

1. Install `vendor/` fresh (the `installed.json` trap) and check that `ext-zip` and `ext-fileinfo`
   are present.
2. Run `orangehrm:wfo:schema`, then `cache:clear`.
3. Check the cron entry for `orangehrm:run-schedule` (NFR-9). Check `post_max_size` ≥ 8M and nginx
   `client_max_body_size` ≥ 8m, for a base64 5 MB file.
4. **Turn the module on**, with `wfo.go_live_date` in the future (T-R1).
5. An Admin bootstraps the first HR rule. HR sets the remaining rules, policies, schedules and
   postings.
6. On the go-live date, evaluation starts by itself.

## 14. Open technical items

| # | Item | Plan |
|---|---|---|
| T1 | The fork patch in `BasicUserRoleManager` touches core authorization | Keep it to two `if` lines that call the resolver. Cover it with tests that existing roles are unchanged |
| T2 | LONGBLOB attachments grow backups | Low volume (≤ 5 × 5 MB per request). Revisit if needed |
| T3 | A supervisor view (Q2) | Later: a read-only report filter limited to subordinates |
| T4 | Minimum time in the office (FR-4.3) | Deferred (T-R52). `device_in` and `device_out` are kept for display |

## 15. Review resolution

The review's findings and where each is fixed:

- **Feasibility.**
  - T-R1 (configure while the module is on): sections 2 and 13, and FR-1.2.
  - T-R2 (dynamic roles): sections 1, 7 and 8.
  - T-R3 (Admin menu highlighting): section 7.
  - T-R4 (JSON and base64 files, one per request): section 6.
  - T-R5 (email seeds and processor): section 10.
  - T-R6 (i18n group before lang strings): section 11.
  - T-R7 (missing outside changes, ModulesAPI default): section 2.
  - T-R8 (termination events): section 4.2.
  - T-R9 (file controllers check access themselves): section 6.
  - T-R10 (VARCHAR, not ENUM): section 4.
- **Algorithm.**
  - T-R11 (today's results via a live overlay): section 5.3.
  - T-R12 (whole-history evaluation): sections 1, 5.2 and 5.3.
  - T-R13 (window units): section 5.2 step 5, and FR-5.4 and FR-1.6.
  - T-R14 (earliest window end): section 5.2 step 6, FR-5.2 and S16a.
  - T-R15 (named make-up dates aren't expected): section 5.2 step 2.
  - T-R16 (holidays as excuses, recurring and half-day): sections 5.1 and 5.2.
  - T-R17 (BLOCK pro-rata and coverage): section 5.2 step 9.
  - T-R18 (FIXED with no valid schedule): section 5.2 step 2.
  - T-R19 (device day by punch-in, as the import does): section 5.1.
  - T-R20 (leave grouping): section 5.1.
  - T-R21 (only termination cuts a window): section 5.2 step 7.
  - T-R22 (FIXED → FLEX double count allowed): section 5.2 step 6 and FR-5.6.
  - T-R23 (impossible S16 fixture): S16 fixed in the requirements.
  - T-R24 (FLEX pace): section 5.2 step 9.
- **Security.**
  - T-R25 (self-decision): section 5.4.
  - T-R26 (IDOR on `/my/*`): section 6.
  - T-R27 (medical document headers): section 6.
  - T-R28 (CSV formula injection): section 6.
  - T-R29 (upload hardening and handshake): section 6.
  - T-R30 (service accounts): section 8.
  - T-R31 (role changes logged and emailed): section 4.1.
- **Data model.**
  - T-R32 (user FKs `SET NULL`, no FKs on snapshots): section 4.
  - T-R33 (block plans and ranges): section 4.2.
  - T-R34 (employee associations, purge and access): sections 2 and 4.
  - T-R35 (only evaluation settings versioned): section 4.1.
  - T-R36 (reminder table): section 4.4.
  - T-R37 (time zone, `WfoClock`): section 3.
  - T-R38 (seeded policies without versions): section 11.
  - T-R39 (one location rule): section 5.1.
- **Concurrency.**
  - T-R40 (per-employee lock): section 5.3.
  - T-R41 (three tabs): section 6.
- **Migration.**
  - T-R42 (seed list and keys, menu cache): sections 7 and 11.
  - T-R43 (rollback tested): section 11.
  - T-R44 (PHP extensions): sections 2 and 13.
- **Coverage.**
  - T-R45 (home-town side effects, pro-rata, history, exception attachments): sections 5.4 and 6.
  - T-R46 (BLOCK employees can't apply for home town): sections 5.4 and 6, and Q21.
  - T-R47 (hidden home-town page redirects): section 7.
  - T-R48 (users with no employee): sections 6 and 8.
- **Testing.**
  - T-R49 (the missing risky cases): section 12.
  - T-R50 (seeded random invariants): section 12.
- **Simplification.**
  - T-R51 (one device day constant): section 2.
  - T-R52 (minimum time deferred): section 14, T4, and FR-4.3.
  - T-R53 (one re-run endpoint): section 5.3.
  - T-R54 (per-employee lock for every write): section 5.3.
