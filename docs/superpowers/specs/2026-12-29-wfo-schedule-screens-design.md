# WFO Schedules screens rework — design

Date: 2026-12-29. Branch `feat/wfo-schedule-screens` (cut from `main` 4b3fc0466, which carries Home Town).
Ships to production together with Home Town, before WFO go-live on 2027-01-04.
Approved mockups: the "WFO Schedules rework mockups" canvas (4 screens), as revised on 2026-12-29.

## Why

WFO › Schedules has one working tab, "Set schedule". Its "Office days now" and "Policy" columns show only what is
in force today. Before go-live every live schedule (85) and policy (145) starts on 1 or 4 Jan, so every row is
blank and people think nothing is set. There is no screen that shows the whole schedule, or who is due in the
office today.

## Goals

1. **Today's Schedule**: only the employees due in the office today, filterable.
2. **Manage Schedule**: every current employee with location, policy, type and office days, including schedules
   and policies that start later. HR ticks employees and sets a new schedule in a popup.
3. **Set new schedule** moves from the side panel into a popup; the result of the save shows in the same popup.
4. Tabs become: **Today's Schedule · Manage Schedule · Schedule Uploads · Client Postings**.

## Non-goals

- Days of month for monthly policies (no such policy yet; revisit when one exists).
- A date picker on Today's Schedule (other days stay on the Daily Report).
- Changes to Schedule Uploads or Client Postings beyond the tab label.

## Approaches considered (Today's Schedule data)

Design review (2026-12-29) showed stored day results can't be used: until 23:30 IST `asOf` is yesterday, so
today's stored rows are `NOT_YET` with no leave, holiday or exception excuse applied (`WfoEngine::evaluateDay`,
`EvaluationService::getAsOf`); client-posting days and not-yet-punched make-up days have no row at all.

- **A. A one-date engine method** — chosen (after plan review 2026-12-29). New `WfoEngine::dueOn(EmployeeInputs
  $in, string $date): ?array` that applies the engine's own calendar and excuse rules to a single date, treating
  it as past for excuses (leave, holiday incl. the half-day setting, home town, waived or approved-make-up
  exception). It reuses the engine's private helpers, so the rules live in one place. `WfoInputLoader::load()`
  gains an optional date range so this screen loads only today's leave/holidays/exceptions/home town/postings
  (not go-live to today + 28). Fixed number of queries per request; cost does not grow over the year. Presence
  is not needed. Nothing is stored. Leave applied today shows at once.
- B. Stored day results — wrong before 23:30 (above); rejected.
- Full in-memory evaluation with `asOf = today` — correct but walks each employee's whole history on every
  open of the default tab; rejected.
- C. A separate "today" rule set (schedules + leave + holidays + exceptions queried directly) — duplicates the
  engine's excuse rules and would drift from the nightly result; rejected.

## Screens

### Tab bar

`WfoTabs` ids `today`, `manage`, `uploads`, `postings`. Labels "Today's Schedule", "Manage Schedule",
"Schedule Uploads", "Client Postings". Default tab `today`. `?tab=set` (old links, docs) maps to `manage`.
An employee arriving from Needs Setup (`empNumber` prop) opens `manage` filtered to that employee.
WFO Planner (`canEdit` false): Today, Manage (read-only: no ticks, no Set new schedule button), Uploads — as now.

### 1. Today's Schedule

- Date is today in `Asia/Kolkata` (`WfoClock`); texts below.
- Filters: Location, Sub Unit, Job Title, Employee Name (same components as today's Set schedule filters; the
  "Show employees" filter is not on this tab).
- Counts and texts: see below.
- Table columns: Id, Employee Name, Job Title, Location, Sub Unit, Why today, Office days this week.
- Download (Excel): same rows and columns.

**Who is listed** (current employees; `today` = `WfoClock::today()`; `WfoEngine::dueOn($in, today)`):

Not listed at all when: before go-live, not employed today (terminated / employment gap), WFO module off today.
Then, in order:

| Case | Listed? | Why today |
|---|---|---|
| Excused today: approved leave, holiday (engine rule incl. half-day setting), home town, approved exception (waived or approved make-up) | no | — |
| Client posting covers today and today is a working day of the work week | yes | Client posting · {client name} |
| FIXED version, valid schedule in force today includes today's weekday, leave pending today | yes | Schedule · leave pending |
| FIXED version, valid schedule in force today includes today's weekday | yes | Schedule |
| An approved exception names today as its make-up date | yes | Make-up day (· leave pending if pending leave) |
| Otherwise (FLEX, BLOCK, exempt, invalid or no schedule, not a scheduled weekday) | no | — |

Attendance/presence sources do not matter (being due in does not depend on them). Sort: Employee Id ascending.

**Counts**: "Due in office" = Schedule, leave pending and Make-up rows; "Make-up days" = Make-up rows (a subset);
"At a client site" = posting rows (not in Due in office).

Hint: "Employees due in the office today, {Weekday, d Mon yyyy}. People on leave, a holiday, an approved
exception or a home town period are left out." Note: "Flexible and block policies don't fix a day, so they are
not listed here." Footer: "Date is always today; to look at another day use Daily Report."

Location/Sub Unit/Job Title filters and columns use the current employee record (as Set schedule does).
"Office days this week" = weekdays of the schedule in force today; posting rows show "Client site".

### 2. Manage Schedule

- Hint: "Everyone's policy and office days, including changes that start later. Tick employees, then Set new
  schedule." Download (Excel) button.
- Filters: Location, Sub Unit, Job Title, Employee Name, Show employees: Show all / Office days not set /
  Changes coming.
- Header: "Employees (N) · k selected"; button "Set new schedule (k)", disabled at 0, hidden for Planner.
- Columns: [tick], Id, Employee Name, Job Title, Location, Policy, Type, Office days, From, Set by, Actions
  (History, as now).

**Which schedule and policy a row shows** (today = `WfoClock::today()`):

- *Shown schedule* = the schedule in force today, else the earliest one starting after today.
- *Shown policy* = the assignment in force today, else the earliest starting after today; its version on the
  later of today and the assignment's start.
- *Next change* = the earliest schedule starting after the shown schedule's start, and for the policy the earliest
  of: an assignment starting after the shown assignment's start, or a new version of the shown policy starting
  after the shown version's start (both lines may show). Rendered as an orange line under Office days /
  Policy: "From 11 Jan: Tue, Thu, Fri", "From 1 Feb: Managers monthly".
- **Type**: from the shown policy version — "Weekly · Fixed", "Monthly · Flexible", "Quarterly · Block", etc.
  (period W/M/Q × FIXED/FLEX/BLOCK); "Exempt" for an exempt assignment; empty with no assignment.
- **Office days**: FIXED → shown schedule's weekdays ("Not set" chip when none); FLEX → "{n} days a
  {week|month|quarter}, any days"; BLOCK → "Block"; Exempt → "—".
- **From**: start date of the shown schedule (FIXED) or of the shown assignment (others). `shown.policy.from` is
  the assignment start.
- **Set by**: source of the shown schedule (as now: Upload / Edit / Earlier / Not set); for non-FIXED, the
  assignment source ("Rule" or the user) is out of scope — show "—".
- Show employees (new param `show=all|notSet|changesComing`): *Office days not set* = FIXED shown policy and
  no shown schedule; *Changes coming* = a next change exists, or the shown schedule/policy starts after today.
  `show` is applied before the 1000-employee cap. The legacy `notSetOnly=true` keeps its old meaning; sent with
  `show`, both apply (AND).
  The legacy `notSetOnly=true` keeps its old meaning (no schedule in force today) for existing callers/tests.

Excel download (`/wfo/export/current-schedule.xlsx`, file name unchanged, still unfiltered) gains a Type column
after Policy; Policy / Office days / Effective from follow the "shown" rules; its existing "Next change" and
"Next office days" columns follow the next-change schedule rule; Set by / Upload / Remark follow the shown
schedule. Other columns unchanged.

### 3. Set new schedule popup

- Opens from "Set new schedule (k)" with the ticked employees.
- Table of chosen employees: Id, Employee Name, Policy, Office days now (with the next change if any).
- Office Days tiles, Effective From (a Monday, default next Monday), Remark — same rules and validation as the
  current side panel; the existing dry-run preview ("2 will be saved. 1 will be skipped: … reason") stays.
- Note: "Saving sets each person's office days from the effective date. A change already saved for that same
  date is overwritten; changes saved for later dates stay." (`ScheduleService::save` overwrites only a schedule
  with the same date.) If a chosen employee has a schedule starting after the effective date, the popup table
  shows it as their next change so HR sees it stays. Only the first later schedule is shown (ruling: rare case).
- Save → same popup shows the result: "Schedule saved for 2 of 3 employees", table Id, Employee Name, Result
  (Saved / Skipped), Detail (the new days, or the skip reason). Buttons: "Set schedule for skipped (n)"
  (re-opens the form with only the skipped employees ticked) and "Done" (closes, reloads the list, keeps the
  saved rows ticked).
- Saving still goes through `ScheduleBulkService::saveMany()` unchanged.

## Back end

- `ScheduleBulkService::getEmployees()` returns, per employee, the shown schedule/policy (period, schedule type,
  required days), next changes, and supports `show`. `getPoliciesInForce()` is NOT changed (used by the upload
  check and export); a new method resolves shown/next policies, loading all versions of the involved policies
  in one query. Existing response fields keep their meaning; new fields are additive.
- New `GET /api/v2/wfo/schedule-today` (filters locationId, subunitId, jobTitleId, empNumber) → rows + meta
  counts. Permission entry `apiv2_wfo_schedule_today` in `installer/Migration/Fork/Wfo/permission/api.yaml`
  (WFO HR + Planner read, copied from schedule-employees); `WfoApiPermissionTest` extended. Current employees only.
- New `/wfo/export/today-schedule.xlsx` with the same filters; its controller repeats the HR/Planner check of
  `CurrentScheduleExportController`.
- Lang strings in `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`: tab labels change value under their
  existing unitIds (`tab_set_schedule` → "Manage Schedule", `tab_uploads` → "Schedule Uploads", which also renames the Uploads tab heading — intended); new unitIds
  for new text. Old `set_schedule_hint` text replaced (it wrongly said saving replaces the current schedule).
- Needs Setup's `?empNumber=` prefill opens Manage with the employee filter set; Jest tests pinning the `set`
  tab and the side panel (`Schedules.spec.ts`, `SetScheduleTab.spec.ts`) are rewritten; docs `?tab=` list
  updated.
- No schema change.

## Constraints

- Fork style: GPL header, php-cs-fix, Conventional Commits, fictional names in fixtures and docs.
- Docs: `docs/fork-wfo.md` Schedules section updated.
- Production go-live 2027-01-04; shipped with Home Town as one release.

## Left to the builder

- Component split for the popup (new `SetScheduleDialog.vue` suggested) and the two tabs.
- Exact DAO queries, as long as one request per tab load (no per-row queries).
