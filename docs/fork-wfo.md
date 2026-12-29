# Fork patch: WFO (Work-From-Office compliance)

Not part of upstream OrangeHRM. The `wfo` module tracks whether employees come to the office as often
as their WFO policy requires. Design: `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md`.
Code: `src/plugins/orangehrmWfoPlugin/`.

## Why a separate module

- Its own `ohrm_module` row (`wfo`), so **Admin → Configuration → Modules** can switch it off. It
  starts **disabled** (status 0).
- Two dynamic user roles, `WfoHr` and `WfoViewer` (`is_assignable = 0`, `is_predefined = 1`). They are
  never assigned on a user; later steps compute them from `ohrm_wfo_role_rule`.

## Schema (step 1)

All tables are prefixed `ohrm_wfo_`. Rules:

- Status and enum-like columns are `VARCHAR(16)` with entity class constants, never ENUM.
- Every user FK (`created_by`, `updated_by`, `user_id`) is nullable with `ON DELETE SET NULL`.
- `emp_number` FKs to `hs_hr_employee` use `ON DELETE CASCADE`.
- Snapshot columns have no FK.
- "Audit columns" = `created_by`, `created_at`, `updated_by`, `updated_at`. Timestamps are UTC.

| Table | Content |
|---|---|
| `ohrm_wfo_setting` | Versioned evaluation settings (`name`, `value`, `effective_from`), audit. Unique (`name`, `effective_from`) |
| `ohrm_wfo_role_rule` | `role` (`HR`/`VIEWER`), `rule_type` (`SUBUNIT`/`JOB_TITLE`/`USER`), `ref_id`, audit. Unique (`role`, `rule_type`, `ref_id`) |
| `ohrm_wfo_policy` | `name` (unique), `description`, `is_active`, audit |
| `ohrm_wfo_policy_version` | `policy_id` (CASCADE), `effective_from`, `period`, `schedule_type`, `required_days`, audit. Unique (`policy_id`, `effective_from`) |
| `ohrm_wfo_job_title_default` | `job_title_id` (PK, CASCADE), `policy_id` (RESTRICT). Replaced by assignment rules; kept, never read or written |
| `ohrm_wfo_assignment` | emp, `policy_id` (NULL = Exempt, RESTRICT), `effective_from`, audit. Unique (emp, `effective_from`) |
| `ohrm_wfo_schedule` | emp, `effective_from`, `weekdays` (bit 0 = Monday), audit. Unique (emp, `effective_from`) |
| `ohrm_wfo_client_posting` | emp, `from_date`, `to_date` (NULL = open), `client_name`, `note`, audit |
| `ohrm_wfo_module_log` | `status`, `changed_at` (UTC) |
| `ohrm_wfo_history` | `entity`, `entity_id`, emp (NULL), `action`, `old_value`/`new_value` (JSON), `user_id`, `created_at` |
| `ohrm_wfo_day_result` | emp, `date`, `policy_version_id` (SET NULL), `expected`, `status`, `reason`, `present_source`, `web_punch_only`, `device_in`/`device_out`, make-up and window dates, `flag_no_approval`, `is_final`, snapshots (no FK), `evaluated_at`. Unique (emp, `date`); indexes (`date`, `status`), (`date`, `location_id`) |
| `ohrm_wfo_period_result` | emp, `period_start`, `period_end`, `policy_version_id` (SET NULL), counts (`required`, `achieved`, `excused`, `made_up`, `open_misses`, `violations`, `no_approval_flags`), `coverage`, `pace`, `status`, `is_final`, snapshots (no FK), `evaluated_at`. Unique (emp, `period_start`) |
| `ohrm_wfo_correction` | emp, `date`, `present`, `reason`, audit. Unique (emp, `date`) |
| `ohrm_wfo_employment_gap` | emp, `terminated_on`, `reactivated_on` (NULL = still terminated) |
| `ohrm_wfo_assignment_rule` | `sort_order`, `policy_id` (NULL = Exempt, RESTRICT), `subunit_ids`, `include_children`, `job_title_mode` (`ANY`/`ONLY`/`EXCEPT`), `job_title_ids`, `location_ids` (JSON int lists; empty = any), `emp_status_ids` (no longer used: always `[]`, kept for rollback), `emp_numbers` (JSON, NULL = organisation rule; a list = a rule naming those employees), audit |
| `ohrm_wfo_exception` | emp, `date`, `category` (`PERSONAL`/`ILLNESS`/`OFFICIAL`/`OTHER`), `reason` (≤ 1000), `makeup_date` (NULL), `status` (`PENDING`/`APPROVED_MAKEUP`/`APPROVED_WAIVED`/`REJECTED`/`CANCELLED`), `cancel_reason`, `raised_by_hr`, `decided_by` (SET NULL), `decided_at`, `decision_comment`, audit. Indexes (emp, `date`), (`status`). One active (pending or approved) per emp and date, checked by `ExceptionService` under the employee lock |
| `ohrm_wfo_attachment` | emp, `owner_type` (`EXCEPTION`/`HOMETOWN`), `owner_id`, `file_name`, `file_type` (from finfo), `file_size`, `content` (LONGBLOB), audit. Index (`owner_type`, `owner_id`) |
| `ohrm_wfo_attachment_access` | `attachment_id` (CASCADE), `user_id` (SET NULL), `action` (`VIEW`/`DOWNLOAD`), `accessed_at` (UTC) |
| `ohrm_wfo_reminder` | emp, `miss_date`, `sent_at` (UTC). Unique (emp, `miss_date`) |

Policy FKs are RESTRICT: a policy in use is deactivated, not deleted (SET NULL on an assignment would
silently make the employee Exempt).

## Seeds

- `ohrm_module` `wfo` (status 0); roles `WfoHr`, `WfoViewer`; `ohrm_i18n_group` `wfo` (before the lang
  strings).
- Data groups `apiv2_wfo_*` with their API permissions (`permission/api.yaml`) and screens
  (`permission/screen.yaml`). Added with evaluation and rules: `apiv2_wfo_corrections` (WfoHr: read, create,
  delete), `apiv2_wfo_evaluations` (WfoHr: create), `apiv2_wfo_assignment_rules` (Admin and WfoHr: CRUD),
  `apiv2_wfo_assignment_rules_apply` (WfoHr: read, create); `apiv2_wfo_default_policy` is Admin and WfoHr
  read/update. A re-run adds what the yaml grants to an existing role row. Flags are only added, never
  removed: a flag revoked by hand comes back on the next schema run.
- Menu: side panel **WFO** (My WFO, Schedules, Needs Setup, HR Team) and **Admin → Configuration →
  WFO Policies / WFO Settings**.
- `ohrm_wfo_setting` defaults (`effective_from` 1970-01-01): `makeup_weeks` 2, `allow_makeup_before` 0,
  `settling_work_days` 2, `half_day_excuses` 0.
- `hs_hr_config`: `wfo.go_live_date` (empty), `wfo.exception_backdate_days` 7, `wfo.attachment_max_mb` 5,
  `wfo.hometown_visibility` `link`, `wfo.hometown_warn_days` 30, `wfo.block_min_days` 5,
  `wfo.block_plan_deadline_days` 14, `wfo.presence_sources` `["essl"]` (seeded only when missing).
- Once (guard `wfo.assignment_rules_migrated`): each policy's job-title defaults become one assignment rule
  `ONLY [titles] → policy`, in policy-name order. `ohrm_wfo_job_title_default` is kept but no longer used.
- Policies `Standard`, `Managers`, `Remote – quarterly block`: inactive, no versions.

## Deploy

1. **Back up the database.**
2. **Create the schema with the new code before it serves traffic.** The instance is already at 5.9.1, so the upgrader will
   not run the fork step: `php bin/console orangehrm:wfo:schema`. Every piece is checked before it is
   added, so it is safe to run again. It needs a database user that can CREATE and ALTER. (Upgrading
   from 5.9 or earlier: the upgrader runs it as the last step of `'5.9.1'`.)
   Run it from the new release (e.g. its directory, or in maintenance mode) before switching traffic to it. Until the
   tables exist, the WfoHr/WfoViewer roles are not granted to anyone.
3. `php bin/console cache:clear`.
   For the evaluation and assignment-rules release, the order is: copy the code, `composer dump-autoload`
   (in `src`), `php bin/console orm:generate-proxies`, `php bin/console orangehrm:essl-device:schema` (creates
   `ohrm_attendance_device_presence`: production is past 5.9.1, so the upgrader won't), `php bin/console orangehrm:wfo:schema`,
   `php bin/console cache:clear`, then one `php bin/console orangehrm:wfo:evaluate` to fill the results.
   For the exceptions and compliance release (step 3), the same order applies, and:
   - PHP `post_max_size` must be at least 8M and nginx `client_max_body_size` at least 8m (attachments are sent as
     base64, 5 MB becomes about 6.7 MB). PHP `fileinfo` must be loaded (present on production and the test server).
   - Email must be configured (Admin > Configuration > Email) for the submitted, decided and reminder mails.
   - Run `php bin/console orangehrm:essl-device:schema` first if it has not run for the device presence table
     (production is past 5.9.1, the upgrader won't create it), then `php bin/console orangehrm:wfo:schema`,
     then `php bin/console cache:clear`, then one
     `php bin/console orangehrm:wfo:evaluate`.
4. Install a fresh `src/vendor` (a `git pull` + `composer install` can skip packages) and rebuild the
   frontend (`yarn build` in `src/client`).
   **WFO libraries:** the plugin has its own `composer.json` (PhpSpreadsheet, for the schedule upload),
   kept out of OrangeHRM's main one. Run `composer install --no-dev` in `src/plugins/orangehrmWfoPlugin`
   (as `www-data`). It needs the PHP `mbstring` extension: production lacks it, so install
   `php8.2-mbstring` and reload `php8.2-fpm` first. Without these libraries only the upload and its
   template fail; the rest of the application is unaffected.
5. Enable the module (Admin -> Configuration -> Modules) with a **future** go-live date
   (`wfo.go_live_date`), then an Admin creates the first HR rule (bootstrap) and HR takes over.
6. Menus are cached per session: users see the WFO menu after logging in again.

Test DB note: the test DB is a dump of the test-env source DB. After schema changes run
`php bin/console orangehrm:wfo:schema` against the source DB, then
`php devTools/core/console.php instance:create-test-db`.

## Step 1 behaviour (setup only)

Step 1 only records who is expected to come in; nothing is evaluated yet.

- Admin configures: module switch, `/settings`, `/policies` (+ versions), VIEWER role rules. (Job-title
  defaults are gone: see Assignment rules.)
- HR operates (`WfoHr`): assignments (policy or Exempt), weekday schedules, client postings, HR role
  rules, the Needs Setup list. A `WfoHr` user cannot change their own assignment, schedule or posting
  (403).
- Effective dates must be period starts (Monday / 1st / quarter start); an employee's first assignment
  may instead start on their joining date or the go-live date.
- Dates are local (`Asia/Kolkata`, `WfoClock`); timestamps are stored in UTC.
- Assignment rules and the **default policy** ("Everyone else": a policy, Exempt or none,
  `wfo.default_policy`) are edited on WFO > Bulk Assignments, next to Apply Rules, by `WfoHr` and `WfoPlanner`
  (Admin only reads the default policy, for WFO Policies). WFO Policies only marks the default; it can't be deactivated or deleted while it is
  the default. In the rule dialog, once sub-units are chosen, the job titles listed are those mapped to them
  (`ohrm_job_title_subunit`, sub-units under them too when included) and those used everywhere; the rule's own
  job titles stay listed. While the module is on, every new employee (Add Employee, PIM API, CSV import) gets
  the first matching rule's policy, else the default policy, from their joined date (else today), moved to the
  go-live date or the policy's first version if later. History marks it `"source": "rule"` (with `ruleId`) or
  `"source": "default"`. On Add Employee, a `WfoHr` user picks the policy instead
  (pre-filled with the default; `"source": "add_employee"`). No WFO field appears in PIM after creation;
  later changes are made in WFO > Employee Policies. Edits to existing employees assign nothing.
- Schedules (WFO > Schedules; `WfoHr` edits, `WfoPlanner` reads): four tabs, Today's Schedule, Manage Schedule,
  Schedule Uploads and Client Postings (HR only). See "Schedules page" below.
- The one-time Bulk Assign form is gone: assignment rules plus Apply Rules replace it, and `POST
  /api/v2/wfo/assignments` takes one employee only (no `filters`). Each rule apply is stored as a run
  (`ohrm_wfo_bulk_assignment`, its skips, and `ohrm_wfo_history.bulk_assignment_id`) and listed under Previous
  Runs on Bulk Assignments, with the runs of the former form, which stay viewable.
- Office presence: Admin chooses the **office presence sources** on WFO Settings (`wfo.presence_sources`,
  JSON list of attendance source keys, default `["essl"]`; only sources marked office presence can be chosen,
  `PUT /settings` refuses others with 422 and keeps the list when `presenceSources` is left out). Needs
  Setup's "Not seen by an office presence source" means no record ever punched in or out from one of them,
  and no device presence row of one of them
  (`AttendanceQueryService::getEmpNumbersWithRecordsFromSources`, whatever the module status); punch notes
  no longer matter. While none of the chosen sources is active (its module off), that reason is not given,
  `meta.presenceSourceActive` is false and both pages show a banner. The list is current-only (not dated);
  changes are in the settings history.
- WFO data of a purged employee is destroyed and included in the GDPR access export
  (`orangehrmMaintenancePlugin/config/gdpr_*_employee_strategy`); user FKs become NULL. The purge loads the
  employee's attachments with their contents (the LONGBLOBs) into memory, so an employee with many large files
  needs PHP memory to match.

## Evaluation

Code: `src/plugins/orangehrmWfoPlugin/Evaluation/` (pure engine), `Service/EvaluationService.php`.

**What is evaluated.** Per employee with an assignment, from the later of go-live and the first assignment, up to
today + 28 days: weekly FIXED policies only (fixed weekdays). FLEX and BLOCK versions are not evaluated yet:
no expected days, no period rows. Present work days on them still count as make-up candidates. A FIXED week
with no valid schedule gets no day rows, and its period is `NOT_EVALUATED` (the employee is on Needs Setup).
A miss without an approved exception is flagged "no approval" (see Exceptions).

**Day statuses.** `ATTENDED`, `ATTENDED_MANUAL` (HR correction), `EXCUSED` (holiday, leave, home town,
waived), `EXCUSED_PENDING` (leave not decided), `MISSED_OPEN`, `MADE_UP`, `VIOLATION`, `NOT_EVALUATED`
(no schedule, terminated, no presence source), `EXTRA` (office day that was not expected), `NOT_YET`.
Period statuses: `IN_PROGRESS`, `COMPLIANT`, `VIOLATION`, `NOT_EVALUATED`. A period with a pending-leave day
is not `COMPLIANT`; a week with 0 required days is `COMPLIANT`.

**asOf.** Days up to `asOf` are past. `asOf` is today once local time (`Asia/Kolkata`) is 23:30 or later,
else yesterday. Later days are `ATTENDED` if present, else `NOT_YET`.

**Finality.** A day is final when at least `settling_work_days` work-week days lie between it and `asOf`.
A final day keeps its location, sub-unit and job-title snapshot when rewritten.

**Make-up windows.** A miss can be made up by an extra office day until the end of the week
that is `makeup_weeks` weeks after the miss's week. Days the module is off, and excused or client-posting work
days, push the end out (the extension stops at the end of the evaluated range). Each extra day goes to the
open miss with the earliest window end, once. A miss becomes `VIOLATION` when its window is over and the days up
to it are final. No `VIOLATION` is raised while no presence source can record.

**When it runs.**
- Nightly: `php bin/console orangehrm:wfo:evaluate` (`--emp=<emp_number>` for one employee). The plugin
  registers it for 23:30 `Asia/Kolkata`; it runs through `orangehrm:run-schedule`, which system cron must call
  every minute. The test server has no such cron: run the command by hand there. It does nothing while the
  module is off. It first syncs employment gaps, then evaluates every employee with an assignment or stored
  rows (rows of an employee with no assignment, or while go-live is empty, are deleted).
- On write, after commit: assignment, schedule, schedule upload (once per employee, after a real save),
  client posting, bulk assign, rule apply, correction, and an employment-gap change.
- `POST /api/v2/wfo/evaluations` (WfoHr, body `{empNumber?}`): one employee, or all.
- `/api/v2/wfo/corrections` (WfoHr; GET, POST, DELETE): HR marks an employee present or absent on a date, with
  a reason. A correction wins over the presence sources. Nobody can correct their own days. Each write
  evaluates the employee.

**Not evaluated on write.** Edits to settings (`/settings`) and to policy versions. Results catch up at
the nightly run or a `POST /evaluations`. Clearing the go-live date also changes nothing at once: the next
evaluation deletes the stored results (accepted while WFO has not started).

**Employment gaps.** `ohrm_wfo_employment_gap` records terminations that PIM forgets on re-activation.
`WfoEmploymentGapService` updates them when an employee is saved, and the nightly run syncs all employees as a
safety net. The termination date itself is still an employed day; days between termination and
re-activation are not.

**Concurrency.** Writing results takes the per-employee lock. A locked employee is skipped (logged).
Race rule: after a batch of 50 is loaded, an employee is skipped when their stored `evaluated_at` is later
than the batch's load time (strict `>`): a write re-evaluated them with fresher data. One employee's failure
keeps their old rows and the run goes on. Only the same-second case is not covered; the next run repairs it.

Presence: `AttendanceQueryService::getPresencePunches` is the one read path. Per employee and local work
date it merges the presence punches of records (their punch in and out whose source is a presence source) with
the **device presence rows** (`ohrm_attendance_device_presence`, `docs/fork-essl-device.md`) of the presence
sources, so a day whose record is Teams or web still counts as attended when the device punched. Distinct
instants, earliest to latest: `in` is the earliest, `out` the latest when there is more than one; a day with
records but no presence punch stays web only. `WfoInputDao::getPresence` (evaluation, the live overlay in
`ReportService`, My WFO's `punchIn`) and Needs Setup's "not seen" check
(`getEmpNumbersWithRecordsFromSources`, which also counts presence rows) all read through it. Rows of a source
that is not a presence source are ignored. `getRecordsFromSources` returns records of all sources; the
sources passed are the ones the caller looks for, not a filter.

## Schedules page

WFO > Schedules (`/wfo/viewSchedules?tab=today|manage|uploads|postings`) has four tabs: **Today's Schedule**
(default), **Manage Schedule**, **Schedule Uploads** and **Client Postings**. `?tab=set` (old links) opens
Manage; an employee arriving from Needs Setup (`empNumber`) always opens Manage filtered to that employee. An
unknown tab, or `postings` for a non-editor, falls back to Today. `WfoHr` can edit; `WfoPlanner` sees Today,
Manage (no ticks, no Set new schedule button) and Uploads read-only, with no Client Postings tab.
Plans: `docs/superpowers/plans/2026-12-17-wfo-schedules-redesign.md`; screens rework spec
`docs/superpowers/specs/2026-12-29-wfo-schedule-screens-design.md`.

### Today's Schedule

Employees due in the office today (`WfoClock::today()`, `Asia/Kolkata`); the date is always today (other days:
Daily Report). Filters: location, sub-unit, job title, employee. Columns: Id, Employee Name, Job Title,
Location, Sub Unit, Why today, Office days this week. Sorted by Employee Id.

- `GET /api/v2/wfo/schedule-today` (`WfoScheduleTodayAPI`, `Service/TodayScheduleService.php`) returns `date`,
  `rows` and `counts` (`dueInOffice`, `makeup`, `atClient`). Permission `apiv2_wfo_schedule_today` (read for
  `WfoHr` and `WfoPlanner`) in `installer/Migration/Fork/Wfo/permission/api.yaml`. Current employees only.
- Nothing is stored and presence is not used: `WfoEngine::dueOn($in, $date)` applies the engine's calendar and
  excuse rules to the one date, with inputs from `WfoInputLoader::load()` limited to today. So leave applied
  today shows at once, and the answer does not wait for the 23:30 evaluation. There is no row cap: the loader works
  in batches of 50 employees, so the query count is a few per 50 employees plus some per distinct location (it
  grows with headcount, not with time).
- Not listed: before go-live, not employed today, module off, or excused today (approved leave, holiday incl. the
  half-day setting, home town, an approved exception that is waived or an approved make-up). Otherwise:
  | Why today | When |
  |---|---|
  | `Client posting · {client}` | a posting covers today and today is a working day |
  | `Schedule` / `Schedule · leave pending` | a FIXED policy, a valid schedule in force today with today's weekday; pending leave adds the suffix |
  | `Make-up day` | an approved exception names today as its make-up date |
  FLEX, BLOCK, exempt and invalid or missing schedules are not listed, unless a client posting covers today: a
  posted employee is listed as `Client posting` whatever the policy.
- Counts: "Due in office" = Schedule, leave pending and Make-up rows; "Make-up days" is a subset of it; "At a
  client site" = posting rows (not in Due in office). "Office days this week" is the schedule in force today
  (`Client site` for posting rows).
- Excel: `/wfo/export/today-schedule.xlsx?locationId&subunitId&jobTitleId&empNumber`
  (`Controller/File/TodayScheduleExportController.php`, `Service/TodayScheduleExport.php`; `WfoHr` and
  `WfoPlanner`, 403 otherwise). Same rows as the tab; columns Employee Id, Name, Job title, Location(s),
  Sub-unit, Why today, Office days this week.

### Where a schedule came from

`ohrm_wfo_schedule` has two more columns, `upload_id` (FK to `ohrm_wfo_schedule_upload`, SET NULL) and
`remark` (255). The source shown everywhere is:
- **Upload**: `upload_id` set.
- **Edit**: a remark and an author, no upload.
- **Earlier setup**: rows from before this change.

An upload and an edit carry the same weight: the row with the latest effective date wins, and a save on the
same Monday replaces the row, its remark and its upload.

### Manage Schedule

- Filters: location, sub-unit (with its sub-units), job title, employee, and Show employees: Tracked
  employees (default: everyone not Exempt) / Office days not set / Changes coming / Exempt only / Show all.
  Opened for one employee (the Needs Setup link) it starts at Show all. People WFO doesn't track (office
  staff, app/dummy accounts) are made Exempt by an assignment rule (e.g. a sub-unit or job-title rule) so
  they drop out of the screen, Today's Schedule and the reports alike. `GET /api/v2/wfo/schedule-employees` returns current
  employees, sorted by Employee Id (natural order, E2 before E10) and not paginated; over 1000 matches it is a 422 "Narrow the filters" (`show` is
  applied before the cap). Columns: tick, Id, Employee Name, Job Title, Location, Type, Office days, Actions
  (History). Schedule start and source are in History; policy name and dates in the Excel.
- Shown and next, per row (`ScheduleBulkService::resolveShownAndNext`, one set of queries per request):
  - `shown.schedule` = the schedule in force today, else the earliest one starting after today;
    `shown.policy` = the assignment in force today, else the earliest starting after today, with its version on
    the later of today and the assignment's start (`from` = the assignment start).
  - `next.schedule` = the earliest schedule after the shown one; `next.policy` = the earliest of a later
    assignment or a later version of the shown policy. Shown as an orange "From 11 Jan: ..." line under Office
    days / Type.
  - Type: period x schedule type ("Weekly · Fixed", "Quarterly · Block"), "Exempt", or empty. Office days: FIXED =
    the shown weekdays ("Not set" when none), FLEX = "n days a week|month|quarter, any days", BLOCK = "Block",
    Exempt = "—".
  - The existing fields (`policy`, `weekdays`, `effectiveFrom`, `source`) keep their meaning (in force today);
    `shown` and `next` are additive. `getPoliciesInForce()` is unchanged (upload check and exports use it).
- `show=all|tracked|exempt|notSet|changesComing` (API default `all`): `tracked` = the shown policy is not
  Exempt (no policy counts as tracked); `exempt` = it is; `notSet` = FIXED shown policy and no shown schedule; `changesComing` = a next
  policy or schedule exists, or the shown one starts after today. `notSetOnly=true` still means "no schedule in
  force today"; sent with `show`, both apply.
- HR ticks employees and presses "Set new schedule (k)" (disabled at 0; hidden for Planner) to open the popup.

### Set new schedule popup

`components/SetScheduleDialog.vue`, opened from Manage with the ticked employees.
- Form: the chosen employees (Id, Name, Policy, Office days now), Mon–Sun tiles, a Monday (default next Monday)
  and a remark (required).
- `POST /api/v2/wfo/schedules/bulk` runs first with `dryRun: true`, as the form is filled in. The note says
  saving sets each person's days from the effective date, a change saved for that same date is overwritten, and
  changes saved for later dates stay.
- `POST /api/v2/wfo/schedules/bulk` runs first with `dryRun: true`. Each employee goes through
  `ScheduleService::save()` in its own transaction, so the policy check, lock, history and Monday rule are
  the usual ones.
  - Skipped: Exempt, flexible or block policy, no policy, the wrong number of days, or HR's own record.
  - The UI lists the skipped employees, and "Save for N of M" saves the rest.
  - A client-posted employee on a fixed policy is saved.
  - Evaluation runs once, after the real save.
- After Save the same popup shows "Schedule saved for N of M employees": Id, Name, Result (Saved / Skipped) and
  Detail (the new days or the skip reason). "Set schedule for skipped (n)" returns to the form with only the
  skipped employees (days and remark kept); "Done" closes, reloads the list and keeps the saved rows ticked.
- On Manage, each row has a History action that lists the employee's schedule rows with their source and remark.

### Uploads

- An upload is scoped to a location and a sub-unit (the top sub-unit means all) and has one effective date
  (a Monday).
- The columns that count are `Employee Id` and the office days: `Day 1`, `Day 2` ... (one weekday each, as in the
  template; up to 7) or a single `Weekdays` column such as `Tue,Thu` (not both; a repeated Day column is refused). `Name`, `Location`, `Sub-unit`, `Job
  title`, `Policy`, `Office days needed` and `Current office days` are read and ignored. Any other column is
  refused, including the old `Client`, `Client from`, `Client to` and `Effective from`. Policy is never set
  by a file: it comes from the assignment rules, and each row is checked against it.
- Row errors:
  - an employee outside the scope (one of their locations must be the upload's, and their sub-unit must be
    inside the scope's);
  - an Employee Id that appears twice;
  - no office days;
  - weekdays that don't fit the policy;
  - **covered by a narrower upload**: once a sub-unit inside the scope has its own upload at the same
    location, effective on or before this one, its people are refused here ("Covered by the … upload").
    The narrower sub-unit keeps control of its people.
- Employees missing from a new file keep their old days. An employee with two locations can be set by either
  location's upload; the later one wins, and the earlier upload's detail shows it.
- Check, then save:
  - `POST /api/v2/wfo/schedule-uploads` (`file`, `locationId`, `subunitId`, `effectiveFrom`) checks the file
    and keeps it in the cache for an hour, for the uploader only.
  - `PUT` saves:
    1. stores the original file;
    2. inserts the `ohrm_wfo_schedule_upload` row (scope, date, counts, per-row results in `rows` JSON);
    3. saves each valid row with `upload_id`;
    4. writes one `schedule_upload` / `UPLOAD` history entry with the upload id;
    5. evaluates once.
  - An unexpected error on one row becomes that row's error ("Couldn't save this row: try again").
- Status is derived per location + sub-unit, ordered by effective date then id:
  - **Upcoming**: effective after today.
  - **Current**: the latest one effective on or before today.
  - **Replaced** (with the next one's date): older ones.
  - `GET /api/v2/wfo/schedule-uploads?status=active|all` lists them; `GET /api/v2/wfo/schedule-uploads/{id}`
    is the detail.
- The detail page `/wfo/scheduleUpload/{id}` shows each row's state now:
  - In force, or Starts on a later date;
  - Changed by edit, or Changed by upload (another upload set a later row);
  - Not saved (with the error).
- Files: the template, `/wfo/export/schedule-template.xlsx?locationId=&subunitId=&effectiveFrom=`, lists the
  scope's current employees who aren't covered by a narrower upload. It carries their policy, the office days
  it needs and one weekday dropdown per office day (`Day 1` ... as many columns as anyone in it needs, at least 3),
  pre-filled with their current days when those still fit the policy (else empty, so HR chooses). Only the day cells
  a person's policy needs are unlocked; the others are greyed (the sheet protection has no password). Added
  2026-12-28, matching the sheet HR uses.
  The original file is downloaded from `/wfo/export/schedule-uploads/{id}/file`.

### Stored files

Original upload files are kept in `src/wfo-uploads/`:
- created on first use (0750) with an `.htaccess` that denies everything, plus an empty `index.html`;
- each file is named by a random UUID with no extension;
- served only through the HR-only controller above.

Include the folder in backups. On deploy, make sure the web server user can create it in `src/` (or create it
owned by www-data, 0750), and check that a direct URL to it gives 403 or 404.

On nginx the `.htaccess` is ignored. There, protection rests on `src/` being outside the document root and on
the UUID file names, so the curl 403/404 check after deploy is required on every server (test and production),
not only where Apache is used.

### Current schedule export

`/wfo/export/current-schedule.xlsx` (the button on Manage Schedule and Schedule Uploads, still unfiltered) has one row per current
employee, sorted by Employee Id like the screen. Columns: Employee Id, Name, Location(s), Sub-unit, Job title, Policy, Type, Office days, Effective
from, Set by, Upload, Remark, Next change, Next office days. Policy, Type, Office days and Effective from follow
the Manage "shown" rules; Set by, Upload and Remark follow the shown schedule; the Next columns the next one. The header is frozen with an autofilter, so the
sheet can be filtered in Excel. Every cell is written as text.

### Client postings

- HR posts an employee to a client location from a start date to an end date. The end date is required for
  new postings; older open-ended ones still show and can be ended.
- The employee is exempt for those dates: posted days are not office days (`WfoEngine`).
- The tab lists postings across employees, filtered by employee and Current / Upcoming / Past / All. It uses
  `GET /api/v2/wfo/client-postings` without `empNumber`, with `status` and paging.
- Postings are not set by the schedule upload. They have their own upload (below).

**Client postings upload** (added 2026-12-28, WfoHr only; Client postings tab > Upload postings):
- File: .xlsx (first sheet) or .csv, at most 2 MB and 2,000 rows; columns by header, any order: Employee Id,
  Client, From, To, optional Note; Name is ignored; any other column is refused. Dates: `yyyy-mm-dd`, `dd-mm-yyyy`,
  `dd/mm/yyyy` or an Excel date cell. Template: `/wfo/export/client-posting-template.xlsx` (the columns as text and
  an Employees sheet with Employee Id, Name, Sub-unit, Job title of current employees).
- `POST /api/v2/wfo/client-posting-uploads` (`file`) checks every row, keeps the rows in the cache for an hour for
  the uploader only, and returns `uploadId`, `counts {total, valid, warnings, errors}` and `rows` (`status`
  OK / WARNING / ERROR, `errors`, `overwrites`). Errors: unknown or terminated employee, own record, client missing
  or over 100 characters, invalid dates, To before From, note over 255, two rows of one employee overlapping.
- A row overlapping existing postings of the employee is a WARNING: the new posting wins for its own dates only;
  an existing posting inside them is deleted, one starting before is ended the day before From, one running past
  To starts the day after To, one around the new dates is split (an open-ended one stays open-ended after).
- `PUT /api/v2/wfo/client-posting-uploads` `{uploadId, saveValidRows}` checks again and saves each valid row under
  the employee lock (all of a row or nothing), audited with `source: upload`; with errors present `saveValidRows`
  must be true (422); a used or expired upload is 404. A row that fails while saving becomes an ERROR; after a
  database failure the rest are not attempted, `retry` is true and the rows not saved can be saved again with the
  same `uploadId`. Dates must be in 2000-2100; an Employee Id matching more than one employee is an error. Affected employees are evaluated once at the end. No upload
  record or file is kept. Data group `apiv2_wfo_client_posting_uploads` (WfoHr create, update).

## Exceptions (step 3)

Code: `Service/ExceptionService.php`, `Api/WfoMyExceptionAPI.php` (employee), `Api/WfoExceptionAPI.php` (HR).
Table `ohrm_wfo_exception`: one expected day per row, a category (`PERSONAL`, `ILLNESS`, `OFFICIAL`, `OTHER`)
and a reason of at most 1000 characters.

**Statuses.** `PENDING`, `APPROVED_MAKEUP`, `APPROVED_WAIVED`, `REJECTED`, `CANCELLED`. Only one active
(pending or approved) exception can exist per employee and date.

**Rules.** The date must be an expected office day, not in the future beyond the stored range, and at most
`wfo.exception_backdate_days` (default 7) days in the past. Exempt employees can't apply. A make-up date can be
named only when approving as make-up: it must be a later work day (or before the date, but then after today),
not already expected, not a holiday or full-day leave, not named in another exception, and inside the miss's
make-up window.

| Who | Can |
|---|---|
| Employee (ESS, `/api/v2/wfo/my/exceptions`) | Apply for own days; cancel own while pending |
| `WfoHr` (`/api/v2/wfo/exceptions`) | Approve (make-up or waived), reject (comment required), cancel an approved one (reason required), raise on an employee's behalf |
| `WfoViewer` | Read only |

**Self-decision is refused.** Nobody decides, raises or cancels as HR on their own record (403). Someone else's
id on `/my/*` is a 404; a user with no employee gets 403.

**Raise on behalf.** `POST /exceptions` with a `decision` creates and decides in one transaction. The row is
marked `raised_by_hr`.

**422 messages.** A validation failure returns 422 with the specific message in `error.message`
(e.g. "The make-up date is a holiday"), not a generic one.

**Evaluation.** The engine reads exceptions: `APPROVED_WAIVED` makes the day `EXCUSED` (reason `WAIVED`);
`APPROVED_MAKEUP` keeps it a miss until it is made up. A named make-up date is reserved: an office day on that
date goes to that exception's miss first, and the day is marked `makeup_named`. Other extra days then go to the
open miss whose window ends soonest. A make-up day **before** the miss is accepted only when the setting allows it
and the exception was approved strictly before that day (approved on the same day does not count). A miss with no
approved exception keeps the "no approval" flag.

## Attachments

Files on an exception, tables `ohrm_wfo_attachment` (content in a LONGBLOB, like claim attachments) and
`ohrm_wfo_attachment_access`.

- Types: PDF, PNG, JPEG, detected with `finfo` and agreeing with the extension (the client's type is never used).
- Size: at most `wfo.attachment_max_mb` each (default 5 MB). At most 5 files per exception. One file per request
  (base64). File names are cut to 100 characters.
- Added or removed only while the exception is `PENDING`.
- Read at `/wfo/attachments/{id}` (owner, `WfoHr`, `WfoViewer`; anyone else gets 404). PDFs always download;
  PNG/JPEG show inline with `?view=1`. Every read writes one `ohrm_wfo_attachment_access` row (`VIEW` or
  `DOWNLOAD`) in the same transaction.
- The exception is saved, and WFO HR emailed, before the files are uploaded (one request each after it). HR may
  open the request before every file is there; the apply page tells the employee to upload right away.

## Apply for Exception

Page `/wfo/applyException` (menu: **WFO > WFO Exceptions**, ESS; renamed from "Apply for Exception", the screen and
`action_url` are unchanged). The date list runs from today minus the backdate days to today plus 28 (the stored
evaluation range, Ruling G). Farther dates are applied for later; the API itself accepts later dates. An employee
with no stored rows has no setup evaluated yet, so no days are offered. Exempt employees see a message instead.

- **Left:** the apply form (one column). In edit mode the date is disabled, Submit says "Save" and a Cancel
  button leaves edit mode (it asks before discarding changes). Uploaded attachments are listed with delete; the
  5-file cap counts uploaded plus new files.
- **Right, "My exceptions":** the employee's exceptions (paged, 10 per page), chips All / Pending only (with a
  count) / Decided (every status but `PENDING`, so cancelled ones too), newest first. Row actions: Edit (`PENDING`,
  not raised by HR) and Cancel (`PENDING`, asks first), View (every row: a
  read-only dialog `MyExceptionView` with details, attachments and the change history).
- **After applying** the page stays: success toast, form reset, list, pending count and date options reloaded (the
  applied date leaves the options; a cancelled one returns). A failed fetch of recent exceptions or attachments
  shows an error line, not "No other exceptions" / "None".
- **Query props** (`Controller/ApplyExceptionController.php`): `?date=YYYY-MM-DD` preselects the date (only if it
  is among the offered dates); `?id=<id>` loads that exception into edit mode if it is `PENDING`. Invalid values
  are ignored. My WFO links to both.
- `GET /api/v2/wfo/my/exceptions` takes `status=PENDING|DECIDED` (DECIDED = every status but `PENDING`).
- **Menu rename.** `SchemaUpdate` `WFO_MENU_ITEMS` now says "WFO Exceptions"; `seedMenu` finds the row by screen,
  so `orangehrm:wfo:schema` renames the existing item (safe to run again). The test fixture
  `src/test/phpunit/fixtures/MenuItem.yaml` is gitignored and regenerated by `instance:create-test-db`; other
  checkouts must re-run it. The screen name `WFO Apply for Exception` and the lang string `apply_for_exception`
  (the form title) were left as they are.

### Editing a pending exception

`PUT /api/v2/wfo/my/exceptions/{id}` (ESS) takes one of two bodies, told apart by `action`:

- Update: `{"action":"update","category":"PERSONAL|ILLNESS|OFFICIAL|OTHER","reason":"1-1000 chars","makeupDate":"YYYY-MM-DD"|null}`.
- Cancel (unchanged): `{"status":"CANCELLED","reason":"optional, at most 1000"|null}`. A body with both `action`
  and `status` is invalid.

Rules (`ExceptionService::update`): the exception must be the caller's own (another employee's or unknown id is
404) and `PENDING` (else 422 "Only a pending exception can be changed."). Category, reason and make-up date are
validated as in apply (the make-up date ignores the exception itself, so keeping it is fine). The date cannot
change; attachments use the existing attachment endpoints. It runs under the employee lock, writes an `UPDATE`
history row with the old and new values, evaluates after commit and sends no email.

## Requests page

`/wfo/viewRequests` (WFO > Requests, `WfoHr` and `WfoViewer`). Lists exceptions from `/api/v2/wfo/exceptions`
(filters: employee, status, category, dates), with the attachments and the history panel. `WfoHr` can also
approve, reject, cancel and raise from it. The HR email links here.

## Compliance report

Page `/wfo/complianceReport`, API `/api/v2/wfo/reports/compliance` (and `/{empNumber}/days` for the drill-down),
from the stored day rows only.

- Required = expected days minus excused days. Compliance % = (attended + made up) / required, capped at 100,
  one decimal.
- `NOT_EVALUATED` and `NOT_YET` days are left out of every count (Ruling C): a day nobody could judge must not
  lower the percentage. This is why `required` can differ from the period rows' for weeks with such days.
- When required is 0 the compliance shows "–" (null).
- The date range is capped at 366 days (422 above that; Ruling E), for the API and the CSVs.

## CSV exports

`/wfo/export/daily.csv`, `/wfo/export/compliance.csv`, `/wfo/export/compliance-days.csv` (`WfoHr`, `WfoViewer`).
Written by `Service/CsvWriter.php`: UTF-8 with a BOM, every cell quoted, CRLF line ends, and a cell starting
with `=`, `+`, `-`, `@`, TAB or CR gets a `'` in front so a spreadsheet does not run it as a formula.
Status and reason columns use readable English labels (language strings, falling back to the code; Ruling D).
`daily.csv` takes the same filters as the Daily Report page (see below) and is what its **Download CSV** button
calls.

## Daily Report (step 2b)

Page `/wfo/dailyReport` (WFO > Daily Report, before Compliance Report; `WfoHr` and `WfoViewer`), API
`GET /api/v2/wfo/reports/daily`. Code: `Service/ReportService.php`, `Api/WfoDailyReportAPI.php`.

- **Live overlay.** Stored rows are used for final days up to `asOf`. For dates after `asOf` and for rows that
  are not final yet, the service evaluates the day live; a correction always wins. The page marks these dates
  provisional. A future date is refused by the API; today is allowed, and a correction made today shows
  `ATTENDED_MANUAL` at once through the overlay.
- **Tabs.** *Expected* (employees expected in the office that day) and *Present, not expected* (`EXTRA`).
- **Totals** (expected, attended incl. manual, excused incl. pending, missed = `MISSED_OPEN` + `VIOLATION` +
  `MADE_UP`) count the filtered Expected tab and **ignore the status filter**.
- **Filters** use the row snapshots, not today's employee data: location, sub-unit, job title, policy; plus
  status on the list.
- **Correct (HR only).** A row action opens a dialog (In office / Not in office, reason) that calls
  `POST /api/v2/wfo/corrections {empNumber, date, present, reason}`. A corrected row shows the correction with
  a Remove action (`DELETE /corrections {ids}`). `WfoViewer` sees no action.

## My WFO results (step 2b)

`GET /api/v2/wfo/my/days` and `GET /api/v2/wfo/my/summary` (ESS) read only `authUser.empNumber`: no employee
gives 403, and an `empNumber` query parameter gives 422. Code: `Api/WfoMyDaysAPI.php`,
`Api/WfoMySummaryAPI.php`.

- **Summary:** cards for the current and previous period, the next 4 weeks of `NOT_YET` days, and open make-ups
  (day, window end), plus the dashboard blocks below.
- **Days:** paged past days with a reason, shown through `wfo.day_reason_*` language strings. (The redesigned
  My WFO page no longer calls it.)
- The page says results update nightly.

### My WFO dashboard (redesign)

Page `/wfo/myWfo`. It loads only `/my/summary`. Code: `Service/MyWfoService.php` (`MyWfoServiceTrait`,
`Services::WFO_MY_WFO_SERVICE`); the day status is the overlaid one (`ReportService::overlay`). New keys of
`/my/summary`, the others are unchanged:

| Key | Content |
|---|---|
| `thisWeek` | Current Monday-Sunday, work-week days only: `{date, officeDay, status, statusReason, isToday, holiday {name, half}, leave (FULL/HALF/PENDING), exception {id, status}}`. `officeDay` = a row with `expected` other than `NONE`. The header counts ATTENDED, ATTENDED_MANUAL, MADE_UP, EXCUSED and EXCUSED_PENDING as done |
| `today` | `{date, officeDay, status, punchIn, holiday, leave, exception, nextOfficeDay}` (the three flags as in `thisWeek`; the engine stores a future or current day as NOT_YET, so the page uses them to show Holiday / On leave / the exception instead of "Not in yet", and a full holiday or full-day leave leaves the "x of y done" count). `punchIn` ("HH:mm") is the earliest presence from the configured sources, null if none; `nextOfficeDay` is `{date, holidayName}` or null and skips full holidays and full-day leave |
| `upcomingOfficeDays` | The next 8 expected dates after today, plus named make-up dates (stored `makeup_named` rows and approved make-up exception dates), ascending: `{date, kind (OFFICE/MAKEUP), holiday {name, half}, optionalHoliday {name}, exception {id, status}}` |
| `missedDays` | The last 6 past expected days (up to `asOf`, descending) that are `MISSED_OPEN`, `MADE_UP`, `VIOLATION` or waived `EXCUSED`: `{date, status, windowEnd, makeupDay, flagNoApproval, exception {id, status, category}, canApply, canEdit}` |

- `canApply` = no active exception and the date is within `wfo.exception_backdate_days`; `canEdit` = the
  exception is `PENDING` and not raised by HR (`raised_by_hr`; `update` refuses it with 422 "This exception was raised by WFO HR and can't be changed."). `update` re-validates the make-up date only when it changed. A half holiday reads "Half holiday" in Upcoming and This Week. A rejected or cancelled exception shows as `exception: null`.
- Holiday names come from `ohrm_holiday.description` (`WfoInputDao::getHolidaysWithNames`); optional holiday
  names are read from `ohrm_optional_holiday` for the dates `OptionalHolidayService` gives the employee.
- The page: This Week tiles and a Today card, Upcoming Office Days (grouped by week, one state per tile:
  holiday, then exception, then optional holiday, then make-up), Missed Days with Apply (`?date=`), Edit (`?id=`)
  or "Too late to apply" (`MISSED_OPEN`/`VIOLATION`, no exception, `!canApply`). Components: `WeekTiles`,
  `UpcomingOfficeDays`, `MissedDaysList`, with the shared `WfoStatusIcon`.

## Exception dialog (Requests page)

The detail dialog of `/wfo/viewRequests` is wider, and its history section reads "Change history"
(`wfo.history`; `WfoHistoryPanel` used the core `recruitment.history` string, which was missing on the test DB and
showed raw. All i18n groups load, it was only that one string). It also lists the employee's recent 8 exceptions
(`wfo.recent_exceptions`) and "None" when there are no attachments. No API change.

**Deploy:** the redesign added language strings, so run `php bin/console orangehrm:wfo:schema` (it also renames
the menu item), then `php bin/console cache:clear`.

## Emails

Seeded in `ohrm_email` (+ processor `OrangeHRM\Wfo\Mail\WfoMailProcessor`, en_US templates in
`src/plugins/orangehrmWfoPlugin/Mail/templates/en_US/`, Ruling F):

| Email | To | When |
|---|---|---|
| `wfo.exception.submitted` | WFO HR (with a work email, not the actor) | An exception is submitted |
| `wfo.exception.decided` | The employee | HR decides or cancels |
| `wfo.makeup.reminder` | The employee | A final open miss's window ends within 3 days |

The submitted email is queued when the exception is saved, before its attachments are uploaded, so it can
reach HR before the uploads finish. Terminated employees get no decided email and no reminder. The nightly
command ends in FAILURE when the reminders or the queue flush failed (logged; the next night retries).

Reminders are sent by the nightly `orangehrm:wfo:evaluate` command, after the evaluation, at least once per miss:
`ohrm_wfo_reminder` records the miss in the same transaction as the queued email, so a failed queue is retried
the next night. Nothing is sent or recorded while mail is not configured or the employee has no work email, so a
later run still reminds. The WFO Settings page shows a warning when mail is not configured.

## History API

`GET /api/v2/wfo/history?entity=exception&entityId=<id>` (paged, newest first). `WfoHr` and `WfoViewer` read any
entity; ESS reads only the history of its own exceptions (404 otherwise). Exception writes are recorded under
entity `exception`.

## Step 3 reference

- **Tables:** `ohrm_wfo_exception`, `ohrm_wfo_attachment`, `ohrm_wfo_attachment_access`, `ohrm_wfo_reminder`.
- **Config:** `wfo.exception_backdate_days`, `wfo.attachment_max_mb`.
- **Data groups:** `apiv2_wfo_my_exceptions`, `apiv2_wfo_my_exception_attachments` (ESS),
  `apiv2_wfo_exceptions`, `apiv2_wfo_exception_attachments` (`WfoHr` write, `WfoViewer` read),
  `apiv2_wfo_reports_compliance`, `apiv2_wfo_reports_compliance_days` (`WfoHr`, `WfoViewer`),
  `apiv2_wfo_history` (`WfoHr`, `WfoViewer`, ESS read).
- **Screens:** `WFO Apply for Exception` (`applyException`, ESS), `WFO Requests` (`viewRequests`) and
  `WFO Compliance Report` (`complianceReport`) (`WfoHr`, `WfoViewer`).
- **Menu items (under WFO):** WFO Exceptions (was Apply for Exception), Requests, Compliance Report.
- **File routes:** `/wfo/attachments/{id}` and the three CSV exports above. They are not covered by screen
  permissions; each controller checks access itself.

## Step 2b reference

- **Columns:** `ohrm_wfo_day_result` reason and status are `VARCHAR(32)` (were 16); `orangehrm:wfo:schema`
  widens them. Run it on upgrade, before the new code evaluates (a longer code would fail to save).
- **Data groups:** `apiv2_wfo_reports_daily` (`WfoHr`, `WfoViewer`: read), `apiv2_wfo_my_summary`,
  `apiv2_wfo_my_days` (ESS: read). Corrections use the existing `apiv2_wfo_corrections`.
- **Screen:** `WFO Daily Report` (`dailyReport`; `WfoHr`, `WfoViewer`). **Menu item (under WFO):** Daily Report.

## Assignment rules

Edited on **WFO > Bulk Assignments** (not on WFO Policies), next to Apply Rules and the "Everyone else"
default policy. `WfoHr` and `WfoPlanner` edit rules and the default policy; Admin no longer does (API:
`/api/v2/wfo/assignment-rules`, `/assignment-rules/order`, `/default-policy`).

- Rules are ordered; **the first matching rule wins**. Table `ohrm_wfo_assignment_rule`.
- A rule matches current (not terminated) employees on sub-units (with children if `include_children`), job
  titles and locations; an empty list means any. Employment status is not a criterion (removed 2026-12-16:
  `orangehrm:wfo:schema` clears `emp_status_ids` to `[]` on every rule; the column is kept for rollback, and
  the API refuses `empStatusIds`). Job-title mode: `ANY` (titles ignored), `ONLY` (the employee's title is
  listed), `EXCEPT` (it is not listed; an employee with no job title matches `EXCEPT`, and an `ONLY` rule never
  matches no title). Locations: any of the employee's locations in the list matches.
- **Named rules** (added 2026-12-28): instead of organisation criteria a rule can list employees ("Match by:
  Named employees" in the rule dialog; API `empNumbers`, 1-500). It matches exactly those employees, wherever
  they work, and never mixes with sub-unit, job title or location criteria (the API refuses them, 422). Use it
  for scattered people such as legacy home-town workers; put it above the organisation rules, since the first
  match still wins. Newly named employees must be current, and the editor can't name themselves (422). An
  employee who leaves stays on the list as "(Past Employee)" and no longer matches. A PUT without `empNumbers`
  keeps the rule's kind and names; `empNumbers: null` makes it an organisation rule. The response adds
  `empNumbers` and `employees` `[{empNumber, name, isPastEmployee}]`. A purged employee still on a list blocks
  saving the rule (422) until the chip is removed.
- No rule matches: the default policy ("Everyone else": a policy, Exempt, or not set) applies.
  Its row shows how many current employees no rule matches (`GET /default-policy` `matches`; null when not set).
- A policy named by a rule can't be deactivated or deleted. Job titles are validated against
  `ohrm_job_title`; a new or changed rule needs an active policy.
- In the rule dialog, once sub-units are chosen, only job titles mapped to them are offered. Job titles are
  picked by typing (a multi-select autocomplete with chips, oxd `type="autocomplete"` + `multiple`) among those
  offered; titles already on the rule stay chosen even outside the sub-units. Sub-units stay a tree
  multi-select.
- **New hires** (Add Employee, PIM API, CSV import) get the first matching rule's policy, else the default,
  unless a `WfoHr` user picks one on Add Employee. History `source`: `rule` (with `ruleId`), `default` or
  `add_employee`.
- **Apply rules** (WFO > Bulk Assignments > Apply rules, `WfoHr` and `WfoPlanner`): `GET /assignment-rule-preview?effectiveFrom=`
  lists only the employees who would change, with counts `total/changing/unchanged/skipped`.
  `POST /assignment-rule-runs {effectiveFrom}` applies them as one bulk run (filter `{"assignmentRules": true}`)
  through `AssignmentService`, so validation, lock and history apply, and each employee is evaluated once at
  the end. The effective date is checked per employee: an employee is skipped, with the reason, when it is not a
  valid start for them, they already have a later assignment, the policy is inactive, or it is their own record.
  **Start date per employee** (2026-12-28): when the chosen date is before the first version of the policy the
  rules give, that employee's assignment starts on the policy's first version instead of being skipped ("no version
  in force"). The preview's `effectiveFrom` per row (the "Starts" column) shows it; the run's date stays the chosen
  one, and the bulk run lists that date. An assignment already dated after the chosen date that was set by hand is never
  overwritten (skipped, "Has a later assignment"); later assignments the rules made (history `source` `rule` or
  `default`) are replaced: deleted in the run (history DELETE with the run id), shown as "Replaces <policy> from
  <date>" (`replaces` per row). Someone already on the rules' policy whose later rule-made assignment differs only has
  that one removed. A plan already on that policy from its start is unchanged; "Now" is the
  policy on the chosen date. Apply Rules re-evaluates every rule for every current employee each time; only those whose result differs
  change. The page's Cancel / Preview / Assign buttons sit above the list.
- **After a rule is saved** the list asks "Apply the rules now?": yes opens Apply rules (preview first); "Not now"
  says they can be applied later from Bulk Assignments > Apply rules. A saved rule changes nobody until applied
  (new hires excepted).
- **Needs Setup** reason "Differs from assignment rules": the employee's policy in force (or next) is not what
  the rules give. Not given when the rules give nothing.
- **Needs Setup "Rules give" column** (added 2026-12-28): what the rules give each listed employee today, e.g.
  "Remote block (rule 2)", "Everyone else: Standard", or "No rule matches (no default set)". It tells HR whether to
  fix a rule or the employee's PIM data. API: `rulesGive` `{policyName, exempt, rule}` (rule null = the default
  decides), null when nothing decides. Rules alone assign nobody who already exists: run Apply Rules (new hires
  get them automatically).
- **One-time conversion.** `orangehrm:wfo:schema` turned each policy's job-title defaults into one rule
  `ONLY [titles] -> policy`, in policy-name order, once (guard: `wfo.assignment_rules_migrated`). The old
  `ohrm_wfo_job_title_default` table is kept but nothing reads it. `/api/v2/wfo/job-title-defaults` is gone.

## Roles

| Role | Who | Can |
|---|---|---|
| `WfoHr` | Users matched by an HR rule in `ohrm_wfo_role_rule` (sub-unit, job title or user) | Operate setup data |
| `WfoViewer` | Users matched by a VIEWER rule | Read-only views |
| `WfoPlanner` | Users matched by a PLANNER rule (added and removed by Admin only, on WFO Settings) | Bulk Assignments (rules, default policy, Apply Rules, runs); Schedules read-only (no selection, no new schedule, no Client postings); Schedule Upload, its template and the current-schedule export |
| Admin | OrangeHRM Admin role | Configure; may add HR rules **while no active user is `WfoHr`** (bootstrap) |

The last HR rule cannot be removed. Roles are computed per request, never assigned on a user.

### Who sees WFO

The WFO side-panel item, the `/wfo/...` pages and the `/api/v2/wfo/...` endpoints are visible only to users the
module concerns (`Service/WfoVisibilityService::canSeeWfo`). A user sees WFO when any of these holds:

1. they have the OrangeHRM Admin role;
2. they are `WfoHr`, `WfoViewer` or `WfoPlanner` (role rules);
3. their employee's policy has started: the assignment in force today (the latest with `effective_from <= today`)
   names a policy (not Exempt) and that policy has a version in force today. An employee whose assignment or policy
   starts later sees WFO from that day (at their next login).

Everyone else gets no WFO menu item, the standard Forbidden page on WFO URLs, and 403 on WFO API calls
(`Subscriber/WfoVisibilitySubscriber`, the single gate; it runs for every `/wfo` and `/api/v2/wfo` request and no
endpoint is exempt). The WFO Policy field on PIM > Add Employee is a page prop, not an API call, so it is not affected.
Admin > Configuration > WFO Policies / Settings stay available to Admin.

Menus are cached per session, so a change (a policy assigned, a role rule added) shows the menu item after the user's
next login. The pages and APIs follow the change immediately.

## Extra endpoints

- `GET /api/v2/wfo/lookups`: WFO-owned lookups (job titles, sub-units, employment statuses, locations) so HR and
  Admin need no access to the core PIM/Admin lookup APIs.
- `GET /api/v2/wfo/employees`: employee picker (filters: name/ID, sub-unit, job title, status, location) for WFO roles.

## Rollback

Restore the code first, then (FK-safe order):

```sql
DROP TABLE IF EXISTS ohrm_wfo_attachment_access, ohrm_wfo_attachment, ohrm_wfo_exception, ohrm_wfo_reminder,
  ohrm_wfo_assignment_rule, ohrm_wfo_day_result, ohrm_wfo_period_result, ohrm_wfo_correction,
  ohrm_wfo_employment_gap, ohrm_wfo_history, ohrm_wfo_bulk_assignment_skip, ohrm_wfo_bulk_assignment,
  ohrm_wfo_module_log, ohrm_wfo_client_posting, ohrm_wfo_schedule, ohrm_wfo_schedule_upload,
  ohrm_wfo_assignment, ohrm_wfo_job_title_default, ohrm_wfo_policy_version, ohrm_wfo_policy,
  ohrm_wfo_role_rule, ohrm_wfo_setting;

-- Menu items (children first), then screens and their permissions
DELETE FROM ohrm_menu_item WHERE menu_title IN ('WFO Policies', 'WFO Settings')
  AND screen_id IN (SELECT id FROM ohrm_screen WHERE module_id = (SELECT id FROM ohrm_module WHERE name = 'wfo'));
DELETE child FROM ohrm_menu_item child JOIN ohrm_menu_item parent ON parent.id = child.parent_id
  WHERE parent.menu_title = 'WFO' AND parent.level = 1;
DELETE FROM ohrm_menu_item WHERE menu_title = 'WFO' AND level = 1;
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id
  JOIN ohrm_module m ON m.id = s.module_id WHERE m.name = 'wfo';
DELETE s FROM ohrm_screen s JOIN ohrm_module m ON m.id = s.module_id WHERE m.name = 'wfo';

-- Data groups and their permissions
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name LIKE 'apiv2\_wfo\_%';
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name LIKE 'apiv2\_wfo\_%';
DELETE FROM ohrm_data_group WHERE name LIKE 'apiv2\_wfo\_%';

-- Roles (any permission still pointing at them), then the module
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id
  WHERE ur.name IN ('WfoHr', 'WfoViewer');
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_user_role ur ON ur.id = urs.user_role_id
  WHERE ur.name IN ('WfoHr', 'WfoViewer');
DELETE FROM ohrm_user_role WHERE name IN ('WfoHr', 'WfoViewer');
DELETE FROM ohrm_module WHERE name = 'wfo';

-- Lang strings, their translations, the group
DELETE t FROM ohrm_i18n_translate t JOIN ohrm_i18n_lang_string l ON l.id = t.lang_string_id
  JOIN ohrm_i18n_group g ON g.id = l.group_id WHERE g.name = 'wfo';
DELETE l FROM ohrm_i18n_lang_string l JOIN ohrm_i18n_group g ON g.id = l.group_id WHERE g.name = 'wfo';
DELETE FROM ohrm_i18n_group WHERE name = 'wfo';

DELETE FROM hs_hr_config WHERE name LIKE 'wfo.%';
```

Then `php bin/console cache:clear`. Users who are logged in keep the cached menu until they log in
again.

Rollback rehearsed on 2026-12-13 against a scratch copy of the test database: the SQL above ran without errors and
removed all 10 WFO tables, the module, 2 roles, 6 screens, the WFO menu items, 12 data groups with their API
permissions, the lang strings and `wfo.*` config, leaving the other core rows and tables unchanged. Running
`SchemaUpdate` (`orangehrm:wfo:schema`) afterwards restored everything, and a second run changed nothing.
Added since that rehearsal: the bulk-run tables `ohrm_wfo_bulk_assignment` and `ohrm_wfo_bulk_assignment_skip`
(dropped above, after `ohrm_wfo_history`, whose `bulk_assignment_id` points at them), the
`WFO Bulk Assignments` screen, the `apiv2_wfo_bulk_assignments` data group and the `wfo.default_policy` config
(all removed by the module-wide statements above).
Added later: `ohrm_wfo_assignment_rule` (dropped above, before `ohrm_wfo_policy`), the data groups
`apiv2_wfo_assignment_rules` and `apiv2_wfo_assignment_rules_apply`, and the `wfo.assignment_rules_migrated` config
(removed by the `apiv2\_wfo\_%` and `wfo.%` statements above).
The evaluation tables `ohrm_wfo_day_result`, `ohrm_wfo_period_result`, `ohrm_wfo_correction` and
`ohrm_wfo_employment_gap` are in the DROP list above, and the data groups `apiv2_wfo_corrections` and
`apiv2_wfo_evaluations` fall under the same `apiv2\_wfo\_%` statements. Rolling back the evaluation also
means removing the `orangehrm:wfo:evaluate` schedule: it goes with the code.
Step 3 added `ohrm_wfo_exception`, `ohrm_wfo_attachment`, `ohrm_wfo_attachment_access` (before
`ohrm_wfo_attachment`, which it points at) and `ohrm_wfo_reminder`, all in the DROP list above. To roll back only
these, restore the code first, then:

```sql
DROP TABLE IF EXISTS ohrm_wfo_attachment_access, ohrm_wfo_attachment, ohrm_wfo_exception, ohrm_wfo_reminder;
DELETE FROM ohrm_wfo_history WHERE entity = 'exception';

-- Step 3 menu items, then the screens' permissions and the screens
DELETE mi FROM ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id
  WHERE s.action_url IN ('applyException', 'viewRequests', 'complianceReport');
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id
  WHERE s.action_url IN ('applyException', 'viewRequests', 'complianceReport');
DELETE FROM ohrm_screen WHERE action_url IN ('applyException', 'viewRequests', 'complianceReport');

-- Step 3 data groups and their permissions
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name IN ('apiv2_wfo_my_exceptions', 'apiv2_wfo_my_exception_attachments', 'apiv2_wfo_exceptions',
    'apiv2_wfo_exception_attachments', 'apiv2_wfo_history', 'apiv2_wfo_reports_compliance',
    'apiv2_wfo_reports_compliance_days');
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name IN ('apiv2_wfo_my_exceptions', 'apiv2_wfo_my_exception_attachments', 'apiv2_wfo_exceptions',
    'apiv2_wfo_exception_attachments', 'apiv2_wfo_history', 'apiv2_wfo_reports_compliance',
    'apiv2_wfo_reports_compliance_days');
DELETE FROM ohrm_data_group
  WHERE name IN ('apiv2_wfo_my_exceptions', 'apiv2_wfo_my_exception_attachments', 'apiv2_wfo_exceptions',
    'apiv2_wfo_exception_attachments', 'apiv2_wfo_history', 'apiv2_wfo_reports_compliance',
    'apiv2_wfo_reports_compliance_days');
```

Then `php bin/console cache:clear`. Rehearsed on 2026-12-17 on a local scratch database after
`orangehrm:wfo:schema`, inside a transaction that was then rolled back: it removed the 3 menu items, the 3 screens
with their 5 role rows and the 7 data groups with their 7 API permissions and 13 role rows, and nothing else.

The seeded email rows stay behind after a table rollback; remove them (templates and processors first, FK order):

```sql
DELETE t FROM ohrm_email_template t JOIN ohrm_email e ON e.id = t.email_id
  WHERE e.name IN ('wfo.exception.submitted', 'wfo.exception.decided', 'wfo.makeup.reminder');
DELETE p FROM ohrm_email_processor p JOIN ohrm_email e ON e.id = p.email_id
  WHERE e.name IN ('wfo.exception.submitted', 'wfo.exception.decided', 'wfo.makeup.reminder');
DELETE FROM ohrm_email WHERE name IN ('wfo.exception.submitted', 'wfo.exception.decided', 'wfo.makeup.reminder');
```

The full rollback at the top of this section does not remove them either: run this block after it.

To roll back only the menu rename (WFO Exceptions), run, for the `applyException` screen:

```sql
UPDATE ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id
  SET mi.menu_title = 'Apply for Exception' WHERE s.action_url = 'applyException';
```

Run `orangehrm:wfo:schema` again only with the old code, or it renames the item back. The rest of the My WFO
redesign is code and language strings; the strings are removed by the full rollback above.

To roll back only step 2b (the Daily Report screen, menu and data groups; the My WFO changes are code only),
restore the code first, then:

```sql
DELETE mi FROM ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id WHERE s.action_url = 'dailyReport';
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id
  WHERE s.action_url = 'dailyReport';
DELETE FROM ohrm_screen WHERE action_url = 'dailyReport';
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name IN ('apiv2_wfo_reports_daily', 'apiv2_wfo_my_summary', 'apiv2_wfo_my_days');
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name IN ('apiv2_wfo_reports_daily', 'apiv2_wfo_my_summary', 'apiv2_wfo_my_days');
DELETE FROM ohrm_data_group
  WHERE name IN ('apiv2_wfo_reports_daily', 'apiv2_wfo_my_summary', 'apiv2_wfo_my_days');
```

The widened `VARCHAR(32)` columns can stay: older code only writes shorter values. The statements are not
rehearsed. The full rollback above already covers all of these rows.

To roll back only the assignment rules (keeping the rest of WFO), restore the code first, then:

```sql
DROP TABLE IF EXISTS ohrm_wfo_assignment_rule;
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name IN ('apiv2_wfo_assignment_rules', 'apiv2_wfo_assignment_rules_apply');
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name IN ('apiv2_wfo_assignment_rules', 'apiv2_wfo_assignment_rules_apply');
DELETE FROM ohrm_data_group WHERE name IN ('apiv2_wfo_assignment_rules', 'apiv2_wfo_assignment_rules_apply');
DELETE FROM hs_hr_config WHERE name = 'wfo.assignment_rules_migrated';
```

`ohrm_wfo_job_title_default` still holds the job-title defaults, so the older code finds them unchanged.

## Files

- Migration: `installer/Migration/Fork/Wfo/` (`Migration.php`, `SchemaUpdate.php`, `permission/`,
  `lang-string/`), registered in `installer/Util/AppSetupUtility.php` (`'5.9.1'`).
- Plugin: `src/plugins/orangehrmWfoPlugin/` (`config/WfoPluginConfiguration.php` registers the
  `WfoClock` service and `Command/WfoSchemaCommand.php`; `Menu/WfoAdminConfigurationMenuConfigurator.php`).
- Step 2b: `Service/ReportService.php`, `Api/WfoDailyReportAPI.php`, `Api/WfoMyDaysAPI.php`,
  `Api/WfoMySummaryAPI.php`; pages in `src/client/src/orangehrmWfoPlugin/` (Daily Report, My WFO).
- My WFO redesign: `Service/MyWfoService.php`; components `WeekTiles`, `UpcomingOfficeDays`, `MissedDaysList`
  (My WFO) and `MyExceptionView` (WFO Exceptions) in `src/client/src/orangehrmWfoPlugin/components/`.
- Schedules screens: `Api/WfoScheduleTodayAPI.php`, `Service/TodayScheduleService.php`, `TodayScheduleExport.php`,
  `Evaluation/WfoEngine.php` (`dueOn`), `Controller/File/TodayScheduleExportController.php`; components
  `TodayScheduleTab`, `ManageScheduleTab`, `SetScheduleDialog` and page `Schedules.vue`
  (`SetScheduleTab` is gone).
- Schedules redesign: `Service/ScheduleBulkService.php`, `ScheduleUploadService.php`, `ScheduleUploadStatus.php`,
  `ScheduleFileStore.php`, `CurrentScheduleExport.php`, `Dao/WfoScheduleUploadDao.php`, `entity/WfoScheduleUpload.php`,
  `Controller/ScheduleUploadController.php`, `Controller/File/{ScheduleTemplate,CurrentScheduleExport,ScheduleUploadFile}Controller.php`;
  components `WfoTabs`, `WeekdayTiles`, `EmployeeScheduleHistory`, `UploadsTab`, `ClientPostingsTab`
  and page `ScheduleUploadDetail`.
- New-employee hook: `Subscriber/WfoNewEmployeeSubscriber.php` (Doctrine `postPersist` on `Employee` marks
  it new; PIM's `EMPLOYEE_SAVED`/`EMPLOYEE_ADDED` then assigns) and `Service/WfoNewEmployees.php`.
- Patched core files (marked `Fork patch (WFO)`): `src/lib/framework/Services.php` (service ids),
  `orangehrmPimPlugin/Api/EmployeeAPI.php` (`wfoPolicyId`/`wfoExempt` on create),
  `orangehrmPimPlugin/Controller/SaveEmployeeController.php` (`wfo-choices` prop),
  `orangehrmCorePlugin/Service/MenuService.php` (hides the WFO side-panel item, see "Who sees WFO"),
  `src/client/src/orangehrmPimPlugin/pages/employee/SaveEmployee.vue` (WFO Policy field).

## Re-applying on an upstream upgrade

Move the `Wfo` migration to the new top version's entry in `MIGRATIONS_MAP`, after
`AttendanceDeviceImport`.

## WFO Planner (2026-12-28)

A third role rule kind, `PLANNER` (user role `WfoPlanner`, "WFO Planner"), so named people can manage bulk
assignment rules and schedule uploads without being WFO HR and without the Admin role. Admin adds and removes
Planner (and Viewer) rules; HR cannot. Admin lost its grants on `apiv2_wfo_assignment_rules` and its update on
`apiv2_wfo_default_policy` (read kept for WFO Policies): `orangehrm:wfo:schema` revokes them on every run
(`REVOKED_GRANTS`), since the seeding only ever adds flags. Apply Rules skips the caller's own record whatever
their role.

**Known gap (accepted 2026-12-28, as for HR):** a Planner (or HR user) can write a rule that matches only
themselves, for example sending themselves to Exempt. Their own Apply Rules run skips them, but the next run by
another Planner or HR applies it. History records who wrote the rule and who ran it. A later change could flag
rule-driven changes to the rule author's own record in the Apply Rules preview. Deploy: code, `orangehrm:wfo:schema`, `cache:clear`; menus show at the next login.

## Home town

Periods during which an employee works from their home town. Entity `WfoHometownRequest`
(`ohrm_wfo_hometown_request`, created by `orangehrm:wfo:schema`), service `HometownService`. WFO HR is the only
decision maker: there is no manager approval step.

### Who sees what

| Who | Sees | Can do |
|---|---|---|
| Employee | own requests (`/my` endpoints; the "consulted" list is never returned) | apply (setting `link`), cancel a pending or "Needs information" request, cancel an approved one before it starts, add/remove documents while pending or "Needs information", resubmit a sent-back request |
| WFO HR | all | record a period (approved at once), approve (optionally shorter dates), reject (comment required), send a pending request back for more information, end an approved period early, cancel an approved period (asks to confirm). The screen offers Reject, not Cancel, on a pending request; the API itself accepts `CANCEL` from HR on a pending one |
| WFO Viewer (incl. DMs, CXOs) | all, documents included | read only |
| Supervisor | requests of employees who report **directly** to them (any reporting method), file names only | read only |

A user who is both Viewer and supervisor sees all. HR cannot decide, end or cancel their own request. A
supervisor with at least one active direct reportee reaches WFO > Requests even when exempt or without a
policy; the page then shows only the Home town tab. Every document view or download is logged
(`WfoAttachmentAccess`).

### Rules (as built)

- `from <= to`. Employees may back-date by at most `wfo.exception_backdate_days`; HR any date on or after the
  WFO go-live date.
- One active period: a new request cannot overlap another PENDING or APPROVED one of the same employee.
- BLOCK schedule on any day of the range: the employee cannot apply and HR cannot record (422). FLEX periods
  are stored and shown but have no evaluation effect yet.
- Approve: inside the requested range only. In one transaction PENDING and APPROVED exceptions dated inside the
  period are cancelled (reason "Covered by home-town period"), make-up dates inside it named by other
  exceptions are cleared (the exception stays APPROVED_MAKEUP without a date), history rows are written, and
  the employee is re-evaluated from `from_date`.
- Exceptions (and make-up dates) inside an APPROVED period are refused.
- End early (approved only): new end >= `from_date - 1` and < `to_date`; before `from_date` cancels the
  request. Later days are required again. Cancelling an approved period re-evaluates from `from_date`;
  cancelled exceptions are not restored.
- Wrong-status actions by HR answer 403 (not 422 as exceptions do).
- The decision dialog warns when the approved range exceeds `wfo.hometown_warn_days`; it does not block.
- Every create, decision, cancel and end-early writes a `WfoHistory` row (entity `hometown`).

### Send back and resubmit

- Status `INFO_REQUESTED`, shown as "Needs information". It is active: it blocks overlapping requests like
  PENDING and never excuses days.
- HR sends a PENDING request back with a note (required, max 1000; never on their own request). The applicant
  changes dates, home town, reason and documents and must write a reply (required, max 1000) to resubmit:
  the status returns to PENDING and `requested_from/to` and `from/to` take the new dates. The apply rules run
  again (overlap excluding itself, block policy, back-dating, visibility setting). Any number of rounds.
- While "Needs information": the applicant can cancel and add/remove documents; HR can reject or cancel. HR
  cannot approve until it is resubmitted, because approval decides on what the applicant last sent.
- Thread: every HR note and applicant reply is kept in `ohrm_wfo_hometown_note` (kinds `HR_NOTE`, `REPLY`),
  in order with author and time, and shown to everyone who can see the request, the applicant included. It is
  purged with the request and is in the GDPR access export.
- Sorting with `pendingFirst`: PENDING, then INFO_REQUESTED, then the rest.

### PM and/or DM comments

The name picker is labelled "PM and/or DM consulted". HR can also enter free-text "Comments from PM and/or DM"
(optional, max 2000, column `manager_comments`) when approving, rejecting, sending back or recording. Like the
names, they are never returned by the `/my` endpoints; HR, Viewers and supervisors see them, except on their own
request (an applicant who is WFO HR or a Viewer gets neither field there). Leaving the param out keeps the stored
text; sending it blank clears it.

### Endpoints and data groups

| Endpoint | Data group |
|---|---|
| `/api/v2/wfo/hometown-requests` (GET, POST), `/{id}` (GET, PUT: `APPROVE`, `REJECT`, `END`, `CANCEL`, `SEND_BACK` with `note`, optional `consulted`, `managerComments`) | `apiv2_wfo_hometown_requests` |
| `/api/v2/wfo/hometown-requests/{requestId}/attachments` | `apiv2_wfo_hometown_request_attachments` |
| `/api/v2/wfo/hometown-preview` (what an approval would cancel or release) | `apiv2_wfo_hometown_preview` (WfoHr read) |
| `/api/v2/wfo/my/hometown-requests` (GET, POST), `/{id}` (GET, PUT `CANCEL` or `RESUBMIT` with `fromDate`, `toDate`, `homeTown`, `reason`, `reply`) | `apiv2_wfo_my_hometown_requests` |
| `/api/v2/wfo/my/hometown-requests/{requestId}/attachments` | `apiv2_wfo_my_hometown_request_attachments` |
| `/api/v2/wfo/my/hometown-preview` | `apiv2_wfo_my_hometown_preview` (ESS read) |

Supervisors get scoping from the API (direct reportees only), not from the core Supervisor role's chain
visibility. Files opened through `/wfo/attachments/{id}`, as for exceptions.

### Settings

| Key | Default | Meaning |
|---|---|---|
| `wfo.hometown_visibility` | `link` | `link`: employees see "Other requests" on My WFO and can apply. `approvers_only`: the link and the employee API are closed; HR can still record |
| `wfo.hometown_warn_days` | `30` | Calendar-day length above which the decision dialog warns |

Both are on the WFO Settings page.

### Emails

| Email | To | Link |
|---|---|---|
| `wfo.hometown.submitted` | WFO HR, when an employee applies | `/wfo/viewRequests?tab=hometown` (opens the Home town tab) |
| `wfo.hometown.decided` | the employee, on approve, reject, end early, cancel or HR recording; lists cancelled exceptions and released make-up dates in one mail | My WFO |
| `wfo.hometown.sent_back` | the employee, when HR sends the request back, with the note | My WFO |
| `wfo.hometown.resubmitted` | WFO HR, when the employee resubmits, with the reply | Home town tab |
| `wfo.hometown.employee_cancelled` | WFO HR, when the employee cancels | Home town tab |
| `wfo.hometown.manager` | managers of the employee (below), on apply, HR recording, HR decisions and employee cancel | Home town tab (`/wfo/viewRequests?tab=hometown`) |

No manager mail for send-back or resubmit rounds, so managers learn of changed dates only at the decision.

**Managers** (`Service/HometownManagerResolver.php`): the employee's direct supervisors (Report-to) plus their
DM. The DM is found by walking up Report-to level by level (supervisor, their supervisor, ...); the first level
containing a WFO Viewer gives the DM(s), whether or not they have a work email (one without email gets nothing
and the walk does not go further). Other Viewers are not managers. Each person gets one mail; never the
performer or the employee; terminated employees and those without a work email get nothing; the walk is
cycle-safe. For the events HR is also mailed about (apply, employee cancel) a manager who is also WFO HR gets
only the HR mail.

Links are absolute only when `instance.base_url` is set.

### Evaluation effect

Approved periods are loaded per employee into `EmployeeInputs`. An expected office day inside one is
EXCUSED with reason `HOMETOWN` ("Excused (home town)"), after holiday and leave checks, and also before the day
has passed (not NOT_YET). Each excused home-town work day extends an open make-up window by one work day, like
holidays. An office day attended inside a period is still counted, and an unscheduled one is EXTRA and can make
up an earlier miss. Pending requests never excuse days.

### Privacy

The GDPR access export includes `WfoHometownRequest` rows (`gdpr_access_employee_strategy.yml`), and the purge
strategy destroys them (`gdpr_purge_employee_strategy.yaml`).

Documents can be added and removed from the request dialog: by the employee while the request is pending, by
WFO HR (not on their own request) while it is pending or approved. Mails for end early and cancel carry only the
comment given for that action, not the earlier approval comment.

**Deploy:** code, then `orangehrm:wfo:schema` (creates the table, data groups, emails and lang strings), then
`cache:clear`. The frontend build is committed. Menus refresh at the next login (supervisors get the new Requests
menu item).
