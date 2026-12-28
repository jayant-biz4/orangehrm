# Leave balance drift: cause, hr-automation leave jobs, and where they should live

Status: 2026-12-02. Read-only analysis of production (`orangehrm_59`), the daily backups from
25 Nov to 1 Dec, the hr-automation code (`/opt/hr-automation/app`, commit 99e61f4) and the Teams bot.
Nothing described here has been changed in production.

## 1. The problem in one paragraph

OrangeHRM keeps **two** records of how much leave an employee has used, and hr-automation updates them
differently:

1. **Linked leave.** Each leave day OrangeHRM books is linked to the entitlement it consumes
   (`ohrm_leave_leave_entitlement`). The **OrangeHRM leave screens and reports** compute the balance as
   *entitled − (pending + scheduled + taken)* from these links.
2. **The `days_used` column** on `ohrm_leave_entitlement`. OrangeHRM's **"can this person apply?"
   check** (FIFO strategy) and the **Teams bot** use *no_of_days − days_used*.

OrangeHRM keeps both in step. hr-automation writes leave and `days_used` directly in the database and
does not maintain the links. So the two numbers drift apart, and people see different balances on the
screen, in the bot, and in the apply check. Who is affected depends on whether they had attendance
deductions, timesheet deductions or reversals. That is why the issue looked random.

The location-holiday patch is **not** the cause. No location holidays exist, and the drift is the same
in the 3 backups before the 27 Nov deploy and the 4 after it.

### Size of the drift (2026 entitlements)

| Leave type | Entitlements | `days_used` = linked leave | `days_used` too low | `days_used` too high |
|---|---|---|---|---|
| Optional (2) | 124 | all | 0 | 0 |
| Casual (11) | 152 | all | 0 | 0 |
| Personal (1) | 154 | 36 | **17** (23 days in total) | **101** |

- **Too low (17):** the bot and the apply check show more balance than the person has. The worst case
  has 15.5 days used but `days_used` = 7.5, after 6 reversed attendance deductions. 6 entitlements have a
  *negative* `days_used`.
- **Too high (101):** these people had bot-inserted Personal leave, which has no links. The **OrangeHRM
  screen** shows more balance than the apply check allows. Employees see a balance, apply, and get
  "Leave Balance Exceeded". They report it as "balance not updated".
- 27 link rows still point at leave the bot later rejected. They don't change the screen balance; they
  are leftover data.

## 2. What writes leave balances, and how

| Writer | What it does | Effect on the two records |
|---|---|---|
| OrangeHRM apply / assign / approve / cancel | Books leave, links it, updates `days_used` | Consistent |
| hr-automation `process_leaves` (attendance deduction) | Inserts Taken Personal (or LWP) leave, `days_used += n` | `days_used` ✓, **no links** → screen overstates balance |
| hr-automation `process-redmine-leaves` (timesheet) | Inserts Taken leave of 0.25 day, `days_used += n` | Same as above |
| hr-automation `birthday_leave_apply` / `anniversary_leave_apply` | Inserts leave, `days_used += n` | Same as above |
| hr-automation `leave-reversal` | Marks leave rejected (−1), `days_used −= n` | Leaves the link behind; subtracts even when the original deduction was never added to that entitlement → **too low / negative** |
| hr-automation `lwop-leave` | Sets LWP `no_of_days = 300, days_used = 0` | Wipes real usage from `days_used` |
| hr-automation `merge-wellness-duplicates-2026` | Merges entitlements, recomputes `days_used` from links | Consistent (one-off) |

Every bot `UPDATE … days_used` selects the entitlement with `YEAR(from_date) = <year>`, not by the
period that contains the leave date. A leave on 1 January hits the wrong period. If two entitlements of
the same type exist that year (credit + top-up, or the wellness duplicates), **all** of them are updated,
so the deduction is counted twice.

## 3. hr-automation leave jobs: review

Times are server cron times. "Re-run safe" means running it twice gives the same result as running it
once.

| Job (cron) | Endpoint(s) | Purpose | Re-run safe | Problems |
|---|---|---|---|---|
| `monthly_leave_entitlement` (2nd, 07:30) | `/personal-leave`, `/wellness-leave` | Monthly Personal accrual (net of LWP days and advance-leave debt in `custom8`); Wellness accrual | **No**: adds every run | A retry or manual re-run doubles the month's accrual. `custom8` is reduced on each run, so a re-run also eats into the advance-leave debt. |
| `weekly_leave_entitlement` (Mon 07:00) | `/next-week-birthdays`, `/next-week-marriage-anniversary`, `/next-week-work-anniversary` | Credit 1 day (birthday, marriage) or 1/3/5 days (5/10/15 years of service) a week ahead | **No**: `insert_leave_entitlement` adds to an existing row | Re-run gives 2 days. 1 Jan birthdays/anniversaries are credited to the period that *starts* 2 Jan, so they can't be used on the day. Work anniversary: the year is taken from the week's end, so in the week spanning 31 Dec, December anniversaries go to next year's period and years of service are off by one. Marriage anniversary reads `emp_dri_lice_exp_date`: **must switch to `emp_marriage_anniversary` when the leave-policy patch deploys.** |
| `casual_leave` (2 Jan/Apr/Jul/Oct, 07:30) | `/casual-leave` | +2 Casual days a quarter | **No**: `no_of_days + 2` | A re-run in the same quarter gives 4. No quarter marker. |
| `annual_leave_entitlement` (2 Jan, 07:20) | `/get-previous-entitlements`, `/current-optional-leave`, `/lwop-leave` | Year start: carry-over, Optional 2 days, LWP 300 days | Optional **no** (adds 2); LWP yes (sets) | Optional: a re-run gives 4 (fix below). LWP resets `days_used = 0`, wiping usage recorded against an existing row. |
| `advance_leave` (1st, 06:30) | `/calculate_advance_leaves` | Records advance-leave use (`custom1`) and the debt (`custom8`) to recover from accrual | No | Reads `days_used` of type 12, so it inherits the drift. Loops over **all** employees, so someone without an advance entitlement but with a stale `custom1` gets a negative debt. |
| `attendance_deduction` (weekdays 08:30) | `/process_leaves` | Deduct leave for attendance violations | No (no duplicate check found) | Writes unlinked leave (see §2). Balance check uses a third formula (`no_of_days − SUM(leave days in period)`) whose upper bound excludes 1 Jan. It picks the year from the target date, so 1 Jan goes to the wrong period. |
| `timesheet_leave` (19th, 12:30) | `/process-redmine-leaves` | Deduct 0.25 day per missing Redmine timesheet day | No | Unlinked leave; `YEAR(from_date)` matching (see §2). |
| `leave_encashment` (20th, 07:30) | `/leave-encashment` | For employees leaving this month, encash Personal/Wellness balance | No | Lowers `no_of_days`; balance computed from leave rows, consistent with the screen only if there are no bot reversals. A re-run encashes twice. |
| `leave_approval_email` (weekdays 06:30) | `/auto_approve_past_leave`, `/process_leave_requests`, `/process_future_leave_requests` | Auto-approve pending leave; email managers | Yes | Sets `ohrm_leave.status` directly. Balances are not affected (pending already counts), but there is no OrangeHRM action history or event, and no leave-policy check. |
| `on_notice_leave` (daily 04:30) | `/leave-on-notice` | Reports leave of employees on notice | Yes (read-only) | None found. |
| `employee_leave_status`, `mail_leave_entitlement`, `weekly_leave_report` | reports and emails | Notifications | Yes (read-only) | Show the bot's `days_used` balance, so they inherit the drift. |
| Teams bot `db/leave_balance.py` | n/a | Balance answers | n/a | Uses `no_of_days − days_used`, so it disagrees with the OrangeHRM screen. Optional holidays come from a vector-store document, not from OrangeHRM. |

Common issues:

- **No idempotency anywhere.** All credit jobs add. A cron retry, a manual re-run or an overlapping
  deploy gives double credit. There's no per-period "already done" record.
- **Hardcoded leave-type ids and employee statuses** (`leave_type_id = 11`, `emp_status NOT IN (2, 3, 5, 12, 15, 20)`)
  are repeated in many queries and differ slightly between jobs.
- **Year-boundary handling.** The leave period runs from 2 Jan to 1 Jan, but several queries use
  `YEAR(...)` or calendar years.
- **Balance has three formulas** (links, `days_used`, sum of leave rows), and each consumer picks a
  different one.

## 4. Fixes

### Phase 1: fix the jobs (small, in hr-automation)

1. **Make every bot leave write go through OrangeHRM's own logic**, or at minimum write the link row
   (`ohrm_leave_leave_entitlement`) for each inserted leave day and pick the entitlement whose
   `from_date ≤ date ≤ to_date` (FIFO), never `YEAR(from_date)`. Reversal must delete the link rows and
   subtract only what was linked.
2. **Make credits idempotent:** compute the target and *set* it, or record what was credited.
   - Optional (`/current-optional-leave`): `no_of_days = 2` when the row exists, insert when it
     doesn't. (Done on a branch, see §6.)
   - Casual: key each credit by quarter, for example a note `Casual Q2 2026` checked before adding.
   - Birthday/anniversary: skip when an entitlement of that type already exists for that period with
     a note for this year's occurrence.
   - Personal/Wellness monthly: record the month credited (note or a small log table) and skip if done.
3. **LWP:** stop resetting `days_used`. Set `no_of_days` only.
4. **Marriage anniversary job:** read `emp_marriage_anniversary` (same release as the OrangeHRM patch).
5. **1 Jan:** credit 1 Jan occurrences to the period that contains 1 Jan (the previous year's period).
6. **One-off repair** (after 1 and a backup): recompute `days_used` from linked active leave for every
   2026 entitlement, insert the missing links for bot-inserted leave, and delete the 27 stale links.
   Review the list with HR before applying.
7. **Teams bot and reports:** use the OrangeHRM balance (links), or call OrangeHRM's leave balance API.

### Phase 2: move the leave jobs into OrangeHRM (recommended)

**Recommendation: yes, move all balance-changing leave jobs into OrangeHRM.** Keep the reporting and
email jobs in hr-automation, or move them later.

Why:

- **One owner of balances.** Credits, deductions and reversals use OrangeHRM's entitlement services
  and FIFO strategy, so links and `days_used` stay consistent by construction. The drift class of bug
  goes away instead of being patched job by job.
- **Rules in one place.** The leave-policy rules (casual limits, dated leave windows, optional holidays,
  lapse) already live in OrangeHRM. Crediting next to them avoids two codebases with the same leave
  type ids and dates.
- **Built-in scheduler.** OrangeHRM has `orangehrm:run-schedule`: one cron line every minute, plugins
  register tasks in code, and each run is logged in `ohrm_task_scheduler_log`. That replaces 10 cron
  lines plus curl and API-key plumbing. Its cron expressions are evaluated in **UTC**, so 07:30 IST is
  `0 2 * * *`.
- **Configuration screen.** One admin page (Leave → Configure → Leave Policy) can hold what is now
  hardcoded: leave type per job, credit amounts (casual per quarter, optional per year, birthday,
  anniversary 1/3/5 by years), excluded employment statuses, monthly casual limit, and an on/off switch
  per job. The settings already exist as `leave.policy.*` rows; the screen edits them.
- **Testable.** The jobs become console commands with PHPUnit tests and a `--dry-run`, like
  `orangehrm:leave:lapse-dated-leave`.

Costs and risks:

- **Personal-leave accrual is the hardest part.** It nets out LWP days and advance-leave debt
  (`custom1`, `custom8`, holiday-based calculator). Port it last, run old and new side by side with
  `--dry-run`, and compare results for a month.
- Redmine timesheet and attendance deductions depend on data outside OrangeHRM (Redmine, attendance
  rules). These can stay in hr-automation but should **call an OrangeHRM endpoint** to book leave
  ("assign leave" with a bot user), not write tables.
- It is fork code, so each upstream upgrade must re-apply it. Keep it in one plugin directory with its
  own migration, as for the other fork patches.

Proposed order:

| Step | Move | Notes |
|---|---|---|
| 2a | Scheduler cron + config screen + Optional, Casual, LWP year-start credits | Simple "set to N" jobs; low risk |
| 2b | Birthday / marriage / work anniversary credits | Uses the same occurrence logic as the lapse command |
| 2c | Wellness and Personal monthly accrual, advance-leave recovery | Parallel run for one month |
| 2d | Deductions and reversals as an OrangeHRM API called by hr-automation | hr-automation keeps detection, OrangeHRM books the leave |
| 2e | Teams bot reads OrangeHRM balance API | Removes the last `days_used` reader |

## 5. Interim guidance for HR

- When an employee reports a balance mismatch, the **OrangeHRM screen** is right for leave booked in
  OrangeHRM. For people with attendance or timesheet deductions, the **apply check** is closer to
  reality until the repair runs.
- Don't re-run any hr-automation credit job by hand. Each run adds the credit again.

## 6. Changes prepared in this round

- OrangeHRM branch `feat/leave-policy-rules` (not deployed): casual limits, birthday/anniversary windows
  and lapse, optional holidays with an admin page, and the marriage anniversary field. See
  `docs/fork-leave-policy.md`.
- hr-automation branch `fix/optional-leave-anniversary-column` (not deployed): optional leave credit
  is idempotent (raises to 2, never adds again). All four marriage-anniversary readers (credit job,
  anniversary leave apply, anniversary alert, missing-data Excel) read `emp_marriage_anniversary`.
  Must deploy together with the OrangeHRM branch.
