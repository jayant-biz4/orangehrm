# Fork patch: location-based holidays

Not part of upstream OrangeHRM. Added on top of 5.9.1 (branch `feat/location-holidays`).

## What and why

Upstream holidays are global: every employee gets every holiday. The fork lets a holiday belong to
one location (Admin > Organization > Locations), so staff in different countries get their own
holidays. The employee's location is the one on their Job Details (`EmployeeDecorator::getLocation()`).

`ohrm_holiday.location_id` is a nullable column with a foreign key to `ohrm_location.id`
(ON DELETE CASCADE) and an index on `(location_id, date)`.

### Rules

| # | Rule |
|---|---|
| R1 | `location_id IS NULL` is an org-wide holiday. Otherwise the holiday applies only to employees of that location. |
| R2 | A date cannot hold both an org-wide holiday and a location holiday. |
| R3 | A date cannot hold two holidays for the same location. |
| R4 | Removed 2026-12-30. Different locations may have different holidays on the same date even if together they cover every location. (The same holiday picked for every location is saved as org-wide.) |
| R5 | Different locations may have holidays on the same date. |
| R6 | "Same date" means an equal date, or an equal month and day when either holiday is recurring. |
| R7 | An employee with no location gets org-wide holidays only. |
| R8 | Deleting a location deletes its holidays (foreign key cascade). |
| R9 | Leave that is already applied is never recalculated (holiday change, location change, location delete). |
| R10 | A new location inherits every org-wide holiday. There is no review step. |
| R11 | Existing holidays stay org-wide (`NULL`) on upgrade, so nothing changes until an admin assigns a location. |

R2 to R6 guarantee at most one holiday per employee per date, so `HolidayDao::fetchOne()` stays
correct once the location filter is applied.

### Documented behaviours

- **R9.** Changing a holiday, moving an employee to another location, or deleting a location does
  not touch leave already applied. Cancel and re-apply the leave if the days must change.
- **R10.** Adding a location does not copy or ask about holidays. It simply has the org-wide ones.
- **Work schedules.** `BasicWorkSchedule` passes the employee number, so it resolves per location.
  A custom `WorkScheduleInterface` implementation stays global (all holidays) until it passes
  `empNumber` to the holiday service.
- **Date pickers.** On the Holiday admin pages (list, add, edit) the date pickers shade all holidays
  (`DateInput` prop `allHolidays`). Every other date picker shades the signed-in user's effective
  holidays (`currentEmployee=true`). Assign Leave shades the selected employee's holidays.
- **Known limitation.** Pages that pick dates for another employee without passing an emp-number
  shade the viewer's holidays, not that employee's: Leave List filter, Time (AddTimesheetModal,
  EmployeeTimeReport) and Attendance (ViewEmployeeAttendanceDetailed, EditAttendance,
  AttendanceSummaryReport). This is only the shading. Leave calculation is unaffected.

Saving (including renaming) or deleting a location also clears the holiday cache, because cached
holiday lists embed the location name.

## Employee Holiday List and dashboard widget

Read-only views for every user, so staff can see which holidays apply to them.

- **Page.** Leave > Holiday List, route `/leave/holidayList` (`HolidayEmployeeListController`, Vue
  `holiday-employee-list`). It opens on the signed-in employee's location
  (`HolidayService::getLocationIdForUser`). A location picker switches to another location (that
  location plus org-wide holidays, via `includeOrgWide=true`) or to "Org Wide Holidays" (org-wide
  only, via `orgWideOnly=true`). Admin and ESS can read it.
- **Menu and screen.** Screen `Holiday List` (module `leave`, url `holidayList`, Admin and ESS read)
  and a Leave menu item `Holiday List` (level 2, `order_hint` 800, so it is last).
- **Widget.** `UpcomingHolidaysWidget.vue` on the dashboard shows the next 5 holidays for the
  employee, a `*` on a location holiday with a footnote naming the location, and a "View All" link
  to the page. It is shown only with read access to the data group `dashboard_holiday_widget`
  (Admin and ESS read), checked in `DashboardController`.
- **Lang strings** (`leave.yaml`): `holiday_list`, `upcoming_holidays`, `no_upcoming_holidays`,
  `applies_to`, `org_wide`, `view_all`, `day`, `holiday_for_location_only`.
- **Seeding.** `SchemaUpdate::apply()` also seeds the screen and its role permissions
  (`permission/screen.yaml`), the data group and its role permissions
  (`permission/data_group.yaml`), the menu item (skipped if a `Holiday List` item already exists
  under Leave) and the lang strings. Every step is idempotent, so the console command and the
  upgrader can run any number of times.

## Several locations per holiday

Add and Edit on the Holiday screen take several locations (a multi-select). Storage is unchanged:
one `ohrm_holiday` row per location, none for "all" (empty selection = one org-wide row, and
picking every location is saved as org-wide too). The admin list shows one line per holiday with
all its locations ("Indore, Pune", or "All Locations").

- **Group.** Rows with the same name, recurring flag, length and date (month-day when recurring)
  are one holiday. Edit and Delete act on the whole group, so a recurring holiday stored in two
  base years is still one holiday.
- **API.** `GET /api/v2/leave/holidays?grouped=true` returns one item per group with `ids` and
  `locations` (and no `location`); it cannot be combined with `empNumber`, `currentEmployee=true`
  or `includeOrgWide=true`. `POST`/`PUT` take `locationIds` (and `ids` on `PUT`, the rows the
  screen loaded; it must contain the URL id). Without `locationIds` the single-row `locationId`
  calls work as before. `GET /api/v2/leave/validation/holiday-date` also takes `locationIds[]` and
  `holidayId` (the whole group is left out of the check), and always needs `recurring`.
- **Checks.** The whole group is checked before anything is written, then saved in one
  transaction. A clash names the location on screen ("Pune already has a holiday on this date").
- **Lang strings** (`leave.yaml`): `holiday_location_clash`, `optional_holiday_location_clash`,
  `locations_hint`.
- **Deploy.** No schema change. After deploying the code and the rebuilt `web/dist`, run
  `php bin/console orangehrm:leave:location-holidays-schema` (adds the lang strings; safe to
  repeat), then `php bin/console cache:clear`.

## Deploy (in this order)

1. **Pre-deploy check.** Run:

   ```sql
   SELECT emp_number, COUNT(*) AS n FROM hs_hr_emp_locations GROUP BY emp_number HAVING n > 1;
   ```

   It must return no rows. An employee listed has several locations, and holiday resolution would
   use only the first. Fix those rows in Job Details before deploying.
2. **Back up the database.**
3. **Schema must exist before the new code serves requests.** The new code maps `location_id`, so
   with the code live and the schema missing, holiday and leave calls fail with SQL errors.
   - Upgrading from 5.9 or earlier: run the upgrader. The fork step runs automatically, as the last
     step of `'5.9.1'`. This is the only path that can run the schema first.
   - Instance already at 5.9.1, or the fork step failed after upstream's 5.9.1 step (the upgrader
     will not retry it): `php bin/console orangehrm:leave:location-holidays-schema`. The command
     ships with the new code, so the new code is live before the schema exists on this path.
     **Maintenance mode is required** from deploying the code until the command has run and the
     cache is cleared (step 5). It adds the column, index, foreign key, lang strings and API
     permission if missing, and is safe to run any number of times. It needs a database user that
     can ALTER.
4. **Deploy the code.** The compiled frontend (`web/dist`) is committed (commit "build: rebuild
   frontend for location holidays"), so no frontend build is needed.
5. **Clear the cache:** `php bin/console cache:clear`, then `php bin/console orm:generate-proxies`.
   With stale Doctrine metadata, `location_id` is saved as NULL (seen in dev).

## Rollback

Restore the code first, then the schema. Take a backup before doing either.

**If any location holidays exist, restore the database from backup instead.** Dropping
`location_id` removes the distinction: every location holiday becomes an org-wide holiday and
applies to all employees.

Manual schema rollback:

```sql
ALTER TABLE ohrm_holiday DROP FOREIGN KEY holiday_location_id;
ALTER TABLE ohrm_holiday DROP INDEX holiday_location_id_date;
ALTER TABLE ohrm_holiday DROP COLUMN location_id;

DELETE urdg FROM ohrm_user_role_data_group urdg
  JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name = 'apiv2_leave_holiday_date_validation';
DELETE ap FROM ohrm_api_permission ap
  JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name = 'apiv2_leave_holiday_date_validation';
DELETE FROM ohrm_data_group WHERE name = 'apiv2_leave_holiday_date_validation';
```

Rollback of the Holiday List screen, menu item and widget data group (run before the schema
rollback or on its own):

```sql
DELETE mi FROM ohrm_menu_item mi
  JOIN ohrm_screen s ON s.id = mi.screen_id
  WHERE s.action_url = 'holidayList' AND mi.menu_title = 'Holiday List';
DELETE urs FROM ohrm_user_role_screen urs
  JOIN ohrm_screen s ON s.id = urs.screen_id
  WHERE s.action_url = 'holidayList';
DELETE FROM ohrm_screen WHERE action_url = 'holidayList';

DELETE urdg FROM ohrm_user_role_data_group urdg
  JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name = 'dashboard_holiday_widget';
DELETE FROM ohrm_data_group WHERE name = 'dashboard_holiday_widget';
```

The lang strings may stay; they are unused. Then clear the cache (`php bin/console cache:clear`).

## API changes (`/api/v2/leave/holidays`)

| Call | New parameter | Meaning |
|---|---|---|
| POST, PUT `/{id}` body | `locationId: int\|null` | `null` or absent on POST = org-wide. On PUT, absent = unchanged and `null` = org-wide. Must be an existing location id. R2 and R3 give 422 on `date`. |
| GET list query | `locationId` | Only that location's holidays. |
| GET list query | `orgWideOnly=true` | Only org-wide holidays. |
| GET list query | `empNumber` | Holidays effective for that employee (org-wide plus own location). Must be accessible to the caller, else 403. |
| GET list query | `currentEmployee=true` | Same as `empNumber`, for the signed-in user. |
| GET list query | `includeOrgWide=true` | Used with `locationId`: that location's holidays plus the org-wide ones. Ignored by the other filters. Powers the Holiday List page. |
| Response | `location: {id, name} \| null` | `null` = org-wide. |

When several filters are sent: `empNumber` > `currentEmployee` > `orgWideOnly` > `locationId`. With
none, all holidays are returned, as before.

New endpoint: `GET /api/v2/leave/validation/holiday-date?date=&recurring=&locationId=&holidayId=`
returns `{"valid": bool, "reason": null|"clash", "location": {id, name}|null}`. Admin read only (API permission
seeded by the fork step). It runs the same service check as save and powers live form validation.

## Database migration

`installer/Migration/Fork/LocationHolidays/Migration.php` is the last step of the `'5.9.1'` entry in
`AppSetupUtility::MIGRATIONS_MAP`. Its `getVersion()` returns `5.9.1`, so `instance.version` stays an
upstream value. It delegates to `SchemaUpdate::apply()` (idempotent), which the console command also
uses. The lang strings (`lang-string/leave.yaml`) and the API permission (`permission/api.yaml`) are
seeded there too.

## Files

| File | Change |
|---|---|
| `installer/Migration/Fork/LocationHolidays/*` | migration, `SchemaUpdate`, lang strings, API permission |
| `installer/Util/AppSetupUtility.php` | add the step to `'5.9.1'` |
| `src/plugins/orangehrmLeavePlugin/entity/Holiday.php`, `entity/Decorator/HolidayDecorator.php` | `location` mapping, same-date and location helpers |
| `src/plugins/orangehrmLeavePlugin/Dao/HolidayDao.php` | location filters, per-employee resolution, clash queries |
| `src/plugins/orangehrmLeavePlugin/Service/HolidayService.php` | R2 and R3 check, per-employee holidays |
| `src/plugins/orangehrmLeavePlugin/WorkSchedule/BasicWorkSchedule.php` | pass `empNumber` |
| `src/plugins/orangehrmLeavePlugin/Api/HolidayAPI.php`, `Api/Model/HolidayModel.php`, `Dto/HolidaySearchFilterParams.php` | location in the API |
| `src/plugins/orangehrmLeavePlugin/Api/HolidayDateValidationAPI.php`, `config/routes.yaml` | validation endpoint |
| `src/plugins/orangehrmLeavePlugin/Command/LocationHolidaysSchemaCommand.php`, `config/LeavePluginConfiguration.php` | schema command |
| `src/plugins/orangehrmLeavePlugin/Controller/HolidayController.php`, `SaveHolidayController.php` | page props |
| `src/plugins/orangehrmAdminPlugin/Service/LocationService.php` | clear the holiday cache on location save and delete |
| `src/client/src/core/components/inputs/DateInput.vue`, `core/util/helper/holidayQuery.ts` | shading per employee |
| `src/client/src/orangehrmLeavePlugin/pages/configure/holiday/*`, `pages/LeaveAssign.vue` | location field, live validation |
| `src/plugins/orangehrmLeavePlugin/Controller/HolidayEmployeeListController.php`, `config/routes.yaml` | Holiday List page |
| `src/plugins/orangehrmLeavePlugin/Service/HolidayService.php` | `getLocationIdForUser` |
| `src/plugins/orangehrmDashboardPlugin/Controller/DashboardController.php` | widget data group check |
| `src/client/src/orangehrmLeavePlugin/pages/holiday/HolidayEmployeeList.vue`, `index.ts` | Holiday List page |
| `src/client/src/orangehrmDashboardPlugin/components/UpcomingHolidaysWidget.vue`, `util/upcomingHolidays.ts`, `pages/ViewDashboard.vue` | dashboard widget |
| `web/dist/*` | rebuilt frontend |
| tests and fixtures under `orangehrmLeavePlugin/test` and `orangehrmAdminPlugin/test` | coverage |

## Re-applying on an upstream upgrade

1. Merge or rebase upstream. Likely conflicts: `HolidayDao`, `HolidayService`, `HolidayAPI`,
   `DateInput.vue` and the holiday pages.
2. `AppSetupUtility::MIGRATIONS_MAP`: keep the fork migration inside the `'5.9.1'` array, after the
   client credentials step. Do not move or drop it, because a fresh install needs it.
3. Run `./src/vendor/bin/phpunit --testsuite Leave` and `--testsuite Admin`, then rebuild and commit
   `web/dist`.
4. The repository `.gitignore` ignores `*.md`, so this file is tracked with `git add -f`.
