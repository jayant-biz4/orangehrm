# WFO home-town periods: design

Date: 2026-12-28. Branch `feat/wfo-hometown` (from `main` at v5.9.1-biz4.15).
Requirements: `docs/superpowers/specs/2026-12-12-wfo-requirements.md`, FR-8.0 to FR-8.7, FR-10.1/10.2.
Mockups: `.superpowers/brainstorm/31410-1798479499/content/hometown-screens.html` in the wfo-named-rule worktree (not committed).

## Why

Some employees are allowed to work from their home town for a period (illness in the family, legacy arrangements).
Today they email HR, and nothing in OrangeHRM records it, so WFO would flag their office days as missed.
The owner wants:

- **HR to be the only decision maker.** No PM approval step. Employees can influence PMs; HR consults managers
  but its decision is final and nobody can say "my PM already approved".
- **Low visibility**, so people aren't tempted to ask (FR-8.0).
- Managers can see what is going on in their area, read-only.

## Goals

1. An employee applies for a home-town period from a small "Other requests" link on My WFO.
2. WFO HR approves (optionally with shorter dates) or rejects (comment required). No other approver.
3. WFO HR can record a period directly for email cases; it is approved immediately.
4. During an approved period, the employee's expected office days are excused, reason "home town".
5. Read-only visibility: WFO HR and WFO Viewers (DMs, CXOs) see all requests; a supervisor sees requests of
   their **direct** reportees only.

## Non-goals

- No PM/supervisor approval step, and no "recommend" action for managers.
- No project-based visibility. OrangeHRM stores no project membership (checked on production: 52 projects,
  only project admins linked, timesheets unused). When project sync exists, supervisor visibility can switch to
  "members of my projects"; only the visibility query changes.
- No transitive (chain) supervisor visibility: a supervisor's own manager must not see the team through them.
- No pro-rating for FLEX or BLOCK policies (FR-8.4 second half, FR-8.5 block re-plan). Only FIXED weekly
  policies are evaluated today; FLEX/BLOCK periods are stored and shown but have no evaluation effect.
- No weekly HR digest (FR-10.4).

## Anti-goals

- A manager's view must never show the approve/reject controls or allow editing.
- A pending request must never excuse days. Only approved periods do.
- HR must not be able to decide their own request.

## Approaches considered

1. **New entity for date-range requests (chosen).** `WfoHometownRequest`, its own service, API and tab.
   Clean statuses and date-range rules; evaluation reads approved periods like client postings.
2. Reuse `WfoException` with a new category and a date range. Exceptions are single-day with make-up dates;
   bending them into ranges would complicate every exception rule and report. Rejected.
3. Treat it as a client-posting-like record HR enters only. Loses the employee application and decision flow
   the owner asked for. Rejected.

## Roles and visibility

| Who | Sees | Can do |
|-----|------|--------|
| Employee | own requests | apply (when setting is `link`), cancel pending, cancel approved before it starts, add/remove documents while pending |
| WFO HR | all | approve, reject, record period (approved at once), end an approved period early, cancel any |
| WFO Viewer (DMs, CXOs, named) | all | read only |
| Supervisor | requests of employees who report **directly** to them in PIM Report-to (any reporting method) | read only |

- A user who is both Viewer and supervisor sees all.
- HR cannot approve, reject, end or cancel their own request (same rule as exceptions, `assertNotOwnRecord`).
- **Documents**: the applicant, WFO HR and WFO Viewers can open them; every view/download is logged
  (`WfoAttachmentAccess`, as for exceptions). Supervisors see the file names only, not the content (FR-8.2).
- Supervisors reach the list from **WFO > Requests**, which then shows only the "Home town" tab for them.
  Supervisor-only users have no access to the Exceptions tab.

## Data

New table `ohrm_wfo_hometown_request`, created by `orangehrm:wfo:schema` (SchemaUpdate step):

| Column | Notes |
|--------|-------|
| id | PK |
| emp_number | FK employee |
| requested_from, requested_to | dates as applied (kept for history) |
| from_date, to_date | dates in force; equal to requested until HR shortens or ends early |
| home_town | varchar(100), required |
| reason | text, required, max 5000 characters |
| status | PENDING, APPROVED, REJECTED, CANCELLED |
| source | EMPLOYEE or HR |
| consulted | JSON array of emp numbers, nullable (managers HR consulted) |
| decision_comment | text, nullable; required for REJECTED |
| created_by, decided_by, cancelled_by | user ids, nullable |
| created_at, decided_at, cancelled_at | datetimes |

Documents: `ohrm_wfo_attachment` with owner_type `HOMETOWN` (constant already exists), up to 5 files, PDF/JPG/PNG,
size limit from settings, same storage as exception attachments. Removed when the employee is purged, with the
request rows.

Every create, decision, cancel and end-early writes a `WfoHistory` row (old/new snapshot).

## Rules

- `from_date <= to_date`. Employee may back-date by at most the exception back-date setting (default 7 days);
  HR may enter any dates on or after the WFO go-live date.
- **One active period:** a new request can't overlap another PENDING or APPROVED request of the same employee
  (FR-8.5). Shortening or ending early frees the released days.
- Applying is refused when `wfo.hometown_visibility` is `approvers_only` (employee API); HR can always record.
- **Approve** (HR): may set a shorter range inside the requested one (from ≥ requested_from, to ≤ requested_to,
  from ≤ to). Optional consulted list and comment. In the same transaction, under the employee lock:
  - PENDING and APPROVED exceptions dated inside the period are cancelled, with a system reason
    ("Covered by home-town period"), and history;
  - make-up dates inside the period named by exceptions outside it are cleared ("released"), with history;
  - the employee's days from `from_date` are re-evaluated (as postings do after save).
- **Reject** (HR): comment required.
- **Exceptions** can't be submitted (by anyone) for a date inside an APPROVED period. A make-up date inside one
  is refused too.
- **End early** (HR, approved only): new end date ≥ from_date − 1 and < to_date. If it is before from_date the
  request becomes CANCELLED. Days after the new end are re-evaluated and required again.
- **Cancel**: employee — PENDING any time, APPROVED only before from_date. HR — any status except REJECTED/CANCELLED.
  Cancelling an approved period re-evaluates from its from_date. Cancelled exceptions are not restored.
- **BLOCK policy** (Q21): an employee whose policy on any day of the range is BLOCK can't apply, and HR can't
  record a period for them (422). FLEX periods are accepted but have no evaluation effect yet.
- **Released make-up date** (my call): the exception stays APPROVED_MAKEUP with no named date, so any extra
  office day inside its window can still make up the miss. History row written; the employee's approval email
  lists the released dates with the cancelled exceptions.
- **Warning** (FR-8.7): the decision dialog shows a warning when the approved range is longer than
  `wfo.hometown_warn_days` calendar days (default 30). It doesn't block.
- Recording by HR: same validations; status APPROVED immediately, decided_by = HR user, same side effects.

## Evaluation

`WfoInputLoader` loads APPROVED periods per employee (from_date..to_date) into `EmployeeInputs`. In
`WfoEngine`, an expected office day inside an approved period becomes `STATUS_EXCUSED` with
`REASON_HOMETOWN`, after holiday/leave checks (holiday and leave keep their own reason). A day attended in the
office during a period still counts as attended.

- **Future days** (my call): an expected day inside an approved period shows as excused (home town) even
  before it has passed, not `NOT_YET`, so My WFO doesn't list it as an upcoming office day and running weeks
  don't count it as required. The check therefore runs before the `NOT_YET` branch.
- **Make-up windows** (FR-5.4, scenario S21): each excused home-town work day inside (miss, window end]
  extends an open make-up window by one work day, like holidays and full-day leave.
  `MakeUpMatcher::windowEnd()` needs this change and its own tests.
- **Office days inside a period** (my call): an unscheduled office day during a period is still EXTRA and can
  make up an earlier miss. The person did come in. My WFO, Daily report and Compliance report show the reason
"Excused (home town)".

## Emails (FR-10.1, FR-10.2)

Via `WfoMailer`, same pattern as exceptions:
- to WFO HR when an employee applies;
- to the employee when HR approves, rejects, ends early or cancels, and when HR records a period for them;
- to the employee when their exceptions are cancelled by an approval (one email listing the dates).

## Screens (see mockups)

1. **My WFO**: "Other requests" link at the bottom (only when the setting is `link`) opens the apply form
   (from, to, home town, reason, documents). The form warns about exceptions in the range that approval would
   cancel. Below the summary, "My home-town requests" lists the employee's requests with View/Cancel.
2. **WFO > Requests**: tabs "Exceptions" and "Home town". Home town tab: filters status, employee, from, to,
   location; list with employee, from, to, work days, home town, status, View. "Record period" button for HR.
3. **View / decide dialog**: details, documents, and for HR on a pending request: approve from/to, consulted
   (employee autocomplete, multiple), comment, warning and side-effect summary, Approve/Reject. Approved:
   End early, Cancel. Viewers and supervisors get the same dialog without actions.
4. **Record period** (HR): employee, from, to, home town, reason, consulted, documents; "Save as approved".

## Left to the builder

- Endpoint shapes and names (follow `WfoExceptionAPI` / `WfoMyExceptionAPI` and the attachment APIs).
- How the Requests screen and menu item are granted to supervisors (e.g. the core Supervisor role plus a
  direct-reportee check in the API; the core role's chain visibility must not leak through).
- Lang strings (values unique across groups, see `LangStringHelper`).
- Whether the side-effect summary comes from a preview endpoint or from the decision dialog's own query.

## Addendum 2026-12-29: send back, PM/DM comments, manager emails

Asked by the user after trying the first build on the test server.

### Send back for more information (user decisions)

- New status `INFO_REQUESTED`, shown as "Needs information". It is active: it blocks overlapping requests like
  `PENDING`, never excuses days.
- WFO HR can **send back** a `PENDING` request with a note (required, max 1000). HR never on their own request.
- The applicant can then change dates, home town, reason and documents, and must write a reply (required, max
  1000) to **resubmit**: status goes back to `PENDING`, `requested_from/to` and `from/to` take the new dates. The
  apply rules run again (overlap excluding itself, block policy, back-dating, visibility setting).
- While `INFO_REQUESTED`: the applicant can cancel it and add/remove documents; HR can reject or cancel it. HR
  can't approve it until it's resubmitted (builder's call: approval decides on what the applicant last sent).
- Any number of rounds. **Full thread**: every HR note and applicant reply is kept, in order, with author and
  time, and shown to everyone who can see the request (applicant included). Purged with the request; included in
  the GDPR access export.

### PM/DM comments (user decision)

- The name picker is relabelled "PM and/or DM consulted".
- New free-text "Comments from PM and/or DM" (optional, max 2000), entered by HR when approving, rejecting,
  sending back or recording. Like the names, hidden from the applicant on /my; HR, Viewers and supervisors see it.

### Emails (user decisions)

| Event | To |
|---|---|
| Employee applies | WFO HR; managers |
| HR sends back | Employee (with the note) |
| Employee resubmits | WFO HR (with the reply) |
| HR records a period | Employee; managers |
| HR approves / rejects / ends early / cancels | Employee; managers |
| Employee cancels | WFO HR; managers |

**Managers** of an employee = their direct supervisors (Report-to) plus their **DM**: walking up Report-to
from the employee level by level (supervisor, supervisor's supervisor, …), the first level that contains a WFO
Viewer gives the DM(s), whether or not they have a work email (one without email gets nothing; the walk does not
go further). Not WFO Viewers in general. Each person once; never the performer or the employee; terminated
employees and those without a work email get nothing; cycle-safe. No managers mail for send-back/resubmit
rounds. A manager who is also WFO HR gets only the HR mail for the same event.
