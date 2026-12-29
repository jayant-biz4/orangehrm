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
- Fixing evaluation staleness for leave (see Today's Schedule, data source).

## Approaches considered (Today's Schedule data)

Design review (2026-12-29) showed stored day results can't be used: until 23:30 IST `asOf` is yesterday, so
today's stored rows are `NOT_YET` with no leave, holiday or exception excuse applied (`WfoEngine::evaluateDay`,
`EvaluationService::getAsOf`); client-posting days and not-yet-punched make-up days have no row at all.

- **A. Evaluate in memory with `asOf = today`** — chosen. `WfoInputLoader::load()` for the (filtered) current
  employees, then `WfoEngine::evaluate($inputs, asOf: today, today)` per employee; nothing is stored. Leave
  (approved and pending), holidays, waived/approved exceptions and home town apply exactly as the nightly run
  will apply them tonight. Postings and named make-up dates are read from the same loaded inputs. Fixed number
  of queries per request (the loader's batch queries). Cost: the engine evaluates each employee's whole range
  (go-live to today + 28); acceptance: under 2 s for all employees on the test server, measured before deploy.
  Leave applied today shows at once (the leave tables are read live).
- B. Stored day results — wrong before 23:30 (above); rejected.
- C. A separate "today" rule set (schedules + leave + holidays + exceptions queried directly) — duplicates the
  engine's excuse rules and would drift from the nightly result; rejected.

## Screens

### Tab bar

`WfoTabs` ids `today`, `manage`, `uploads`, `postings`. Labels "Today's Schedule", "Manage Schedule",
"Schedule Uploads", "Client Postings". Default tab `today`. `?tab=set` (old links, docs) maps to `manage`.
An employee arriving from Needs Setup (`empNumber` prop) opens `manage` filtered to that employee.
WFO Planner (`canEdit` false): Today, Manage (read-only: no ticks, no Set new schedule button), Uploads — as now.

### 1. Today's Schedule

- Hint: "Employees due in the office on {Weekday, d Mon yyyy}. People on leave, an approved exception or a home
  town period are left out." Date is today in `Asia/Kolkata` (`WfoClock`).
- Filters: Location, Sub Unit, Job Title, Employee Name (same components as today's Set schedule filters; the
  "Show employees" filter is not on this tab).
- Counts: Due in office, Fixed days, At a client site; note "Flexible and block policies don't fix a day, so they
  are not listed here."
- Table columns: Id, Employee Name, Job Title, Location, Sub Unit, Why today, Office days this week.
- Download (Excel): same rows and columns.
- Footer: "Date is always today; to look at another day use Daily Report." Leave applied today is not reflected
  until the nightly run — say so in the hint ("updated nightly and when WFO data changes").

**Who is listed** (current employees with an assignment; engine run as above; `today` = `WfoClock::today()`):

| Case | Listed? | Why today |
|---|---|---|
| Today's row `expected` SCHEDULED, status ATTENDED / ATTENDED_MANUAL / NOT_YET / MISSED_OPEN (not excused) | yes | Schedule |
| Today's row `expected` SCHEDULED, status EXCUSED_PENDING (leave not decided) | yes | Schedule · leave pending |
| Today's row status EXCUSED (leave, holiday, home town, waived) or NOT_EVALUATED | no | — |
| An approved exception names today as its make-up date (`isNamedMakeupDate`) and today is not excused | yes | Make-up day |
| A client posting covers today, today is a work-week working day and not a holiday at their location | yes | Client posting · {client name} |
| FLEX / BLOCK / exempt with none of the above | no | — |

An employee matching several cases is listed once, first matching row above wins (posting before nothing).
Sort: Employee Id ascending (matches the first column).

**Counts**: "Due in office" = rows with Why today Schedule, leave pending or Make-up day; "Make-up days" = the
Make-up rows (subset of Due in office); "At a client site" = posting rows (not in Due in office).

Location/Sub Unit/Job Title filters and columns use the current employee record (as Set schedule does).
"Office days this week" = weekdays of the schedule in force today; posting rows show "Client site".
Hint text: "Employees due in the office today ({date}). People on leave, a holiday, an approved exception or a
home town period are left out." No "updated nightly" wording (it is live).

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
- **From**: start date of the shown schedule (FIXED) or shown assignment (others).
- **Set by**: source of the shown schedule (as now: Upload / Edit / Earlier / Not set); for non-FIXED, the
  assignment source ("Rule" or the user) is out of scope — show "—".
- Show employees (new param `show=all|notSet|changesComing`): *Office days not set* = FIXED shown policy and
  no shown schedule; *Changes coming* = a next change exists, or the shown schedule/policy starts after today.
  The legacy `notSetOnly=true` keeps its old meaning (no schedule in force today) for existing callers/tests.

Excel download (`/wfo/export/current-schedule.xlsx`, file name unchanged, still unfiltered) gains a Type column
after Policy; Policy / Office days / Effective from follow the "shown" rules; its existing "Next change" and
"Next office days" columns follow the next-change schedule rule. Other columns unchanged.

### 3. Set new schedule popup

- Opens from "Set new schedule (k)" with the ticked employees.
- Table of chosen employees: Id, Employee Name, Policy, Office days now (with the next change if any).
- Office Days tiles, Effective From (a Monday, default next Monday), Remark — same rules and validation as the
  current side panel; the existing dry-run preview ("2 will be saved. 1 will be skipped: … reason") stays.
- Note: "Saving sets each person's office days from the effective date. A change already saved for that same
  date is overwritten; changes saved for later dates stay." (`ScheduleService::save` overwrites only a schedule
  with the same date.) If a chosen employee has a schedule starting after the effective date, the popup table
  shows it as their next change so HR sees it stays.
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
  existing unitIds (`tab_set_schedule` → "Manage Schedule", `tab_uploads` → "Schedule Uploads"); new unitIds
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
