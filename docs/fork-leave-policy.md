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
  taken on the first working day of January, and one on Sat 1 Jan on Fri 31 Dec.
- The working day *before* is allowed only when it is in the same leave period as the birthday or
  anniversary, because the leave would otherwise draw on (and lapse with) the other period's
  entitlement.
- Birthday and marriage anniversary can be changed only by users allowed to edit sensitive personal
  details (data group `personal_sensitive_information`: Admin, and Supervisor for subordinates; not ESS
  for themselves). The personal details API ignores these two fields from other users, so employees
  cannot move their own dates to suit a leave.
- 29 Feb becomes 28 Feb in non-leap years. The wedding year itself is not an anniversary.
- Work Anniversary: milestones come from `leave.policy.work_anniversary_milestone_years` and must match
  the hr-automation credit job. Days credited a week early still cannot be taken before the
  anniversary. Expired days left in the balance cannot be taken; hr-automation stops carrying them.
- An employee without the date on record gets `<Leave type>: no <date of birth | marriage anniversary
  | joined date> on record`.

### Lapse of birthday and anniversary leave

**On hold (decided 2026-12-02): not scheduled.** The date rules already stop the leave being taken on
any other day, so an unused balance just sits until its period ends. The command is kept for later.

`php bin/console orangehrm:leave:lapse-dated-leave [--dry-run] [--date=Y-m-d]` finds birthday and
marriage anniversary entitlements with days left whose window (in the
entitlement period) has passed. It sets `no_of_days` to the days used and appends
`Lapsed <date>: <n> day(s)` to the note. "Days used" is the larger of `days_used` and the leave
actually linked to the entitlement (pending, scheduled or taken), so a drifted `days_used` cannot make
the balance negative. Only entitlements whose period ended within the last year are looked at. There is no grace
period: a backdated request made after the lapse fails on balance. It is safe to run repeatedly. Run it
daily from cron, after the hr-automation
crediting job:

```cron
30 1 * * * cd /opt/orangehrm/orangehrm_5_9 && php bin/console orangehrm:leave:lapse-dated-leave >> /var/log/orangehrm/lapse-dated-leave.log 2>&1
```

### Optional holidays

Optional holidays live in their own table, `ohrm_optional_holiday`, **not** in `ohrm_holiday`.
OrangeHRM's leave length, the work schedule and seven hr-automation modules read `ohrm_holiday`, and
optional days must not count as holidays there.

- Admin page: **Leave → Configure → Optional Holidays** (Admin only). Each one is org-wide or for one
  location. Not recurring: enter them every year.
- A date holds either one org-wide optional holiday or at most one per location, never both.
- The employee **Holiday List** page shows them in the same list, with "Optional" in the
  Full Day / Half Day column.
- API `/api/v2/leave/optional-holidays`: Admin can list, get, create, update and delete; ESS can read.
  Filters work as for holidays: `fromDate`, `toDate`, `locationId`, `orgWideOnly`, `includeOrgWide`
  and `currentEmployee`.

### Marriage anniversary field

New optional field **Marriage Anniversary** on PIM → Personal Details (column
`hs_hr_employee.emp_marriage_anniversary`). The migration moves, once, the dates kept in the driving
licence expiry field of **Married** employees whose new field is empty, and clears the licence date.
On prod on 2026-12-02 that is 82 employees, 56 of them active. The 13 Single employees with a licence
date are all terminated and are left alone. The one-off move is recorded in `hs_hr_config` row
`leave.policy.anniversary_copied_from_licence`, so it never runs twice.

The PUT `/api/v2/pim/employees/{empNumber}/personal-details` changes the field only when
`marriageAnniversary` is sent, so older clients do not clear it. GDPR access/purge include it.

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

## Deploy (in this order)

1. **HR enters the optional holidays** for the rest of the year and next year, or the optional rule is
   switched off (above). Otherwise every Optional Holiday request is refused.
2. **hr-automation must switch the marriage anniversary job to `emp_marriage_anniversary` in the same
   release.** After the migration the licence field is empty, so the old job would credit no one.
   The same branch stops the year-start carry-over from carrying expired work anniversary leave.
3. **Back up the database.**
4. **Deploy the code, then create the schema.** The instance is already at 5.9.1, so the upgrader will
   not run the fork step:
   `php bin/console orangehrm:leave:leave-policy-schema`. **Maintenance mode is required** from
   deploying the code until this has run and the cache is cleared: the code maps
   `emp_marriage_anniversary`, and every employee query fails until the column exists. The command
   is safe to run any number of times. It needs a database user that can CREATE and ALTER.
   (Upgrading from 5.9 or earlier: the upgrader runs it as the last step of `'5.9.1'`.)
5. **Clear the cache:** `php bin/console cache:clear`, then `php bin/console orm:generate-proxies`.
6. **Lapse:** on hold, skip. (When enabled: run `php bin/console orangehrm:leave:lapse-dated-leave
   --dry-run`, check the list with HR, then run it without `--dry-run` and add the cron line.)

The compiled frontend (`web/dist`) is committed, so no frontend build is needed.

## Rollback

Restore the code first, then the schema. Take a backup first. Lapsed entitlements are not restored by
the schema rollback: use the backup, or add the days back using the `Lapsed …` note.

```sql
-- Move anniversaries back to the licence field (only where the licence field is still empty)
UPDATE hs_hr_employee SET emp_dri_lice_exp_date = emp_marriage_anniversary
  WHERE emp_marriage_anniversary IS NOT NULL AND emp_dri_lice_exp_date IS NULL;
ALTER TABLE hs_hr_employee DROP COLUMN emp_marriage_anniversary;

DROP TABLE ohrm_optional_holiday;

DELETE mi FROM ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id
  WHERE s.action_url = 'viewOptionalHolidays';
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id
  WHERE s.action_url IN ('viewOptionalHolidays', 'saveOptionalHolidays');
DELETE FROM ohrm_screen WHERE action_url IN ('viewOptionalHolidays', 'saveOptionalHolidays');

DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name = 'apiv2_leave_optional_holidays';
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name = 'apiv2_leave_optional_holidays';
DELETE FROM ohrm_data_group WHERE name = 'apiv2_leave_optional_holidays';

DELETE FROM hs_hr_config WHERE name LIKE 'leave.policy.%';
```

The lang strings may stay. Then clear the cache.

## Files

- Migration: `installer/Migration/Fork/LeavePolicy/` (`Migration.php`, `SchemaUpdate.php`,
  `permission/`, `lang-string/`), registered in `installer/Util/AppSetupUtility.php` (`'5.9.1'`).
- Rules: `Service/LeavePolicyService.php`, `Dao/LeavePolicyDao.php`, called from
  `LeaveApplicationService::applyLeave` and `LeaveAssignmentService::assignLeave`. Messages are in
  `Exception/LeaveAllocationServiceException.php`.
- Optional holidays: `entity/OptionalHoliday.php` (+ decorator), `Dao/OptionalHolidayDao.php`,
  `Service/OptionalHolidayService.php`, `Api/OptionalHolidayAPI.php` (+ model, filter params),
  `Controller/OptionalHolidayController.php`, `Controller/SaveOptionalHolidayController.php`,
  `Menu/OptionalHolidayMenuConfigurator.php`, routes in `config/routes.yaml`, services and commands in
  `config/LeavePluginConfiguration.php`.
- Commands: `Command/LeavePolicySchemaCommand.php`, `Command/LapseDatedLeaveCommand.php`.
- PIM: `entity/Employee.php`, `entity/Decorator/EmployeeDecorator.php`,
  `Api/EmployeePersonalDetailAPI.php`, `Api/Model/EmployeePersonalDetailModel.php`; GDPR strategies in
  `orangehrmMaintenancePlugin/config/`.
- Frontend: `src/client/src/orangehrmLeavePlugin/pages/configure/optionalHoliday/`,
  `pages/holiday/HolidayEmployeeList.vue`, `index.ts`;
  `src/client/src/orangehrmPimPlugin/pages/employee/EmployeePersonalDetails.vue`.
- Tests: `test/Service/LeavePolicyServiceTest.php`; apply/assign API test cases register
  `leave.leave_policy_service`.

## Re-applying on an upstream upgrade

Keep the two lines in `applyLeave`/`assignLeave` and the service registrations. Move the
`LeavePolicy` migration to the new top version's entry in `MIGRATIONS_MAP`, after `LocationHolidays`.
