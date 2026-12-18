# Work From Office (WFO) Module — Requirements Specification

Date: 2026-12-12
Status: Draft v5 (owner's second round of answers, plus fixes from the technical review, 2026-12-12). Review findings folded in (section 12). The owner answered the blocking questions on
2026-12-12 (section 13). The remaining questions don't block the technical spec.
Owner: HR / Engineering
Mock UI: "WFO module mock UI" canvas (7 screens), a private claude.ai artifact.

## 1. Purpose

The company is moving to a hybrid model with a required number of days in the office. HR needs to:

- say who must be in the office, how often, and on which days;
- see, every day, who kept to their schedule, using the office's eSSL biometric device;
- handle exceptions (a missed office day, made up later) and longer stays at the employee's home
  town, both approved by HR only;
- report compliance over any period, by location and other filters.

Employees need a simple way to see their own schedule, apply for exceptions and longer
work-from-home-town periods, and track their own compliance.

The rules (how often, how many days, which kind of schedule) must be configurable, because they
will change. Today's plan is the first configuration, not the only one.

## 2. Background and context

- OrangeHRM 5.9.1 fork. Every business area is a plugin. Admin > Configuration > Modules turns
  modules (Leave, Time, Claim, …) on and off. A disabled module's pages and connections from other
  apps are blocked.
- Office presence comes from the eSSL device. Since release `v5.9.1-biz4.6` the device's punches are
  synced into OrangeHRM attendance (see `docs/fork-attendance-device-import.md`):
  - one record per day;
  - a record the device creates has the punch-in note `eSSL device`;
  - when the employee already punched in on the web, app or bot, the device fills that record's
    punch-out and gives it the punch-out note `eSSL device`;
  - the device's day starts at 08:00, so earlier punches belong to the day before.
- Employees also punch in and out from the web, the mobile app and the Teams bot (hr-automation).
  Those punches say nothing about where the person was.
- Holidays can be org-wide or per location (`docs/fork-location-holidays.md`). The work week
  (Leave > Configure > Work Week) is **one for the whole organisation**. Leave is applied and approved
  in the Leave module.
- Current plan:
  - **Standard employees:** 2 office days a week.
  - **PMs and above:** 3 office days a week.
  - **Remote employees** (a separate arrangement; they live in their home towns): no weekly
    schedule, but 2 weeks in the office every quarter.
  - A missed office day must be made up within the next 2 weeks.

## 3. Scope

### In scope

1. A separate WFO plugin that an admin can turn on and off.
2. Admin-defined WFO policies (period, required days, schedule type) and the assignment of employees
   to policies.
3. Employee office schedules, set one at a time by HR or uploaded from a spreadsheet, validated
   against the employee's policy.
4. Office presence from eSSL device records, with an HR correction for missed taps or device
   downtime.
5. A daily report.
6. WFO exceptions (a missed scheduled day, with an optional make-up day), approved by HR.
7. Extended work-from-home-town periods (a date range, justification, supporting documents),
   approved by HR.
8. A compliance report for any period, with filters including location, and CSV export.
9. Email notifications for applications and decisions.

### Out of scope (this release)

- Penalties, salary deductions or leave deductions for non-compliance. The module reports; it does
  not act.
- Changes to the Teams bot reminders (phase 2b: stop reminding people who are in the office).
- Moving the Teams bot to the OrangeHRM API (separate phase 2 item).
- Presence evidence other than the eSSL device (office Wi-Fi, IP ranges, geofencing).
- A work week per location. The organisation's single work week is used (Q27).
- Desk or seat booking.
- A mobile-app screen. The pages are web pages that work in a phone browser.

## 4. Users and roles

| Role | Who | Can |
|---|---|---|
| **WFO HR** | HR users: the HR sub-unit plus named users, set in the WFO settings (Q32). Independent of the OrangeHRM role | The only people who **approve** exceptions, home-town requests and block plans; assign policies; set and upload schedules; mark **client postings**; correct presence; receive HR emails; see documents and all reports (Q31) |
| **WFO viewer** | Named Admin users, Delivery Managers (DMs) and CXOs: DM and CXO job titles plus named users, set in the WFO settings (Q1, Q32) | See requests, supporting documents and all reports. No decisions or changes |
| **Admin** | OrangeHRM Admin users | Turn the module on and off; WFO settings and policies (Admin > Configuration). **Not** the HR tasks above, unless they're also WFO HR (Q34) |
| **Employee** | Every employee (ESS, "employee self-service") | See own schedule and compliance, apply for exceptions and home-town periods, plan own blocks (Remote policy), cancel own pending applications, see own documents |
| **Supervisor** | Employees with subordinates | Optional, see Q2: see their team's schedules and compliance. No approvals, no documents |
| **System** | Nightly job | Evaluate compliance, send notifications |

Service accounts that hold the Admin role (e.g. `essl-sync`) are never WFO HR or viewers.

Principle: **Admin configures, HR operates.** Everything that affects a particular employee's
requirement or result is an HR task.

## 5. Glossary

| Term | Meaning |
|---|---|
| **Work day** | A day on the organisation's work week, excluding (mandatory) holidays for the employee's location |
| **Holiday** | A mandatory holiday (Leave > Configure > Holidays). Optional holidays (Leave > Configure > Optional Holidays) aren't holidays for WFO: they count only when the employee took them, as "Optional Holiday" leave |
| **Device day** | The day as the eSSL sync counts it: 08:00 to 08:00 the next morning |
| **Office day** | A work day with a punch from an office presence source (FR-4.1; by default the eSSL device), or an HR correction marking the employee in the office |
| **Policy** | A named rule set: period, required office days, schedule type |
| **Period** | The unit compliance is counted in: week (Monday to Sunday), calendar month or quarter (Q9) |
| **Schedule** | For a fixed-weekdays policy, the weekdays the employee must be in the office |
| **Block** | For a block policy, one planned run of consecutive work days in the office. A quarter can have several blocks |
| **Expected day** | A work day on which the employee must be in the office: a scheduled weekday, a block day, or a make-up date they named |
| **Excused day** | An expected day that counts as done without attending: holiday, leave (FR-5.8), approved home-town period, or an exception HR waived. The owner's rule: leave on a WFO day is as good as coming in |
| **Exception** | An employee's application to miss an expected day, approved or rejected by HR |
| **Make-up day** | An extra office day inside the make-up window that cancels a missed expected day |
| **Make-up window** | From the day after the miss to the end (Sunday) of the second week after the week of the miss. Example: a miss on Tue 5 Jan can be made up until Sun 24 Jan |
| **Home-town period** | An approved date range when the employee works from their home town, with no office requirement. Not the same as the Remote policy |
| **Exempt** | An assignment, with an effective date, meaning the employee isn't evaluated and can't apply for exceptions |
| **Client posting** | A date range in which HR has marked the employee as posted at a client location. The employee is exempt for those dates (FR-2.11) |
| **Effective date** | The date a change starts to apply. Earlier dates keep the old value, so history is kept |
| **Provisional** | A result that may still change because device data can arrive late (FR-4.4) |
| **Pro rata** | In proportion. Example: 7 days a month, 1 holiday in 22 work days → round down(7 × 21 ÷ 22) = 6 required |
| **Violation** | A rule broken in a period (section 10) |
| **Flag** | Something HR should see that isn't a violation (section 10) |

## 6. Functional requirements

Priorities: **M** = must have for the first release, **S** = should have, **C** = could have.

### 6.1 Module and settings

| ID | Requirement | Priority |
|---|---|---|
| FR-1.1 | The WFO module is a separate plugin with its own menu entry ("WFO"). | M |
| FR-1.2 | Admin > Configuration > Modules has a WFO switch. When it is off: <br>• the WFO menu disappears; <br>• WFO pages show the standard "module disabled" page; <br>• other apps connecting to OrangeHRM get no WFO data. <br>Data is kept. The switch blocks every WFO page for everyone, Admins included, so setup happens with the module **on** and the go-live date in the future: before go-live nothing is evaluated and employees see "WFO starts on <date>". | M |
| FR-1.3 | When the module is off, the nightly job does nothing and no WFO emails are sent. The job checks the switch itself. | M |
| FR-1.4 | A WFO settings page (Admin only, under Admin > Configuration) holds: <br>• **WFO HR:** the HR sub-unit plus named users; <br>• **WFO viewers:** the DM and CXO job titles plus named users (e.g. named Admins); <br>• every change to these two lists is kept in the history and emailed to WFO HR (Q33); <br>• the make-up window in weeks after the week of the miss (default 2); <br>• **allow a make-up day before the missed day** (default off); <br>• **home-town requests:** a small link on My WFO (default) or raised by HR only (FR-8.0); <br>• the minimum block length for block policies, in work days (default 5, Q29); <br>• the block plan deadline: days after the quarter starts (default 14, Q30); <br>• the settling period in work days (default 2, FR-4.4); <br>• the minimum time in the office for a day to count (default 0, meaning any device presence counts; see Q6); <br>• whether half-day leave or a half-day holiday excuses an expected day (default no, see Q5); <br>• how far back an employee may apply for an exception (default 7 days); <br>• the maximum attachment size (default 5 MB) and allowed file types (PDF, JPG, PNG); <br>• the warning length for home-town periods (default 30 days); <br>• the go-live date. Nothing before it is evaluated. | M |
| FR-1.5 | Settings have effective dates. An evaluation, including a re-run of past days, uses the settings in force on each day. | M |
| FR-1.6 | Days while the module was off are not evaluated and are not required. A make-up window that was open when the module was switched off is extended by the number of **calendar days** it was off. A switch counts from the next day. The module records when it is switched off and on. | M |

### 6.2 Policies

| ID | Requirement | Priority |
|---|---|---|
| FR-2.1 | Admin can create, edit, deactivate and list **policies** (under Admin > Configuration). A policy has: <br>• name and description; <br>• **period:** Weekly, Monthly or Quarterly; <br>• **required office days per period**; <br>• **schedule type** (FR-2.2); <br>• active or inactive. | M |
| FR-2.2 | Schedule types: <br>• **Fixed weekdays** (weekly only): the employee has a schedule of exactly *N* weekdays and must be in the office on those days. <br>• **Flexible count** (weekly, monthly or quarterly): any *N* work days in the period, no fixed days. <br>• **Block** (monthly or quarterly): *N* work days in the office per period, in one or more blocks of consecutive work days, planned in advance (FR-3.6). | M |
| FR-2.3 | The initial configuration can be set up without code: <br>• "Standard": Weekly, Fixed weekdays, 2. <br>• "Managers": Weekly, Fixed weekdays, 3. <br>• "Remote – quarterly block": Quarterly, Block, 10. <br>• A possible future "Monthly 7": Monthly, Flexible count, 7. | M |
| FR-2.4 | A policy in use can't be deleted, only deactivated. A deactivated policy can't be assigned again. Employees still on it stay on it until reassigned; they are shown in a banner on the Policies list and on the Needs setup view. | M |
| FR-2.5 | A change to a policy's rules (period, days, type) is saved as a new version with an effective date. Earlier periods keep the old rules. | M |
| FR-2.6 | Every employee in scope has exactly one policy on any date, or is Exempt. Exempt employees are never evaluated (e.g. field staff, directors). An employee on a client posting is exempt for the posting's dates, whatever their policy (FR-2.11). | M |
| FR-2.7 | WFO HR assigns policies to one employee, or in bulk to a filtered set (location, sub-unit, job title, employment status), with an effective date. | M |
| FR-2.8 | **Effective dates fall on the first day of a period**: a Monday for weekly policies, the 1st for monthly, the first day of the quarter for quarterly. This applies to policy assignments, policy rule changes and schedule changes, so a period never has two rule sets (see Q24). The one exception: an employee's first assignment can start on their joining date or the go-live date, and that first period is pro-rated (FR-5.10). | M |
| FR-2.9 | A **default policy** can be set per job title, so new employees get a policy without HR action. HR can still override it per employee. See Q3. | S |
| FR-2.10 | A **Needs setup** view (WFO HR and viewers) lists: <br>• employees with no policy, other than Exempt ones; <br>• employees on a fixed-weekdays policy with no valid schedule (e.g. moved from a 2-day to a 3-day policy). They aren't evaluated until fixed; <br>• employees on a block policy whose approved blocks cover fewer than *N* days 3 weeks before the period ends; <br>• employees whose policy differs from their job title's default (e.g. after a promotion); <br>• employees on a deactivated policy; <br>• employees with no location; <br>• employees with a policy whose Employee Id has never appeared in device data (a device code mismatch). | M |
| FR-2.11 | **Client postings.** Only WFO HR can mark an employee as posted at a client location: <br>• from date, optional to date (open-ended until ended), client name, optional note; <br>• the employee is exempt from WFO for those dates: no expected days, no make-ups, no violations; <br>• open misses from before the posting keep their windows, extended by the posting days; <br>• the posting shows on My WFO and in the reports ("Client posting"); <br>• OrangeHRM Admins can't create, change or end a posting unless they're WFO HR. | M |

### 6.3 Schedules

| ID | Requirement | Priority |
|---|---|---|
| FR-3.1 | For an employee on a **fixed-weekdays** policy, WFO HR sets the scheduled weekdays (e.g. Tue + Thu) with an effective date (a Monday). The schedule stays in force until replaced. | M |
| FR-3.2 | A schedule is checked against the employee's policy version on its effective date: <br>• it has exactly the required number of weekdays; <br>• every chosen weekday is on the organisation's work week. <br>An invalid schedule can't be saved. | M |
| FR-3.3 | Schedules have effective dates. A change creates a new version from a date (today or later; earlier dates need FR-3.9). The schedule history is visible. | M |
| FR-3.4 | **Spreadsheet upload (WFO HR only, not Admins).** WFO HR downloads a template, fills it in and uploads it. Columns: <br>• Employee Id; <br>• policy name (optional; also assigns the policy; `Exempt` is allowed); <br>• weekdays (e.g. `Tue,Thu`, for fixed-weekdays policies); <br>• block start date (for block policies); <br>• client posting: client name and from/to dates (blank = not posted); <br>• effective date. <br>The upload checks every row (unknown employee, unknown policy, wrong number of days, a weekday off the work week, bad date) and shows a result per row. Each row is saved completely or not at all. When some rows fail, HR chooses whether to save the valid ones ("2 rows have errors: save the other 48?"). | M |
| FR-3.5 | The upload accepts **.xlsx** and **.csv**. The template downloads as .xlsx. See Q8. | M |
| FR-3.6 | **Block plans.** An employee on a **block** policy plans their blocks for a period from My WFO: one or more date ranges, each at least the minimum block length, all inside the period, together covering at least *N* work days. Holidays inside a block don't count towards *N*. The plan goes to WFO HR, who approve or reject it (comment required to reject). The employee can change a plan; the change needs approval again, and the approved plan stays in force meanwhile. WFO HR can also enter or change a plan directly. **Deadline:** the employee submits the quarter's plan within the first 14 days of the quarter (FR-1.4, Q30). A block may start inside those 14 days if submitted before it starts. After the deadline only WFO HR can add or change a plan; a quarter with no approved plan at the deadline appears on Needs setup. | M |
| FR-3.7 | **Flexible count** policies have no schedule. | M |
| FR-3.8 | Employees see their current schedule or blocks, its history and their upcoming expected days on a **My WFO** page. | M |
| FR-3.9 | Backdating a schedule or a policy assignment is allowed for WFO HR only. It re-evaluates the affected periods (FR-5.9). | S |

### 6.4 Office presence

| ID | Requirement | Priority |
|---|---|---|
| FR-4.1 | An employee is **present** on a device day if that day has an attendance record whose punch-in **or** punch-out came from an **office presence source**. WFO Settings chooses these sources from the attendance sources that can prove office presence (default: the eSSL device). A punch whose time was edited afterwards still counts. | M |
| FR-4.2 | The device day starts at 08:00 (Q20: nobody arrives before 08:00), so no special rule is needed for early punches. | — |
| FR-4.3 | *Deferred to a later release (technical review T-R52).* If the minimum time in the office (FR-1.4) is above 0, the day counts only if the device punches span at least that long. This is approximate: when the employee punched in on the web first, only the last device punch is kept (see Q6). | S |
| FR-4.4 | **Late device data.** The device can download punches hours late, and punches after 22:00 or at weekends reach OrangeHRM the next weekday. So a day is **provisional** until the nightly run *N* work days later (the settling period, default 2). Every night the job re-evaluates every provisional day. Reminders and violations use final days only. | M |
| FR-4.5 | WFO HR can **correct** a day for an employee when the device was down or a tap was missed. They mark it "In office (manual)" or "Not in office (manual)" and must give a reason. Corrections override device data for WFO only. They don't create or change attendance records. They are kept in the history. | M |
| FR-4.6 | Punches from other sources (web, app, Teams bot, API, unknown) are **not** presence. On the daily report, a missed day with only such punches is labelled "web/bot punch only", to prompt HR to check and correct it. | M |
| FR-4.7 | Punch notes don't affect presence: the source is recorded with each punch. To change a day's presence, HR uses a correction (FR-4.5). | M |

### 6.5 Compliance evaluation

| ID | Requirement | Priority |
|---|---|---|
| FR-5.1 | Each expected day ends up as one of: <br>• **Attended:** present, or corrected to in office; <br>• **Excused:** holiday, leave (FR-5.8), approved home-town period, or an exception approved as waived; <br>• **Missed, make-up pending:** not present, not excused, make-up window still open; <br>• **Made up:** missed, then a make-up day inside the window; <br>• **Violation:** missed, and the window closed without a make-up day; <br>• **Not evaluated:** the window was cut short by termination, or the module being off past the window's end. | M |
| FR-5.2 | **Make-up matching** (fixed-weekdays and block policies): <br>1. A make-up day is a present work day that isn't an expected day for the employee. <br>2. A day named as the make-up date in an approved exception is reserved for that miss. <br>3. The remaining make-up days, in date order, each go to the open miss whose window **ends soonest** (normally the oldest miss). This never causes a violation that a different matching would avoid. <br>4. Each make-up day cancels at most one miss. <br>5. A make-up day comes after the missed day. Days before it count only when the setting "allow a make-up day before the missed day" is on (default off), and then only for an exception approved in advance. | M |
| FR-5.3 | **Block days** can be made up like scheduled days, but only inside the same quarter (Q19). | M |
| FR-5.4 | **The make-up window** is extended by one **work day** for each work day inside it that is excused (home-town period, full-day leave, mandatory holiday, client posting), repeating until no new excused days fall in the extension (Q35). An open miss keeps the rules of the day it was missed; a later policy change doesn't affect it. Extra office days after a policy change still count as make-up days. | M |
| FR-5.5 | Missing an expected day **without** an approved exception is still a miss that can be made up. It is also flagged **"Missed without approval"** (F1). See Q4. | M |
| FR-5.6 | **Flexible count.** For each period: <br>• required = policy days, pro-rated for excused days and partial periods (Q5c); <br>• achieved = office days in the period. <br>The period is a violation if achieved < required when it ends. While it's running, it shows "on track" or "behind". An extra office day after a change from a fixed-weekdays policy can both count here and make up an older fixed-weekdays miss. | M |
| FR-5.7 | **Block.** A period is compliant when every planned block day is attended, made up or excused. Leave inside a block is excused and needn't be made up (Q9c). It's a violation if the period ends with approved blocks covering fewer than *N* days, or with block days missed and not made up. Progress shows as *x* of *N*. | M |
| FR-5.8 | **Leave and holidays** (the owner's rule: as good as coming in). <br>• Full-day leave in status Scheduled or Taken excuses the day, of any leave type. <br>• A mandatory holiday at the employee's location excuses the day. <br>• An optional holiday excuses the day only if the employee took it (as "Optional Holiday" leave, which the first rule covers). <br>• Pending leave shows the day as "Excused (leave pending)" until it's decided. Rejected or cancelled leave doesn't excuse. <br>• Half-day leave and half-day holidays follow the setting in FR-1.4 (default: not excused, can be made up). | M |
| FR-5.9 | **The nightly job** runs at 23:30 Asia/Kolkata, after the last device sync. It: <br>• evaluates the day; <br>• re-evaluates every provisional day, every open make-up window, every open period, and any day whose leave, holiday, correction, exception or home-town period changed. <br>Admin can also re-run the evaluation for a date range. | M |
| FR-5.10 | **Employment.** Evaluation starts on the later of the joining date and the go-live date, and stops on the termination date. A miss whose window is cut by termination is "Not evaluated". The module records the termination and re-activation dates itself, because OrangeHRM forgets the termination when an employee is re-activated. It never evaluates the gap. A first or last partial period is pro-rated (Q5c). | M |
| FR-5.11 | **Snapshot.** Each stored daily result keeps the employee's location, sub-unit and job title on that day. Reports filter on these, so a later move doesn't rewrite the past (Q25). | M |

### 6.6 Daily report

| ID | Requirement | Priority |
|---|---|---|
| FR-6.1 | WFO HR and viewers can open a **daily report** for any date (default: today, marked provisional). | M |
| FR-6.2 | It lists every employee expected in the office that day: scheduled days, block days and named make-up dates. For each it shows: <br>• employee, Employee Id, location, sub-unit, policy; <br>• why they're expected: Scheduled, Block day *x*/*N*, or Make-up; <br>• status: Attended, Attended (manual), Not yet, Excused with the reason, Missed, Missed – web/bot punch only; <br>• device punch-in and punch-out; days started on the web are labelled. | M |
| FR-6.3 | A second tab lists employees **present but not expected** (possible make-up days). | S |
| FR-6.4 | Filters: location, sub-unit, job title, policy, status. Totals at the top: expected, attended, excused, missed. | M |
| FR-6.5 | Export to CSV. | M |
| FR-6.6 | Supervisors see the same report limited to their subordinates, if Q2 is yes. | S |

### 6.7 Exceptions

| ID | Requirement | Priority |
|---|---|---|
| FR-7.1 | An employee can apply for an **exception** for an expected day (scheduled or block day). It holds: <br>• date; <br>• reason category: Personal, Illness, Official duty (client visit, travel, training) or Other (Q23); <br>• reason text, required, up to 1,000 characters; <br>• optional make-up date; <br>• optional attachment. | M |
| FR-7.2 | The make-up date must be a work day after the exception date (or before it, if the setting allows), not an expected day, inside the make-up window, and not a leave day or holiday. A date can be named in only one active exception. | M |
| FR-7.3 | Employees can apply in advance, or up to *X* days after the date (FR-1.4, default 7). There can be one active application per date. Exempt employees can't apply. | M |
| FR-7.4 | Statuses: **Pending**, **Approved – make up**, **Approved – waived**, **Rejected**, **Cancelled**. Only WFO HR approves or rejects (Q31). A comment is optional, but required to reject. The employee can cancel while it's pending. WFO HR can cancel an approved one. | M |
| FR-7.5 | **Approved – make up:** the day is a miss that must be made up, without the "Missed without approval" flag. <br>**Approved – waived:** the day is excused and needs no make-up, e.g. official duty. Illness is covered by leave. *Waiving isn't in the original brief and is still open (Q18).* | M |
| FR-7.6 | WFO HR can change the make-up date when approving. | S |
| FR-7.7 | WFO HR can raise an exception **on behalf of** an employee. | S |
| FR-7.8 | **Cancelling an approved exception** turns the day back into a plain miss: flagged F1, with its window still running from the missed day. A named make-up date is released. | M |
| FR-7.9 | If a named make-up date later becomes a holiday or leave day, the miss falls back to any make-up day in the window. | M |
| FR-7.10 | Employees see their applications and their status on My WFO. WFO HR and viewers have a list of all applications, filtered by type, status, date and location, with pending ones first. | M |
| FR-7.11 | An exception covers one day. Longer absences use leave or a home-town period. | M |

### 6.8 Extended work from home town

| ID | Requirement | Priority |
|---|---|---|
| FR-8.0 | **Low visibility.** The home-town application has no menu entry, no button and no dashboard tile. It's reached from a small "Other requests" link at the bottom of My WFO. A setting can remove the link, so only WFO HR can raise one on an employee's behalf. | M |
| FR-8.1 | An employee can apply to **work from their home town** for a date range. The application holds: <br>• from and to dates; <br>• home town (text); <br>• justification: **long text, up to 5,000 characters**; <br>• **optional documents** (medical reports etc.), up to 5 files. | M |
| FR-8.2 | **Documents** are PDF, JPG or PNG, within the size limit in FR-1.4. Only the applicant, WFO HR and WFO viewers can view or download them. Supervisors and other Admins can't. Every view and download is logged (who and when). Documents are kept after the decision and are removed when the employee record is purged. | M |
| FR-8.3 | Statuses: Pending, Approved, Rejected, Cancelled. Only WFO HR decides. A comment is optional, but required to reject. HR can shorten the period when approving. | M |
| FR-8.4 | During an approved period, all expected days are excused. For flexible and block policies, the period's requirement is pro-rated (Q5c). | M |
| FR-8.5 | **Overlaps.** <br>• A new application can't overlap another active one. <br>• An exception can't be submitted for a day inside an approved period. <br>• When a period is approved, pending and approved exceptions inside it are cancelled automatically, and the employee is told. Named make-up dates inside it are released. <br>• A period that overlaps a planned block makes HR re-plan the block. <br>• Whether employees on the Remote policy can apply at all is Q21. | M |
| FR-8.6 | The employee can cancel a pending application, or an approved one before it starts. WFO HR can end an approved period early. Expected days from the day after the new end date are required again, and block and flexible requirements are recalculated. | S |
| FR-8.7 | When approving a period longer than the warning length (FR-1.4), HR sees a warning. | C |

### 6.9 Compliance report

| ID | Requirement | Priority |
|---|---|---|
| FR-9.1 | WFO HR and viewers can run a **compliance report** for any date range. | M |
| FR-9.2 | Filters: location, sub-unit, job title (all as on the day, FR-5.11), policy, employment status, employee, include past employees (yes/no), and **"Only with violations"**. | M |
| FR-9.3 | One row per employee, with: <br>• policy; <br>• required; <br>• attended; <br>• excused; <br>• made up; <br>• open (make-up pending); <br>• violations; <br>• "Missed without approval" count; <br>• compliance %. | M |
| FR-9.4 | **Counting.** <br>• *Fixed weekdays:* required = expected days in the range, minus excused days. <br>• *Flexible and block:* required = the pro-rated requirement of each period that ends inside the range. <br>• A period that ends after the range shows "in progress", not a violation. <br>• Compliance % = min(100, (attended + made up) ÷ required). It shows "–" when required is 0. | M |
| FR-9.5 | Drill down to an employee's day-by-day detail for the range, with corrections and applications. | M |
| FR-9.6 | Export to CSV, as a summary and as day-by-day detail. | M |
| FR-9.7 | Employees see their own summary for the current and previous periods on My WFO. | M |

### 6.10 Notifications

| ID | Requirement | Priority |
|---|---|---|
| FR-10.1 | An email to WFO HR when an exception, home-town application or block plan is submitted. | M |
| FR-10.2 | An email to the employee when HR approves, rejects or cancels their application, or when an application is cancelled automatically (FR-8.5). | M |
| FR-10.3 | An email to the employee when a final miss has 3 days left in its window and isn't made up. | S |
| FR-10.4 | A weekly digest to WFO HR: pending applications, open make-ups, last week's violations. | C |
| FR-10.5 | Emails queued by the nightly job are sent by the job itself. They don't wait for someone to open a page. | M |
| FR-10.6 | Teams notifications come later, through hr-automation. | — |
| FR-10.7 | **Daily compliance email** to WFO HR users only, twice on each weekday (Mon–Fri): at 12:30 and at 20:00 (Asia/Kolkata). It lists the employees expected in the office that day who are not in, with the same filters as the Daily Report's "Expected, not in" list, so it leaves out anyone on leave, on a holiday, on an approved exception or otherwise excused. Requested 2026-12-18; planned, not built yet. Open points for its plan: whether a weekday holiday for everyone sends nothing; how pending exceptions and half-day leave show; whether the 20:00 email lists only those still not in; whether the module's go-live date and a skipped run (server down) matter. | S |

### 6.11 History and data

| ID | Requirement | Priority |
|---|---|---|
| FR-11.1 | Every change to settings, policies, assignments, schedules, blocks, corrections and applications is kept as a history row (who, when, old and new value). It's shown on the record's page. | M |
| FR-11.2 | Evaluated daily results are stored, so reports on past periods are fast and stable. A re-run replaces them. | M |
| FR-11.3 | Purging an employee (Maintenance) removes their WFO data, documents included. WFO data is included when an employee's data is exported (Maintenance > Access Records). | M |

## 7. Non-functional requirements

| ID | Requirement |
|---|---|
| NFR-1 | Same stack and conventions as the rest of OrangeHRM. The module name is `wfo`, and every page and API path starts with `/wfo` or `/api/v2/wfo`, so the module switch can block them. Admin's module list needs a small change outside the plugin. |
| NFR-2 | On the production server, a compliance report for 150 employees over a quarter loads fully in under 3 s. The nightly job for all employees finishes in under 1 minute. |
| NFR-3 | Permissions are data-driven (OrangeHRM data groups) and can be changed by a migration without code changes. OrangeHRM Starter has no screen for editing roles. |
| NFR-4 | Employees see only their own data. Documents are served only to their owner, WFO HR and WFO viewers. |
| NFR-5 | Turning the module off and on loses no data. |
| NFR-6 | All dates and times are Asia/Kolkata, the device sync's time zone. |
| NFR-7 | Uses the standard OrangeHRM components and is usable at 375 px width. |
| NFR-8 | Unit and API tests cover every scenario in section 9. |
| NFR-9 | Production runs `php bin/console orangehrm:run-schedule` every minute from cron. This must be set up before go-live. |
| NFR-10 | Documents are stored the same way as Claim attachments, and their size limit stays below the database's packet limit. |

## 8. Business rules summary

1. Only eSSL device punches count as presence. A device note on the punch-in or the punch-out
   counts. HR corrections override.
2. A mandatory holiday at the employee's location, or full-day leave (Scheduled or Taken, any type,
   Optional Holiday included), is as good as coming in. No make-up.
3. An approved home-town period excuses everything inside it.
4. A missed expected day must be made up within the make-up window, otherwise it's a violation. An
   approved exception removes only the "without approval" flag, unless HR waives the day.
5. One policy per employee per date. Changes start on the first day of a period.
6. A day becomes final after the settling period. Only final days produce violations and reminders.
7. Nothing before the go-live date, outside employment, or while the module is off is evaluated.

## 9. Scenarios (acceptance examples)

These assume the Standard policy (Weekly, Fixed weekdays, 2), a Tue + Thu schedule, a make-up
window of 2 weeks after the week of the miss, and dates in January 2027 (Mondays: 4, 11, 18 and 25 Jan).

| # | Situation | Expected result |
|---|---|---|
| S1 | Present Tue 5 and Thu 7 | Both Attended. Week compliant |
| S2 | Missed Tue 5 with no application; present Mon 11 | Tue 5: Made up (Mon 11), flag F1. Window ran until Sun 24 Jan |
| S3 | Exception for Tue 5 with make-up Fri 8, approved; present Fri 8 | Tue 5: Made up. No flag |
| S4 | Exception approved as make-up, never made up | Tue 5: Violation once the window (24 Jan) closes and is final |
| S5 | Exception approved as waived (illness) | Tue 5: Excused |
| S6 | Tue 5 is a mandatory holiday at the employee's location | Excused, no make-up |
| S7 | Leave on Thu 7, status Scheduled | Excused, counts as done |
| S7a | Tue 5 is an optional holiday; the employee took Optional Holiday leave | Excused |
| S7b | Tue 5 is an optional holiday; the employee didn't take it and didn't come in | Missed, can be made up |
| S8 | Half-day leave on Thu 7, not present | Missed, can be made up (default setting) |
| S9 | Approved home-town period 4–22 Jan | Every expected day in it Excused |
| S10 | Forgot to tap on Tue 5, HR corrects to In office (manual) | Attended (manual) |
| S11 | Remote policy, approved blocks 11–15 Jan and 8–12 Mar (10 work days), present 9 of them, leave 1 day | Quarter compliant (leave excused) |
| S12 | Remote policy, quarter ends with approved blocks covering only 5 days | Violation (V4) |
| S12a | Remote employee plans one 3-day block (minimum 5) | Plan refused at submission |
| S13 | Monthly 7 flexible policy, 6 office days in the month, no holidays | Violation (6 of 7) |
| S14 | Joined Wed 6 Jan, schedule Tue + Thu | First week: only Thu 7 required |
| S15 | Module off 11–17 Jan; miss on Tue 5 still open | 11–17 Jan not evaluated; Tue 5's window extended by 7 days to 31 Jan |
| S16 | **Matching order.** Missed Tue 5 with no application; missed Thu 7 with an approved exception naming Fri 8; present Fri 8 and Mon 11 | Fri 8 → Thu 7 (reserved). Mon 11 → Tue 5 |
| S16a | **Soonest window first.** Missed Tue 5 (named Fri 8, not attended; window to 24 Jan) and Tue 12 (no named date; window to 31 Jan); present Mon 18 and Mon 25 | Mon 18 → Tue 5, Mon 25 → Tue 12. Both made up |
| S17 | **Block make-up.** Remote policy, block day Wed 13 Jan missed; present Mon 25 Jan | Wed 13: Made up (same quarter) |
| S18 | **Policy change.** Moved from Standard to Managers from Mon 18 Jan | Week of 11 Jan: 2 required; from 18 Jan: 3 required. An open miss from 12 Jan keeps Standard's rules |
| S19 | **Late data.** Thu 7 punches download on Sat 9 | Thu 7 stays provisional until the nightly run on Mon 11, then Attended. No reminder in between |
| S20 | **Exception cancelled.** Approved exception for Tue 5 cancelled by HR on Wed 6 | Tue 5: Missed, flag F1, window still ends 24 Jan |
| S21 | **Home-town period over an open window.** Missed Tue 5; home-town period 11–15 Jan approved | Tue 5's window extended by 5 work days |
| S22 | **Web first.** Punched in on the bot at 09:00, device taps 10:30 and 18:00 | Present (device note on the punch-out) |
| S23 | **Make-up in advance.** Exception for Thu 7 names Mon 4 as make-up (setting off) | Refused at submission: the make-up date must be after Thu 7 |
| S24 | **Client posting.** HR marks a posting from Mon 11 Jan, open-ended; Tue 5 was missed and open | 11 Jan onwards: no expected days. Tue 5's window is extended by the posting days |
| S25 | **Late block plan.** Remote employee tries to submit a Q1 plan on 18 Jan (deadline 14 Jan) | Refused; HR can still enter it |

## 10. Violations and flags

| Code | Violation | Applies to |
|---|---|---|
| V1 | Expected day missed and not made up in the window | Fixed weekdays, Block |
| V3 | Required days not met in the period | Flexible count |
| V4 | Approved blocks cover fewer than *N* days by the end of the period | Block |

| Code | Flag (not a violation) | Applies to |
|---|---|---|
| F1 | Expected day missed without an approved exception, whether or not it was made up | Fixed weekdays, Block |

"Non-compliance" in reports means any violation (Q28). Flags are shown alongside, so HR can see who
skips the application process.

## 11. Dependencies and assumptions

- Device numbers on the eSSL device match OrangeHRM Employee Ids. This is being fixed as part of
  phase 1.
- The device sync runs every 15 minutes, 08:00 to 22:00, on weekdays.
- Every employee in scope has a location on their Job Details. Employees without one get org-wide
  holidays and appear on Needs setup.
- The cron entry in NFR-9 exists in production.
- WFO HR and viewers are recognised from the WFO settings (sub-unit, job title, named user), whatever their OrangeHRM role. Many are ESS users.

## 12. Changes from v1

The review (`2026-12-12-wfo-requirements-review.md`) raised 50 findings. All are resolved in the
text or turned into questions:

- **Blockers.**
  - R-6, make-up order: FR-5.2.
  - R-7, block make-up: FR-5.3 and Q19.
  - R-18, changes in the middle of a period: FR-2.8 and Q24.
- **Presence.**
  - R-20, late data: FR-4.4.
  - R-21, early arrivals: FR-4.2 and Q20.
  - R-22, web punch first: FR-4.1.
  - R-33, label web/bot punches: FR-4.6.
  - R-46 and R-47, approximate punch times and minimum time: FR-4.3 and FR-6.2.
- **Evaluation rules.**
  - R-8, settings versioned: FR-1.5.
  - R-9, the % formula: FR-9.4.
  - R-12, module off: FR-1.6.
  - R-14, cancellation: FR-7.8 and FR-8.6.
  - R-23, leave statuses: FR-5.8.
  - R-24 and R-25, make-up window: FR-5.4 and FR-7.9.
  - R-26, overlaps: FR-8.5.
  - R-27, snapshot: FR-5.11.
  - R-28, rehire: FR-5.10.
- **Feasibility.**
  - R-39, the organisation's work week: section 2 and the glossary.
  - R-40, `/wfo` paths: NFR-1.
  - R-41, cron, time zone and module check: FR-1.3, FR-5.9 and NFR-9.
  - R-42, sending email: FR-10.5.
  - R-43, documents, purge and the download log: FR-8.2, FR-11.3 and NFR-10.
  - R-44, history: FR-11.1.
  - R-45, time zone: NFR-6.
- **Wording.**
  - R-10, device day.
  - R-11, the Remote policy was renamed.
  - R-13, upload rows.
  - R-15, scenario dates.
  - R-16 and R-17, flags and Exempt.
  - R-48 and R-49, the glossary and NFRs.
  - R-50, new scenarios S16–S23.
- **Scope.**
  - R-1, waiving: FR-7.5 and Q18.
  - R-3, block content: Q9.
  - R-4, upload columns: FR-3.4.
  - R-19 and R-31 to R-32, Needs setup: FR-2.10.
  - R-29, half-day holidays: FR-5.8.
  - R-30, one-day exceptions: FR-7.11.
  - R-34 to R-38, questions: section 13.
- **Left for the owner.** R-5: confirm the S and C items in section 6 are wanted. If not, they move to
  a later release.

## 13. Questions

### Answered by the owner (2026-12-12)

| # | Question | Answer | Where |
|---|---|---|---|
| Q1 | Who approves and sees medical documents? | All HR users, named Admins, DMs and CXOs | Section 4, FR-1.4 |
| Q7 | What does "within the next two weeks" mean? | Until the end of the second week after the week of the miss | Glossary, FR-1.4 |
| Q9 | Remote arrangement: one block or several? Which quarters? Must leave in a block be made up? | Several blocks allowed. Calendar quarters. Leave isn't made up | FR-2.2, FR-3.6, FR-5.7 |
| Q10 | Who plans a Remote employee's blocks? | The employee, approved by HR | FR-3.6 |
| Q18 (part) | Leave and holidays on a WFO day | Leave counts as done. A mandatory holiday counts. An optional holiday counts only if the employee took it | FR-5.8 |
| Q20 | Move the device day start to 05:00? | No, 08:00 is fine; nobody arrives earlier | FR-4.2 |
| Q22 | Make up a day in advance? | Not for now; a setting, default off | FR-1.4, FR-5.2 |
| — | Home-town requests | Keep them low-visibility, so people aren't tempted | FR-8.0 |
| Q18 (part) | Employees posted at a client location | Exempt for the posting. Only HR marks a posting, and the upload template has a column for it | FR-2.11, FR-3.4 |
| — | Upload | HR only, not OrangeHRM Admins | FR-3.4 |
| Q29 | Shortest block | 5 work days | FR-1.4 |
| Q30 | Block plan timing | Submit the quarter's plan within the first 14 days of the quarter | FR-3.6 |
| Q31 | Who approves? | HR only. DMs, CXOs and named Admins only view | Section 4 |
| Q32 | How are HR, DMs and CXOs recognised? | HR by sub-unit; DMs and CXOs by job title; plus named users | FR-1.4 |

### Still open (none block the technical spec)

| # | Question | Proposed default |
|---|---|---|
| Q18 | Apart from leave and holidays, may HR **waive** a missed day with no make-up for a **one-off** client visit or official trip (not a posting)? Postings are covered by FR-2.11 | Yes, category "Official duty", approved as waived |
| Q33 | Admins maintain the WFO HR and viewer lists in settings, so an Admin could add themselves. Is a history entry plus an email to HR on every change enough of a safeguard, or should only existing WFO HR be able to change the HR list? | Only existing WFO HR can change the WFO HR list; Admin sets the first HR user at go-live |
| Q34 | Are individual schedule edits, policy assignments and presence corrections also HR-only (like the upload), so an Admin can't bypass the rule one employee at a time? | Yes, HR-only |
| Q35 | Should a mandatory holiday inside a make-up window also extend the window, like leave and home-town days? | Yes (FR-5.4) |
| Q2 | Should supervisors see their team's schedules and compliance? | Yes, read-only, their subordinates only, no documents |
| Q3 | Who are "PMs and above": which job titles? When someone is promoted, should their policy change automatically? | A default policy per job title. A promotion lists the person on Needs setup; HR changes it from the next week |
| Q4 | If two people both make up a missed day, should the one who didn't apply for an exception count worse? | No. Both are compliant; the one without an application gets flag F1 |
| Q5 | (a) If a holiday falls on a scheduled day, must the employee come in another day that week? <br>(b) Does half-day leave or a half-day holiday excuse the day? <br>(c) How are partial periods counted? | (a) No. <br>(b) No; the day can be made up. <br>(c) Pro rata, rounded down |
| Q6 | Is any device tap "in the office", or is there a minimum time? | Any device tap. Configurable |
| Q8 | .xlsx and .csv for the upload? | Both, through the PhpSpreadsheet library |
| Q11 | Can a Remote employee apply for an exception for a block day? | Yes |
| Q12 | Same weekdays every week? | Yes |
| Q13 | Email the daily report to HR automatically? | No, on demand |
| Q14 | When does WFO go live? Evaluate device data from before go-live? | The first Monday after release. No history |
| Q15 | Any locations or employment statuses out of scope? | None automatically; HR assigns Exempt |
| Q16 | Should employees see who else is in the office? | No |
| Q17 | How long are home-town documents kept? | Until the employee is purged |
| Q19 | Can a missed block day be made up by another office day? | Yes, within the window and the same quarter |
| Q21 | Can Remote employees apply for a home-town period? | No; they plan their blocks around it. Applications from employees on a block policy are refused |
| Q23 | How is official duty away from the office recorded? | An exception with category "Official duty" (see Q18) |
| Q24 | Changes start only on the first day of a period? | Yes |
| Q25 | Group reports by location at the time, or the current location? | At the time |
| Q26 | Email employees the day after a miss? | No; the 3-days-left reminder is enough |
| Q27 | One work week for the whole organisation? | Yes |
| Q28 | What makes someone non-compliant: any violation, or below a percentage? | Any violation |
