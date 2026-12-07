# Fork patch: leave policy (optional holidays)

Not part of upstream OrangeHRM. This release has only the optional holiday list. The leave policy rules
(casual leave limits, birthday / anniversary dates, work anniversary, "Optional Holiday leave only on a
declared optional holiday") and the marriage anniversary field are on branch `feat/leave-policy-rules`,
on hold. Until they are released, the "Optional Holiday" leave type can still be taken on any day.

## Optional holidays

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
- The employee **Holiday List** page shows them in the same list, with "Optional" in the
  Full Day / Half Day column.
- API `/api/v2/leave/optional-holidays`: Admin can list, get, create, update and delete; ESS can read.
  Filters work as for holidays: `fromDate`, `toDate`, `locationId`, `orgWideOnly`, `includeOrgWide`
  and `currentEmployee`.

## Deploy

1. **Back up the database.**
2. **Deploy the code, then create the schema.** The instance is already at 5.9.1, so the upgrader will
   not run the fork step:
   `php bin/console orangehrm:leave:leave-policy-schema`. It adds the table, the screens, the menu item,
   the API permission and the lang strings, each only if missing, so it is safe to run again. It needs
   a database user that can CREATE and ALTER. (Upgrading from 5.9 or earlier: the upgrader runs it as
   the last step of `'5.9.1'`.)
3. **Proxies and cache** (new entity): `php bin/console orm:generate-proxies`, then
   `php bin/console cache:clear`.

No existing table is changed. Only the new pages, the new API and the Holiday List use the new table,
so run step 2 right after the code is deployed.

The compiled frontend (`web/dist`) is committed, so no frontend build is needed.

## Rollback

Restore the code first, then:

```sql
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
```

The lang strings may stay. Then clear the cache.

## Files

- Migration: `installer/Migration/Fork/LeavePolicy/` (`Migration.php`, `SchemaUpdate.php`,
  `permission/`, `lang-string/`), registered in `installer/Util/AppSetupUtility.php` (`'5.9.1'`).
- `entity/OptionalHoliday.php` (+ decorator), `Dao/OptionalHolidayDao.php`,
  `Service/OptionalHolidayService.php`, `Api/OptionalHolidayAPI.php` (+ model, filter params),
  `Controller/OptionalHolidayController.php`, `Controller/SaveOptionalHolidayController.php`,
  `Menu/OptionalHolidayMenuConfigurator.php`, routes in `config/routes.yaml`, service and command in
  `config/LeavePluginConfiguration.php`, `Command/LeavePolicySchemaCommand.php`.
- Frontend: `src/client/src/orangehrmLeavePlugin/pages/configure/optionalHoliday/`,
  `pages/holiday/HolidayEmployeeList.vue`, `index.ts`.

## Re-applying on an upstream upgrade

Keep the service registration. Move the `LeavePolicy` migration to the new top version's entry in
`MIGRATIONS_MAP`, after `Webhooks`.
