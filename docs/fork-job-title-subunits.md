# Fork patch: job titles by sub unit

## What and why

A job title can be limited to the sub units it is used in (Admin > Job > Job Titles, "Sub Units").
Policies (e.g. WFO) are set per sub unit and job title, so the pairs employees have must be real ones.

The Job Titles list shows each title's sub units ("All" when it has none) and can be filtered by sub
unit (the titles used there and those used everywhere).

### Rules

- A job title with no sub units is used everywhere. This is every job title after deploying, so
  nothing changes until an Admin sets sub units.
- A job title is used only in the sub units linked to it, exactly: units nested under a linked unit
  are not included (this org's structure is flat; link nested units directly if any are added).
- PIM > Job: Sub Unit comes first. Job Title stays disabled until a sub unit is chosen, then lists the
  titles used there (plus the one already chosen). Changing the sub unit clears a job title not used
  there. Saving a **new** pair that is not allowed is refused, in the page and by
  `PUT /api/v2/pim/employees/{empNumber}/job-details` (422 on `jobTitleId`).
- A pair an employee already has is kept even if not allowed: saving the Job tab without changing job
  title or sub unit still works. Edit Job Title lists those employees ("Employees with this job title
  in other sub units", Admin only), with links to their Job tab.
- Only the Job tab and its API check pairs. Add Employee and the PIM CSV import set no job title or
  sub unit, so they need no check.

## Deploy (in this order)

1. **Back up the database.**
2. Deploy the code. The compiled frontend (`web/dist`) is committed.
3. **Schema:** the instance is already at 5.9.1, so run
   `php bin/console orangehrm:admin:job-title-subunits-schema` (safe to run again). It creates
   `ohrm_job_title_subunit` and the lang strings. Until it has run, Edit Job Title and the Job tab fail
   with SQL errors, so run it right after deploying (or in maintenance mode). Upgrading from 5.9 or
   earlier: the upgrader runs it as the last step of `'5.9.1'`.
4. `php bin/console cache:clear`, then `php bin/console orm:generate-proxies`.

## Rollback

Restore the code first, then:

```sql
DROP TABLE ohrm_job_title_subunit;
```

The lang strings can stay (unused).

## API changes

- `POST`/`PUT /api/v2/admin/job-titles[/{id}]`: optional `subunitIds` (array of sub unit ids; empty
  for every sub unit). Omitted on `PUT`, the job title's sub units are kept, so other API clients
  are unaffected.
- `GET /api/v2/admin/job-titles`: optional `subunitId` (titles used in it, and those with no sub
  units); `meta.subunits` maps the listed job title ids to their sub units (`[{id, name}]`); titles
  used everywhere are left out. Upstream's `GetAll` test cases need that key in `meta`.
- `GET /api/v2/admin/job-titles/{id}`: `meta.subunits` (`[{id, name}]`). ESS users can call this, so
  it carries no employee data.
- `PUT /api/v2/pim/employees/{empNumber}/job-details`: refuses a new pair that is not allowed.

## Files

- `installer/Migration/Fork/JobTitleSubunits/` (migration, `SchemaUpdate`, lang strings `admin`,
  `pim`), `installer/Util/AppSetupUtility.php` (`'5.9.1'` entry)
- Admin: `entity/JobTitleSubunit.php`, `Dao/JobTitleSubunitDao.php`, `Command/JobTitleSubunitsSchemaCommand.php`;
  patched `Api/JobTitleAPI.php`, `Dao/JobTitleDao.php`, `Dto/JobTitleSearchFilterParams.php`, `Service/JobTitleService.php`, `Controller/SaveJobTitleController.php`,
  `config/AdminPluginConfiguration.php`
- PIM: patched `Api/EmployeeJobDetailAPI.php`, `Controller/EmployeeJobController.php`
- Frontend: `orangehrmAdminPlugin/components/JobTitleSubunitsInput.vue`; patched
  `orangehrmAdminPlugin/pages/jobTitle/JobTitle.vue`, `SaveJobTitle.vue`, `EditJobTitle.vue`,
  `orangehrmPimPlugin/pages/employee/EmployeeJob.vue`
- Tests: `JobTitleSubunitDaoTest`, `JobTitleAPITest` (cases), `EmployeeJobDetailSubunitGuardTest`,
  `EmployeeJob.spec.ts`, `JobTitle.spec.ts`

## Re-applying on an upstream upgrade

Re-apply the patched files above (each change is marked `Fork patch (job title sub-units)`). Upstream's
`JobTitleAPITest` GetOne cases need `meta: {subunits: []}`.
