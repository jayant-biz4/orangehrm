# Fork patch: leave policy rules

Not part of upstream OrangeHRM. Design: `docs/superpowers/specs/2026-12-02-leave-policy-rules-design.md`.

## What and why

Company leave rules that OrangeHRM did not enforce. They are checked when leave is applied (ESS) and
when it is assigned (admin or supervisor), with the same rules for both:

| Leave type | Rule | Message shown |
|---|---|---|
| Casual Leave | At most 2 days per calendar month, counted by the month of each leave date (half days count 0.5) | `Casual leave is limited to 2 days per month` |
| Casual Leave | At most 2 casual days in a row | `Please use EL if you want long duration leaves. Casual leaves are meant to be used for urgent work etc.` |
| Casual Leave | No casual leave on both sides of a weekend or holiday (for example Friday + the following Monday), whether in one request or in two | same |
| Birthday / Marriage Anniversary Leave | Only on the day itself; if that day is a weekend or full-day holiday, on the working day before it or the working day after it | `<Leave type> can only be taken on <date>` |
| Work Anniversary Leave | Any day from a milestone work anniversary (5, 10, 15 years) until the day before the next anniversary. Unused days carry over at year start until then. | `Work Anniversary Leave can only be taken from <anniversary> to <day before next>` |
| Optional Holiday | Only on a declared optional holiday for the employee (org-wide or their location) | `Optional Holiday leave can only be taken on a declared optional holiday` |

Details:

- A *working day* is not a weekend day and not a full-day holiday for the employee. Half days count as
  working days.
- Existing leave counts when it is pending, scheduled or taken.
- Monday and Friday of the same week are allowed (working days lie between them), within the monthly
  limit.
- Only casual-leave chains that touch the new request are checked, so old leave that breaks the rules
  does not block unrelated new requests.
- A dated leave may also use last year's or next year's occurrence: a birthday on Sat 31 Dec can be
  taken on the first working day of January, and one on Sat 1 Jan on Fri 31 Dec. The second example
  holds only because prod's leave period runs 2 Jan – 1 Jan, so 31 Dec and 1 Jan are in the same
  period. With a leave period starting 1 Jan, Fri 31 Dec is refused and only the working day after is
  offered.
- The working day *before* is allowed only when it is in the same leave period as the birthday or
  anniversary, because the leave would otherwise draw on (and lapse with) the other period's
  entitlement.
- The working day *after* can fall in the next leave period. Example: a birthday on Sat 31 Dec gives
  Mon 2 Jan, which is in the next period on prod. That day books against the new period's balance,
  where the birthday credit may not exist yet, so an ESS request fails on balance (or uses up next
  year's credit). Fri 30 Dec is also offered and books against the right period: HR should point
  employees to it. Accepted in the design (Risks).
- Birthday and marriage anniversary can be changed only by users allowed to edit sensitive personal
  details (data group `personal_sensitive_information`: Admin, and Supervisor for subordinates; not ESS
  for themselves). The personal details API ignores these two fields from other users, without an
  error, so employees cannot move their own dates to suit a leave. **By design a supervisor can
  change a subordinate's birthday and marriage anniversary**, and with it the day that subordinate's
  dated leave can be taken; the business owner has to be aware of this.
- 29 Feb becomes 28 Feb in non-leap years. The wedding year itself is not an anniversary.
- Work Anniversary: milestones come from `leave.policy.work_anniversary_milestone_years` and must match
  the hr-automation credit job. Days credited a week early still cannot be taken before the
  anniversary. Expired days left in the balance cannot be taken; hr-automation stops carrying them.
- An employee without the date on record gets `<Leave type>: no <date of birth | marriage anniversary
  | joined date> on record`.
- If a `leave.policy.*_leave_type_id` setting points to an id that is not a leave type, the rule still
  applies and the message says `This leave` instead of the leave type name.

### Lapse of birthday and anniversary leave

**On hold (decided 2026-12-02): not scheduled, and the command is not registered** in
`LeavePluginConfiguration::registerCommands`, so it cannot be run by mistake (it reduces balances).
The date rules already stop the leave being taken on any other day, so an unused balance just sits
until its period ends. The class `Command/LapseDatedLeaveCommand.php` and the service method are kept
for later. To enable it: register the command, then run it with `--dry-run` and check the list with HR.

When enabled, `php bin/console orangehrm:leave:lapse-dated-leave [--dry-run] [--date=Y-m-d]` finds
birthday and marriage anniversary entitlements with days left whose window (in the entitlement period)
has passed. It sets `no_of_days` to the days used and appends `Lapsed <date>: <n> day(s)` to the note.
"Days used" is the larger of `days_used` and the leave actually linked to the entitlement (pending,
scheduled or taken), so a drifted `days_used` cannot make the balance negative. Only entitlements whose
period ended within the last year are looked at. There is no grace period. It is safe to run
repeatedly. It would run daily from cron, after the hr-automation crediting job.

### Optional holidays

**Already live on prod since 7 Dec** (from main); HR has entered data. This release adds only the
"Optional Holiday leave only on a declared optional holiday" rule on top.

Optional holidays live in their own table, `ohrm_optional_holiday`, **not** in `ohrm_holiday`.
OrangeHRM's leave length, the work schedule and seven hr-automation modules read `ohrm_holiday`, and
optional days must not count as holidays there.

| Column | Type | Notes |
|---|---|---|
| `id` | int unsigned, auto increment | |
| `name` | varchar(200) | |
| `date` | date | |
| `location_id` | int, nullable | FK to `ohrm_location`, `ON DELETE CASCADE`; NULL = org-wide |

Index on (`location_id`, `date`).

- Admin page: **Leave → Configure → Optional Holidays** (Admin only). Each one is org-wide or for one
  location. Not recurring: enter them every year.
- A date holds either one org-wide optional holiday or at most one per location, never both.
- **Several locations.** Add and Edit take several locations (multi-select; empty = all). It is
  still one `ohrm_optional_holiday` row per location; rows with the same name and date are one
  holiday, listed once with all its locations, and edited or deleted together. API:
  `GET /api/v2/leave/optional-holidays?grouped=true` (items carry `ids` and `locations`), and
  `POST`/`PUT` take `locationIds` (plus `ids` on `PUT`). The date check on the screen leaves out
  the group being edited and names the clashing location. Deploy: run
  `php bin/console orangehrm:leave:location-holidays-schema` (lang strings), then
  `php bin/console cache:clear`. See `docs/fork-location-holidays.md`.
- The employee **Holiday List** page shows them in the same list, with "Optional" in the
  Full Day / Half Day column.
- API `/api/v2/leave/optional-holidays`: Admin can list, get, create, update and delete; ESS can read.
  Filters work as for holidays: `fromDate`, `toDate`, `locationId`, `orgWideOnly`, `includeOrgWide`
  and `currentEmployee`.
- For the leave rule, an optional holiday applies to an employee when it is org-wide or for the
  employee's own location.

### Optional Holiday picker (Apply / Assign Leave)

When the leave type is the Optional Holiday type, Apply Leave and Assign Leave replace From/To date,
Partial Days and Duration with one tile per optional holiday of the **current calendar year** (1 Jan to
31 Dec, whatever the leave period; there is no period choice: next year's list is usually declared late)
that applies to the employee. Picking a tile sets From = To = that date
and Duration = Full Day; submit then runs the normal leave request path, so every server rule above
still applies. Other leave types keep the normal form.

- Tile statuses from the server: `available`, `past`, `pending` (Pending Approval), `scheduled`, `taken`
  (only Optional Holiday leave of the employee counts; rejected or cancelled leave frees the day).
  The page adds `selected`, and on Apply `blocked` ("No balance left") when the balance is 0 or less,
  with a warning banner. The balance is taken as at today, kept inside the requested range, so with
  prod's 2 Jan – 1 Jan leave period it comes from the entitlement in force now, not the one ending 1 Jan. Assign never blocks: admins get the usual
  insufficient-balance confirmation.
- API `GET /api/v2/leave/optional-holiday-picks?fromDate=&toDate=&empNumber=`: `data` is
  `[{id, date, name, status}]` by date; `meta` is `{balance, leaveTypeId, empNumber}` (balance and
  type null when the Optional Holiday type is not configured). `empNumber` defaults to the logged-in
  employee; another employee must be accessible to the user (Admin: all, Supervisor: subordinates),
  else 403. Data group `apiv2_leave_optional_holiday_picks`, read for Admin, ESS and Supervisor.
- The pages get the type id from the server as prop `optional-leave-type-id`
  (`leave.policy.optional_leave_type_id`); an empty setting turns the picker off.
- The "Past" status reads "Date passed": the lang-string installer matches strings by text across all
  groups, and WFO's "Past" would otherwise swallow this key (or this one WFO's, depending on order).
- Birthday and anniversary leave could get pickers the same way later (a prop naming the type, a
  component replacing the date inputs).

### Marriage anniversary field

New optional field **Marriage Anniversary** on PIM → Personal Details (column
`hs_hr_employee.emp_marriage_anniversary`, `DATE NULL`). The schema step moves, once, the dates kept
in the driving licence expiry field of **Married** employees whose new field is empty, and clears the
licence date. On prod on 2026-12-02 that is 82 employees, 56 of them active. The 13 Single employees
with a licence date are all terminated and are left alone. The one-off move is recorded in
`hs_hr_config` row `leave.policy.anniversary_copied_from_licence` (value: the date of the move), so it
never runs twice.

Before moving, the step copies the rows it is about to move (`emp_number`, the licence date, the date
of the move in `moved_on`) into **`ohrm_fork_anniversary_licence_backup`**, in the same transaction as
the move and the marker. The rollback restores exactly those rows from it. The table is created only
while the move has not run yet (MySQL DDL commits implicitly, so it is created before the
transaction).

The PUT `/api/v2/pim/employees/{empNumber}/personal-details` changes the field only when
`marriageAnniversary` is sent, so older clients do not clear it. A date in the future is refused with
422, except the value already stored: the form always sends the stored value back, and a future date
left by the move (a real licence expiry) must not block saving the other fields. GDPR access/purge
include it.

## Settings (`hs_hr_config`)

| Key | Seeded with |
|---|---|
| `leave.policy.casual_leave_type_id` | id of leave type "Casual Leave" (prod: 11) |
| `leave.policy.casual_max_days_per_month` | 2 |
| `leave.policy.casual_max_consecutive_days` | 2 |
| `leave.policy.optional_leave_type_id` | id of "Optional Holiday" (prod: 2) |
| `leave.policy.birthday_leave_type_id` | id of "Birthday Leave" (prod: 9) |
| `leave.policy.marriage_anniversary_leave_type_id` | id of "Marriage Anniversary Leave" (prod: 10) |
| `leave.policy.work_anniversary_leave_type_id` | id of "Work Anniversary Leave" (prod: 14) |
| `leave.policy.work_anniversary_milestone_years` | `5,10,15` (years of service with a credit) |

An empty value turns that rule off. Seeding happens once; later changes are kept. To turn the optional
holiday rule off until HR has entered this year's optional holidays:

```sql
UPDATE hs_hr_config SET value = '' WHERE name = 'leave.policy.optional_leave_type_id';
```

## Deploy (this release, on top of what is live)

Prod already has, since 7 Dec, the optional holidays from main: the table, the pages, the API, the
menu, the permissions and the leave lang strings, and HR has entered optional holidays. The schema
step skips all of those. This release adds the rules, the marriage anniversary field and the
`leave.policy.*` settings. No maintenance mode is needed if the steps run in this order:

1. **Back up the database.**
2. **Check the licence dates that will be moved** and have HR confirm them. A real licence expiry
   (in the future, or very old) would become an "anniversary":
   ```sql
   SELECT emp_number, emp_dri_lice_exp_date FROM hs_hr_employee
    WHERE emp_marital_status = 'Married' AND emp_dri_lice_exp_date IS NOT NULL
      AND (emp_dri_lice_exp_date > CURDATE() OR emp_dri_lice_exp_date < '1950-01-01');
   ```
3. **Add the column while the old code still runs** (the old code does not map it, so it ignores it):
   ```sql
   ALTER TABLE hs_hr_employee ADD COLUMN emp_marriage_anniversary DATE NULL;
   ```
   The new code maps this column, so it must exist before the new code is deployed.
4. **Deploy the code, then at once regenerate proxies and clear the cache:**
   `php bin/console orm:generate-proxies`, then `php bin/console cache:clear`. The Doctrine metadata
   cache has no expiry, so until it is cleared the new code does not see the marriage anniversary
   field: edits to it are dropped and, once step 5 has seeded the settings, every Marriage
   Anniversary leave request is refused. The compiled frontend (`web/dist`) is committed, so no
   frontend build is needed.
5. **Run the schema step:** `php bin/console orangehrm:leave:leave-policy-schema`. The instance is
   already at 5.9.1, so the upgrader will not run it. It skips the ALTER (the column exists) and the
   optional-holiday pieces, creates the backup table, backs up and moves the licence dates, seeds the
   `leave.policy.*` settings and adds the pim lang string. It is safe to run any number of times. It
   needs a database user that can CREATE and ALTER. (Upgrading from 5.9 or earlier: the upgrader runs
   it as the last step of `'5.9.1'`.)
6. **Proxies and cache again:** `php bin/console orm:generate-proxies`, then `php bin/console cache:clear`.
7. **Check the seeded settings.** Seeding matches leave types by exact name; an empty value silently
   turns that rule off:
   ```sql
   SELECT name, value FROM hs_hr_config WHERE name LIKE 'leave.policy.%' ORDER BY name;
   ```
   Expected on prod: `casual_leave_type_id` 11, `optional_leave_type_id` 2, `birthday_leave_type_id` 9,
   `marriage_anniversary_leave_type_id` 10, `work_anniversary_leave_type_id` 14,
   `casual_max_days_per_month` 2, `casual_max_consecutive_days` 2,
   `work_anniversary_milestone_years` `5,10,15`, plus `anniversary_copied_from_licence` with today's
   date. Fix a wrong id with an `UPDATE` (see Settings). Also check the move:
   `SELECT COUNT(*) FROM ohrm_fork_anniversary_licence_backup;` (82 on 2026-12-22: 56 active, 26 terminated).
8. **The Optional Holiday rule is live immediately.** HR must have the optional holidays entered for
   the rest of this year and for next year; otherwise every Optional Holiday request is refused. If
   they are not complete, blank the setting (see Settings) until they are.
9. **hr-automation ships its marriage anniversary change in the same window** (branch
   `fix/optional-leave-anniversary-column`): its anniversary job must read `emp_marriage_anniversary`.
   After step 5 the licence field is empty for married employees, so the old job would credit no one.
   The same branch stops the year-start carry-over from carrying expired work anniversary leave.
10. **Lapse:** on hold, nothing to do (the command is not registered).
11. **Later, once a rollback is no longer wanted** (for example after a month): the backup table holds
    employee numbers and dates that the GDPR purge does not cover, so drop it:
    `DROP TABLE ohrm_fork_anniversary_licence_backup;`

## Rollback (this release only)

**Do not** drop `ohrm_optional_holiday` or remove the Optional Holidays pages, menu, permissions or
leave lang strings: they belong to the release that has been live since 7 Dec and hold HR's data.

1. Back up the database.
2. **Restore the code** of the previous release, then run `php bin/console orm:generate-proxies` and
   `php bin/console cache:clear`. The old code ignores the column, so it can stay until step 3.
3. **Schema and data:**
   ```sql
   -- Anniversaries entered or changed in the UI since the release are lost with the column:
   -- export them first if they are wanted
   SELECT emp_number, emp_marriage_anniversary FROM hs_hr_employee
    WHERE emp_marriage_anniversary IS NOT NULL;

   -- Move the anniversaries back: exactly the rows the release moved, unless HR has entered a
   -- licence date since
   UPDATE hs_hr_employee e
     JOIN ohrm_fork_anniversary_licence_backup b ON b.emp_number = e.emp_number
      SET e.emp_dri_lice_exp_date = b.emp_dri_lice_exp_date
    WHERE e.emp_dri_lice_exp_date IS NULL;
   ALTER TABLE hs_hr_employee DROP COLUMN emp_marriage_anniversary;
   DROP TABLE ohrm_fork_anniversary_licence_backup;

   -- Settings, including the once-only marker leave.policy.anniversary_copied_from_licence
   DELETE FROM hs_hr_config WHERE name LIKE 'leave.policy.%';

   -- The pim lang string (the translations first)
   DELETE t FROM ohrm_i18n_translate t
     JOIN ohrm_i18n_lang_string s ON s.id = t.lang_string_id
     JOIN ohrm_i18n_group g ON g.id = s.group_id
    WHERE g.name = 'pim' AND s.unit_id = 'marriage_anniversary';
   DELETE s FROM ohrm_i18n_lang_string s
     JOIN ohrm_i18n_group g ON g.id = s.group_id
    WHERE g.name = 'pim' AND s.unit_id = 'marriage_anniversary';
   ```
4. `php bin/console cache:clear`.
5. hr-automation: roll back its marriage anniversary change too (the job must read the licence field
   again).

## Deploy: Optional Holiday picker (after v5.9.1-biz4.11)

1. Back up the database, as for every release.
2. `git pull --ff-only`, `chown -R www-data src web`.
3. As www-data: `php bin/console orangehrm:leave:leave-policy-schema` (adds data group
   `apiv2_leave_optional_holiday_picks` and the new lang strings; every other piece is already there and
   is skipped), then `php bin/console cache:clear`.
   Run steps 2 and 3 back to back, outside working hours: until step 3 runs the picker cannot load
   (403) and shows raw `leave.optional_holiday_*` keys.
4. Check in a private window (or hard-refresh): an ESS user on Leave → Apply, type Optional Holiday,
   sees the tiles for the current calendar year; an Admin on Assign Leave sees them after picking an employee.
   Browsers cache `/core/i18n/messages` for the session idle time (default 30 minutes), so users who had
   a page open just before the deploy may see the raw keys until then or until they reload hard.

Rollback: check out the previous tag and `cache:clear`. The extra data group and lang strings are
harmless and can stay.

## Files

- Migration: `installer/Migration/Fork/LeavePolicy/` (`Migration.php`, `SchemaUpdate.php`,
  `permission/`, `lang-string/`), registered in `installer/Util/AppSetupUtility.php` (`'5.9.1'`).
- Rules: `Service/LeavePolicyService.php`, `Dao/LeavePolicyDao.php`, called from
  `LeaveApplicationService::applyLeave` and `LeaveAssignmentService::assignLeave`. Messages are in
  `Exception/LeaveAllocationServiceException.php`.
- Optional holidays: `entity/OptionalHoliday.php` (+ decorator), `Dao/OptionalHolidayDao.php`,
  `Service/OptionalHolidayService.php`, `Api/OptionalHolidayAPI.php` (+ model, filter params),
  `Api/OptionalHolidayPickAPI.php`,
  `Controller/OptionalHolidayController.php`, `Controller/SaveOptionalHolidayController.php`,
  `Menu/OptionalHolidayMenuConfigurator.php`, routes in `config/routes.yaml`, services and commands in
  `config/LeavePluginConfiguration.php`.
- Commands: `Command/LeavePolicySchemaCommand.php`; `Command/LapseDatedLeaveCommand.php` (not
  registered, on hold).
- PIM: `entity/Employee.php`, `entity/Decorator/EmployeeDecorator.php`,
  `Api/EmployeePersonalDetailAPI.php`, `Api/Model/EmployeePersonalDetailModel.php`; GDPR strategies in
  `orangehrmMaintenancePlugin/config/`.
- Frontend: `src/client/src/orangehrmLeavePlugin/pages/configure/optionalHoliday/`,
  `pages/holiday/HolidayEmployeeList.vue`, `index.ts`; picker:
  `components/OptionalHolidayPicker.vue`, `pages/LeaveApply.vue`, `pages/LeaveAssign.vue`
  (props from `Controller/ApplyLeaveController.php`, `Controller/AssignLeaveController.php`);
  `src/client/src/orangehrmPimPlugin/pages/employee/EmployeePersonalDetails.vue`.
- Tests (Leave plugin): `test/Service/LeavePolicyServiceTest.php`, `test/Dao/LeavePolicyDaoTest.php`,
  `test/Service/OptionalHolidayServiceTest.php`, `test/Migration/LeavePolicySchemaUpdateTest.php`,
  `test/config/LeavePluginConfigurationTest.php`, and the `leave policy - …` cases in
  `MyLeaveRequestAPITestCases.yaml` / `AssignLeaveAPITestCases.yaml` (rules switched on by a pre-hook).
  PIM: `test/Api/EmployeePersonalDetailAPITest.php`.

## Re-applying on an upstream upgrade

Keep the two lines in `applyLeave`/`assignLeave` and the service registrations. Move the
`LeavePolicy` migration to the new top version's entry in `MIGRATIONS_MAP`, after `Webhooks`.
