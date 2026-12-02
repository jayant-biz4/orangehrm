# Leave policy rules — Design

Date: 2026-12-02
Branch: `feat/leave-policy-rules`

## Intent

Company leave policy that OrangeHRM does not enforce today:

1. **Casual leave is not for vacations.** At most 2 casual days per calendar month, at most 2
   consecutive working days, and never two casual days with only weekend or holidays between them
   (Fri + next Mon), whether in one request or across requests.
2. **Birthday and marriage anniversary leave are dated.** They can be taken only on
   the day itself, or the working day before or after it when the day is a weekend or holiday. Unused balance
   lapses once that day has passed (lapse on hold). **Work anniversary leave** (credited at 5, 10 and 15
   years) can be taken on any day from that anniversary until the day before the next one, and carries
   over the year boundary until then (decided 2026-12-02).
3. **Optional holiday leave** can be taken only on declared optional holidays, which OrangeHRM does
   not store today (the Teams bot reads them from a calendar document).

The marriage anniversary is kept today in the driving-licence expiry field
(`hs_hr_employee.emp_dri_lice_exp_date`); it gets its own field.

## Goals

- Rules apply to **Apply** (employee) and **Assign** (admin/supervisor) alike.
- A rejected request gets a clear message in the existing error toast (no frontend change needed:
  `LeaveAllocationServiceException` → 400 → toast).
- Optional holidays do not change any other calculation (leave length, attendance deductions,
  accruals, alerts, date-picker shading).
- The leave types that carry each rule are configuration, not hard-coded ids.
- Every schema step is idempotent, as in the earlier fork patches.

## Non-goals

- Crediting entitlements stays in hr-automation for now (phase 2 moves it into OrangeHRM; see
  `docs/leave-balance-drift-and-hr-automation-jobs.md`).
- Leave already applied is never re-validated (same as location holidays R9).
- No configuration screen for the rule settings yet (config rows + console command).

## Rule settings (`hs_hr_config`)

| Key | Seeded with | Meaning |
|---|---|---|
| `leave.policy.casual_leave_type_id` | id of leave type named `Casual Leave` | casual rules off when empty |
| `leave.policy.casual_max_days_per_month` | `2` | |
| `leave.policy.casual_max_consecutive_days` | `2` | |
| `leave.policy.optional_leave_type_id` | id of `Optional Holiday` | optional-holiday rule off when empty |
| `leave.policy.birthday_leave_type_id` | id of `Birthday Leave` | |
| `leave.policy.marriage_anniversary_leave_type_id` | id of `Marriage Anniversary Leave` | |
| `leave.policy.work_anniversary_leave_type_id` | id of `Work Anniversary Leave` | |

Seeding matches leave types by exact name (not deleted); a fresh install with no such types leaves
the key empty, so no rule is active.

## Definitions

- **Working day** for an employee: not a weekend day (`WorkSchedule::isNonWorkingDay($d, true)`)
  and not a full-day holiday effective for the employee (org-wide or their location). Half-day
  holidays and half working days count as working days.
- **Active leave**: status pending approval (1), scheduled (2) or taken (3) with `length_days > 0`.
- A request's **leave days**: the dates produced by `createLeaveObjectListForAppliedRange` whose
  status is not weekend (4) or holiday (5).

## Casual leave rules

For the casual leave type, combine the request's leave days with the employee's existing active
casual leave in a window around them:

| # | Rule | Message |
|---|---|---|
| C1 | For each calendar month (of the leave date): existing + requested length ≤ 2 days | `Casual leave is limited to 2 days per month` |
| C2 | Order all casual dates. Two dates are *linked* when no working day lies between them. A chain of linked dates may have at most 2 dates. | `Please use EL if you want long duration leaves. Casual leaves are meant to be used for urgent work etc.` |
| C3 | Two linked dates must be calendar-adjacent (a weekend or holiday between them is not allowed). | same as C2 |

Half days count by length for C1 and as one date for C2/C3. Mon + Fri of the same week are not
linked (working days between them) and are allowed, subject to C1.

## Dated leave (birthday, marriage anniversary, work anniversary)

Source dates: birthday `emp_birthday`; marriage anniversary new `emp_marriage_anniversary`; work
anniversary `joined_date`.

- **Eligible day** for an occurrence: the month/day in that year (29 Feb → 28 Feb in a non-leap
  year), moved forward to the next working day if it is not a working day. When it is not a working day, the working day before it is allowed too, if it lies in the same leave period (decided 2026-12-02).
- **Window**: birthday and marriage anniversary: the eligible day. Work anniversary: not windowed
  here, see rule 2 (setting `leave.policy.work_anniversary_milestone_years`, seeded `5,10,15`).
- **Apply rule (D1)**: every leave day of the request must lie in the window of the occurrence in
  the leave date's year, or of the previous year's occurrence (a 31 Dec birthday on a Saturday moves
  to 2 Jan). Message: `<Leave type> can only be taken on <window>`.
- **D2**: missing source date (no birthday / no anniversary on record) → `<Leave type>: no <date
  name> on record`.
- **Lapse (D3), on hold (2026-12-02, not scheduled)**: console command `orangehrm:leave:lapse-dated-leave [--dry-run] [--date=Y-m-d]`.
  For each non-deleted entitlement of the three types whose period contains an occurrence whose
  window ended before today and that still has `no_of_days − days_used > 0`: set
  `no_of_days = days_used` and append `Lapsed <today>: <n> day(s)` to the note. Run daily from cron.
  Balances and history stay consistent because nothing linked to leave changes.

## Optional holidays

New table `ohrm_optional_holiday` (`id`, `name`, `date`, `location_id` nullable FK → `ohrm_location`
ON DELETE CASCADE, index `(location_id, date)`). Not recurring: declared per year.

- Separate table on purpose: OrangeHRM leave calculation and seven hr-automation modules read
  `ohrm_holiday` directly; a flag there would make optional days count as holidays.
- Rules: O1 a date cannot hold an org-wide optional holiday and a location one, or two for the same
  location (same as R2/R3 of location holidays).
- **Apply rule (O2)**: for the optional leave type, every leave day must be an optional holiday
  effective for the employee (org-wide or own location). Message: `Optional Holiday leave can only
  be taken on a declared optional holiday`.
- API `/api/v2/leave/optional-holidays` (list, get, create, update, delete). Admin full access; ESS
  read (list), to show on the employee Holiday List page.
- UI: Leave → Configure → Optional Holidays (admin list + add/edit), and the employee Holiday List
  page shows optional holidays in the same list tagged "Optional".

## Marriage anniversary field

- Column `hs_hr_employee.emp_marriage_anniversary DATE NULL`, entity `marriageAnniversary`.
- Personal Details: date field "Marriage Anniversary" after Marital Status, not required.
- GDPR access/purge strategies include it.
- Migration copies `emp_dri_lice_exp_date` into it for employees whose marital status is `Married`
  and whose new field is empty, then clears `emp_dri_lice_exp_date` for those rows. hr-automation's
  anniversary job must switch to the new column in the same release.

## Where the code goes

- `LeavePolicyService` (Leave plugin): `validate(LeaveParameterObject, Leave[] $leaves)`, called from
  `LeaveApplicationService::applyLeave` and `LeaveAssignmentService::assignLeave` after the overlap
  checks. Throws `LeaveAllocationServiceException`.
- `LeavePolicyDao` for existing casual leave, optional holiday lookups and entitlement days.
- `OptionalHoliday` entity, DAO, service, API, model.
- `installer/Migration/Fork/LeavePolicy/{Migration,SchemaUpdate}` + console command
  `orangehrm:leave:leave-policy-schema`; step added to the `'5.9.1'` entry.
- Doc `docs/fork-leave-policy.md`.

## Risks

- Optional holiday leave is blocked until HR enters 2026/2027 optional holidays. Enter them before
  enabling (or deploy with `leave.policy.optional_leave_type_id` empty and set it afterwards).
- First lapse run reduces unused birthday/anniversary balances whose day has passed this period:
  run with `--dry-run` and review first.
- An eligible day pushed past the entitlement period end (e.g. 1 Jan holiday) cannot be consumed
  because the entitlement period does not cover it; documented, rare.
