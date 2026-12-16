# Fork patch: WFO (Work-From-Office compliance)

Not part of upstream OrangeHRM. The `wfo` module tracks whether employees come to the office as often
as their WFO policy requires. Design: `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md`.
Code: `src/plugins/orangehrmWfoPlugin/`.

## Why a separate module

- Its own `ohrm_module` row (`wfo`), so **Admin → Configuration → Modules** can switch it off. It
  starts **disabled** (status 0).
- Two dynamic user roles, `WfoHr` and `WfoViewer` (`is_assignable = 0`, `is_predefined = 1`). They are
  never assigned on a user; later steps compute them from `ohrm_wfo_role_rule`.

## Schema (step 1)

All tables are prefixed `ohrm_wfo_`. Rules:

- Status and enum-like columns are `VARCHAR(16)` with entity class constants, never ENUM.
- Every user FK (`created_by`, `updated_by`, `user_id`) is nullable with `ON DELETE SET NULL`.
- `emp_number` FKs to `hs_hr_employee` use `ON DELETE CASCADE`.
- Snapshot columns have no FK.
- "Audit columns" = `created_by`, `created_at`, `updated_by`, `updated_at`. Timestamps are UTC.

| Table | Content |
|---|---|
| `ohrm_wfo_setting` | Versioned evaluation settings (`name`, `value`, `effective_from`), audit. Unique (`name`, `effective_from`) |
| `ohrm_wfo_role_rule` | `role` (`HR`/`VIEWER`), `rule_type` (`SUBUNIT`/`JOB_TITLE`/`USER`), `ref_id`, audit. Unique (`role`, `rule_type`, `ref_id`) |
| `ohrm_wfo_policy` | `name` (unique), `description`, `is_active`, audit |
| `ohrm_wfo_policy_version` | `policy_id` (CASCADE), `effective_from`, `period`, `schedule_type`, `required_days`, audit. Unique (`policy_id`, `effective_from`) |
| `ohrm_wfo_job_title_default` | `job_title_id` (PK, CASCADE), `policy_id` (RESTRICT) |
| `ohrm_wfo_assignment` | emp, `policy_id` (NULL = Exempt, RESTRICT), `effective_from`, audit. Unique (emp, `effective_from`) |
| `ohrm_wfo_schedule` | emp, `effective_from`, `weekdays` (bit 0 = Monday), audit. Unique (emp, `effective_from`) |
| `ohrm_wfo_client_posting` | emp, `from_date`, `to_date` (NULL = open), `client_name`, `note`, audit |
| `ohrm_wfo_module_log` | `status`, `changed_at` (UTC) |
| `ohrm_wfo_history` | `entity`, `entity_id`, emp (NULL), `action`, `old_value`/`new_value` (JSON), `user_id`, `created_at` |
| `ohrm_wfo_day_result` | emp, `date`, `policy_version_id` (SET NULL), `expected`, `status`, `reason`, `present_source`, `web_punch_only`, `device_in`/`device_out`, make-up and window dates, `flag_no_approval`, `is_final`, snapshots (no FK), `evaluated_at`. Unique (emp, `date`); indexes (`date`, `status`), (`date`, `location_id`) |
| `ohrm_wfo_period_result` | emp, `period_start`, `period_end`, `policy_version_id` (SET NULL), counts (`required`, `achieved`, `excused`, `made_up`, `open_misses`, `violations`, `no_approval_flags`), `coverage`, `pace`, `status`, `is_final`, snapshots (no FK), `evaluated_at`. Unique (emp, `period_start`) |
| `ohrm_wfo_correction` | emp, `date`, `present`, `reason`, audit. Unique (emp, `date`) |
| `ohrm_wfo_employment_gap` | emp, `terminated_on`, `reactivated_on` (NULL = still terminated) |
| `ohrm_wfo_assignment_rule` | `sort_order`, `policy_id` (NULL = Exempt, RESTRICT), `subunit_ids`, `include_children`, `job_title_mode` (`ANY`/`ONLY`/`EXCEPT`), `job_title_ids`, `location_ids`, `emp_status_ids` (JSON int lists; empty = any), audit |

Policy FKs are RESTRICT: a policy in use is deactivated, not deleted (SET NULL on an assignment would
silently make the employee Exempt).

## Seeds

- `ohrm_module` `wfo` (status 0); roles `WfoHr`, `WfoViewer`; `ohrm_i18n_group` `wfo` (before the lang
  strings).
- Data groups `apiv2_wfo_*` with their API permissions (`permission/api.yaml`) and screens
  (`permission/screen.yaml`). A re-run adds what the yaml grants to an existing role row (flags are only
  added, never removed), so a grant added later reaches installed systems.
- Menu: side panel **WFO** (My WFO, Schedules, Needs Setup, HR Team) and **Admin → Configuration →
  WFO Policies / WFO Settings**.
- `ohrm_wfo_setting` defaults (`effective_from` 1970-01-01): `makeup_weeks` 2, `allow_makeup_before` 0,
  `settling_work_days` 2, `half_day_excuses` 0.
- `hs_hr_config`: `wfo.go_live_date` (empty), `wfo.exception_backdate_days` 7, `wfo.attachment_max_mb` 5,
  `wfo.hometown_visibility` `link`, `wfo.hometown_warn_days` 30, `wfo.block_min_days` 5,
  `wfo.block_plan_deadline_days` 14, `wfo.presence_sources` `["essl"]` (seeded only when missing).
- Once (guard `wfo.assignment_rules_migrated`): each policy's job-title defaults become one assignment rule
  `ONLY [titles] → policy`, in policy-name order. `ohrm_wfo_job_title_default` is kept but no longer used.
- Policies `Standard`, `Managers`, `Remote – quarterly block`: inactive, no versions.

## Deploy

1. **Back up the database.**
2. **Create the schema with the new code before it serves traffic.** The instance is already at 5.9.1, so the upgrader will
   not run the fork step: `php bin/console orangehrm:wfo:schema`. Every piece is checked before it is
   added, so it is safe to run again. It needs a database user that can CREATE and ALTER. (Upgrading
   from 5.9 or earlier: the upgrader runs it as the last step of `'5.9.1'`.)
   Run it from the new release (e.g. its directory, or in maintenance mode) before switching traffic to it. Until the
   tables exist, the WfoHr/WfoViewer roles are not granted to anyone.
3. `php bin/console cache:clear`.
4. Install a fresh `src/vendor` (a `git pull` + `composer install` can skip packages) and rebuild the
   frontend (`yarn build` in `src/client`).
   **WFO libraries:** the plugin has its own `composer.json` (PhpSpreadsheet, for the schedule upload),
   kept out of OrangeHRM's main one. Run `composer install --no-dev` in `src/plugins/orangehrmWfoPlugin`
   (as `www-data`). It needs the PHP `mbstring` extension: production lacks it, so install
   `php8.2-mbstring` and reload `php8.2-fpm` first. Without these libraries only the upload and its
   template fail; the rest of the application is unaffected.
5. Enable the module (Admin -> Configuration -> Modules) with a **future** go-live date
   (`wfo.go_live_date`), then an Admin creates the first HR rule (bootstrap) and HR takes over.
6. Menus are cached per session: users see the WFO menu after logging in again.

Test DB note: the test DB is a dump of the test-env source DB. After schema changes run
`php bin/console orangehrm:wfo:schema` against the source DB, then
`php devTools/core/console.php instance:create-test-db`.

## Step 1 behaviour (setup only)

Step 1 only records who is expected to come in; nothing is evaluated yet.

- Admin configures: module switch, `/settings`, `/policies` (+ versions), `/job-title-defaults`, VIEWER
  role rules.
- HR operates (`WfoHr`): assignments (policy or Exempt), weekday schedules, client postings, HR role
  rules, the Needs Setup list. A `WfoHr` user cannot change their own assignment, schedule or posting
  (403).
- Effective dates must be period starts (Monday / 1st / quarter start); an employee's first assignment
  may instead start on their joining date or the go-live date.
- Dates are local (`Asia/Kolkata`, `WfoClock`); timestamps are stored in UTC.
- Assignment rules and the **default policy** ("Everyone else": a policy, Exempt or none,
  `wfo.default_policy`) are edited on WFO > Bulk Assignments, next to Apply Rules, by `WfoHr` (the API also
  lets Admin edit them). WFO Policies only marks the default; it can't be deactivated or deleted while it is
  the default. In the rule dialog, once sub-units are chosen, the job titles listed are those mapped to them
  (`ohrm_job_title_subunit`, sub-units under them too when included) and those used everywhere; the rule's own
  job titles stay listed. While the module is on, every new employee (Add Employee, PIM API, CSV import) gets
  the first matching rule's policy, else the default policy, from their joined date (else today), moved to the
  go-live date or the policy's first version if later. History marks it `"source": "rule"` (with `ruleId`) or
  `"source": "default"`. On Add Employee, a `WfoHr` user picks the policy instead
  (pre-filled with the default; `"source": "add_employee"`). No WFO field appears in PIM after creation;
  later changes are made in WFO > Employee Policies. Edits to existing employees assign nothing.
- Schedule upload (WFO > Schedules, `WfoHr` only): a .xlsx (first sheet; formulas are not calculated, their
  saved value is used; zip-bomb guard of 20 MB unpacked) or .csv (at most 2 MB, 2,000 rows) with columns Employee
  Id, Policy (name or `Exempt`), Weekdays, Client, Client from, Client to, Effective from. `POST
  /api/v2/wfo/schedule-uploads` checks every row by running it through the assignment, schedule and posting
  services in a transaction that is rolled back; the file waits in the cache for an hour, for its uploader
  only. `PUT` checks every row again and saves each valid row (all or nothing per row); with rows in error it
  needs `saveValidRows: true`. Each change is audited as usual, plus one `schedule_upload` / `UPLOAD` entry.
  The template (`/wfo/export/schedule-template.xlsx`, WfoHr checked in the controller) has text-formatted
  columns and a Policy dropdown of the active policies and Exempt.
  Not yet: the block start column (block plans come later).
- Bulk assign is one-time: each run is stored (`ohrm_wfo_bulk_assignment`, its skips, and
  `ohrm_wfo_history.bulk_assignment_id`) and listed on Bulk Assignments; it is not a standing rule.
- Office presence: Admin chooses the **office presence sources** on WFO Settings (`wfo.presence_sources`,
  JSON list of attendance source keys, default `["essl"]`; only sources marked office presence can be chosen,
  `PUT /settings` refuses others with 422 and keeps the list when `presenceSources` is left out). Needs
  Setup's "Not seen by an office presence source" means no record ever punched in or out from one of them
  (`AttendanceQueryService::getEmpNumbersWithRecordsFromSources`, whatever the module status); punch notes
  no longer matter. While none of the chosen sources is active (its module off), that reason is not given,
  `meta.presenceSourceActive` is false and both pages show a banner. The list is current-only (not dated);
  changes are in the settings history.
- WFO data of a purged employee is destroyed and included in the GDPR access export
  (`orangehrmMaintenancePlugin/config/gdpr_*_employee_strategy`); user FKs become NULL.

## Roles

| Role | Who | Can |
|---|---|---|
| `WfoHr` | Users matched by an HR rule in `ohrm_wfo_role_rule` (sub-unit, job title or user) | Operate setup data |
| `WfoViewer` | Users matched by a VIEWER rule | Read-only views |
| Admin | OrangeHRM Admin role | Configure; may add HR rules **while no active user is `WfoHr`** (bootstrap) |

The last HR rule cannot be removed. Roles are computed per request, never assigned on a user.

## Extra endpoints

- `GET /api/v2/wfo/lookups`: WFO-owned lookups (job titles, sub-units, employment statuses, locations) so HR and
  Admin need no access to the core PIM/Admin lookup APIs.
- `GET /api/v2/wfo/employees`: employee picker (filters: name/ID, sub-unit, job title, status, location) for WFO roles.

## Rollback

Restore the code first, then (FK-safe order):

```sql
DROP TABLE IF EXISTS ohrm_wfo_assignment_rule, ohrm_wfo_day_result, ohrm_wfo_period_result, ohrm_wfo_correction,
  ohrm_wfo_employment_gap, ohrm_wfo_history, ohrm_wfo_bulk_assignment_skip, ohrm_wfo_bulk_assignment,
  ohrm_wfo_module_log, ohrm_wfo_client_posting, ohrm_wfo_schedule,
  ohrm_wfo_assignment, ohrm_wfo_job_title_default, ohrm_wfo_policy_version, ohrm_wfo_policy,
  ohrm_wfo_role_rule, ohrm_wfo_setting;

-- Menu items (children first), then screens and their permissions
DELETE FROM ohrm_menu_item WHERE menu_title IN ('WFO Policies', 'WFO Settings')
  AND screen_id IN (SELECT id FROM ohrm_screen WHERE module_id = (SELECT id FROM ohrm_module WHERE name = 'wfo'));
DELETE child FROM ohrm_menu_item child JOIN ohrm_menu_item parent ON parent.id = child.parent_id
  WHERE parent.menu_title = 'WFO' AND parent.level = 1;
DELETE FROM ohrm_menu_item WHERE menu_title = 'WFO' AND level = 1;
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id
  JOIN ohrm_module m ON m.id = s.module_id WHERE m.name = 'wfo';
DELETE s FROM ohrm_screen s JOIN ohrm_module m ON m.id = s.module_id WHERE m.name = 'wfo';

-- Data groups and their permissions
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name LIKE 'apiv2\_wfo\_%';
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name LIKE 'apiv2\_wfo\_%';
DELETE FROM ohrm_data_group WHERE name LIKE 'apiv2\_wfo\_%';

-- Roles (any permission still pointing at them), then the module
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id
  WHERE ur.name IN ('WfoHr', 'WfoViewer');
DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_user_role ur ON ur.id = urs.user_role_id
  WHERE ur.name IN ('WfoHr', 'WfoViewer');
DELETE FROM ohrm_user_role WHERE name IN ('WfoHr', 'WfoViewer');
DELETE FROM ohrm_module WHERE name = 'wfo';

-- Lang strings, their translations, the group
DELETE t FROM ohrm_i18n_translate t JOIN ohrm_i18n_lang_string l ON l.id = t.lang_string_id
  JOIN ohrm_i18n_group g ON g.id = l.group_id WHERE g.name = 'wfo';
DELETE l FROM ohrm_i18n_lang_string l JOIN ohrm_i18n_group g ON g.id = l.group_id WHERE g.name = 'wfo';
DELETE FROM ohrm_i18n_group WHERE name = 'wfo';

DELETE FROM hs_hr_config WHERE name LIKE 'wfo.%';
```

Then `php bin/console cache:clear`. Users who are logged in keep the cached menu until they log in
again.

Rollback rehearsed on 2026-12-13 against a scratch copy of the test database: the SQL above ran without errors and
removed all 10 WFO tables, the module, 2 roles, 6 screens, the WFO menu items, 12 data groups with their API
permissions, the lang strings and `wfo.*` config, leaving the other core rows and tables unchanged. Running
`SchemaUpdate` (`orangehrm:wfo:schema`) afterwards restored everything, and a second run changed nothing.
Added since that rehearsal: the bulk-run tables `ohrm_wfo_bulk_assignment` and `ohrm_wfo_bulk_assignment_skip`
(dropped above, after `ohrm_wfo_history`, whose `bulk_assignment_id` points at them), the
`WFO Bulk Assignments` screen, the `apiv2_wfo_bulk_assignments` data group and the `wfo.default_policy` config
(all removed by the module-wide statements above).
Added later: `ohrm_wfo_assignment_rule` (dropped above, before `ohrm_wfo_policy`), the data groups
`apiv2_wfo_assignment_rules` and `apiv2_wfo_assignment_rules_apply`, and the `wfo.assignment_rules_migrated` config
(removed by the `apiv2\_wfo\_%` and `wfo.%` statements above).

To roll back only the assignment rules (keeping the rest of WFO), restore the code first, then:

```sql
DROP TABLE IF EXISTS ohrm_wfo_assignment_rule;
DELETE urdg FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id
  WHERE dg.name IN ('apiv2_wfo_assignment_rules', 'apiv2_wfo_assignment_rules_apply');
DELETE ap FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id
  WHERE dg.name IN ('apiv2_wfo_assignment_rules', 'apiv2_wfo_assignment_rules_apply');
DELETE FROM ohrm_data_group WHERE name IN ('apiv2_wfo_assignment_rules', 'apiv2_wfo_assignment_rules_apply');
DELETE FROM hs_hr_config WHERE name = 'wfo.assignment_rules_migrated';
```

`ohrm_wfo_job_title_default` still holds the job-title defaults, so the older code finds them unchanged.

## Files

- Migration: `installer/Migration/Fork/Wfo/` (`Migration.php`, `SchemaUpdate.php`, `permission/`,
  `lang-string/`), registered in `installer/Util/AppSetupUtility.php` (`'5.9.1'`).
- Plugin: `src/plugins/orangehrmWfoPlugin/` (`config/WfoPluginConfiguration.php` registers the
  `WfoClock` service and `Command/WfoSchemaCommand.php`; `Menu/WfoAdminConfigurationMenuConfigurator.php`).
- New-employee hook: `Subscriber/WfoNewEmployeeSubscriber.php` (Doctrine `postPersist` on `Employee` marks
  it new; PIM's `EMPLOYEE_SAVED`/`EMPLOYEE_ADDED` then assigns) and `Service/WfoNewEmployees.php`.
- Patched core files (marked `Fork patch (WFO)`): `src/lib/framework/Services.php` (service ids),
  `orangehrmPimPlugin/Api/EmployeeAPI.php` (`wfoPolicyId`/`wfoExempt` on create),
  `orangehrmPimPlugin/Controller/SaveEmployeeController.php` (`wfo-choices` prop),
  `src/client/src/orangehrmPimPlugin/pages/employee/SaveEmployee.vue` (WFO Policy field).

## Re-applying on an upstream upgrade

Move the `Wfo` migration to the new top version's entry in `MIGRATIONS_MAP`, after
`AttendanceDeviceImport`.
