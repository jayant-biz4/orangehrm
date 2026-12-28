# WFO Schedules Redesign Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn the single WFO Schedules page into three tabs:
- **Set schedule:** HR sets office days for one or many employees at once.
- **Uploads:** each Excel upload is scoped to a location + sub-unit, kept as a record with its original file, and listed with Current/Upcoming/Replaced status and a detail view.
- **Client postings:** HR marks employees as posted to a client location for a date range (exempt in that range).

Also add a "Download current schedule (Excel)" export.

**Architecture:**
- `ohrm_wfo_schedule` gains `upload_id` + `remark`, so every schedule row records its source.
- A new `ohrm_wfo_schedule_upload` table holds one row per saved upload, with its scope, effective date, row results (JSON) and the name of the stored file.
- Files go to a directory outside the web root's reach, behind an HR-only download controller.
- Bulk set reuses `ScheduleService::save()` per employee with a dry-run check, the same way the upload does.
- Client postings keep their table. The list becomes cross-employee and the end date becomes required.
- The engine is unchanged: posted days are already not obliged (`WfoEngine.php:92-110`).

**Tech Stack:** PHP 8.2, Doctrine/DBAL 3, PhpSpreadsheet (plugin-local, `WfoLibraries::load()`), Vue 3 Options API + oxd, PHPUnit, Jest.

**Design:** mockups at https://claude.ai/artifact/TMrg2o9NXhuhnsGSwQDk4C, artboards "Schedules: Set schedule tab", "Schedules: Uploads tab", "Schedules: upload detail". The user's decisions (2026-12-17) are binding:
1. The Set schedule tab sets office days for one or more employees and overwrites whatever an earlier upload or edit set. Changes are recorded through a remark plus history.
2. The Uploads tab lists every upload and clearly marks the ones in force. Several uploads can be current at once, one per location + sub-unit. No overlap or duplicates. Clicking a row opens the detail.
3. Each upload is scoped to a location + sub-unit chosen at upload time, and every employee in the file must be in that scope. When scopes nest, the narrower sub-unit wins.
4. A new upload for the same scope replaces the old one. Employees missing from the new file keep their old days. Each employee's schedule records its source.
5. Uploads and edits carry equal weight: whichever is effective latest wins.
6. The file does not set policy. It is validated against the policy. The template is pre-built per person from the scope's employees and their policy.
7. There's no per-row download, just one "current schedule" Excel with location, sub-unit, job title and similar columns for filtering.
8. Existing schedules have no upload record; the list starts with the next upload.
9. The client columns are dropped from the file. Client postings: HR marks an employee as posted to a client location with a start and end date; the employee is exempt in that range.
10. Original files are kept in a directory on disk. Nothing elaborate.

**Branch:** `feat/wfo-evaluation` (HEAD `8b1cfc6b3`). This runs before the step 4 plan. Mobile is out of scope. **Do not deploy to the test server** until the user says so (a demo is running on it).

**Survey:** `/private/tmp/claude-503/s/733903334263/scratchpad/sched-survey.md` has file paths, line numbers and signatures for everything named below. Implementers read it first.

## Global Constraints

- GPL header on new PHP/Vue files. Mark changes to upstream files with `Fork patch (WFO)`. Run `php-cs-fix` before every commit. Get dates through `WfoClock`. One PHP test run at a time (shared DB).
- Schema changes go only in `installer/Migration/Fork/Wfo/SchemaUpdate.php`, idempotently (`tableExists`/`columnExists`, FKs by name). They must pass `SchemaUpdateTest::testApplyTwiceIsIdempotent`.
- Lang strings go in `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`, group `wfo`. Values must be unique across all installer lang yaml files. A changed label for an existing unitId goes through `renameChangedLangStrings`. Mirror new keys in `src/client/src/orangehrmWfoPlugin/util/__tests__/helpers/wfoLang.ts`.
- HR only (WfoHr role) for every new endpoint and file controller. Add data groups in `permission/api.yaml`. The uploads group gains `read: true`. Viewers get read only where they already have it today (schedules).
- Schedule writes go through `ScheduleService::save()` (employee lock, policy check, history, Monday rule). Run `evaluateAfterWrite` once per batch, after commit.
- A 422 carries the specific message in `error.message`.
- oxd components and existing OrangeHRM classes first. Page roots and dialogs get the `wfo-root` class.
- Never put the test schedule files with real Employee Ids into git.

## Decisions (rulings, binding)

1. **Schedule source columns.** Add to `ohrm_wfo_schedule`:
   - `upload_id INT NULL` (FK → `ohrm_wfo_schedule_upload.id`, ON DELETE SET NULL);
   - `remark VARCHAR(255) NULL`.

   Source: `upload_id` set → upload. Otherwise `created_by`/`updated_by` set and `remark` set → edit. Neither (legacy rows) → "Earlier setup".

   `ScheduleService::save()` becomes `save(int $empNumber, array $weekdays, DateTimeInterface $effectiveFrom, ?string $remark = null, ?WfoScheduleUpload $upload = null): WfoSchedule`. A same-date replace overwrites `remark` and `upload_id` too. The history snapshot adds `remark` and `uploadId`.
2. **Upload table** `ohrm_wfo_schedule_upload` (entity `WfoScheduleUpload`, audit columns via `createWithAuditColumns`):
   - `id`;
   - `location_id INT NOT NULL` (FK `ohrm_location`, RESTRICT);
   - `subunit_id INT NOT NULL` (FK `ohrm_subunit`, RESTRICT; the root sub-unit means "all sub-units");
   - `effective_from DATE NOT NULL` (a Monday);
   - `file_name VARCHAR(100)`, `stored_name CHAR(36)` (a random UUID; no extension in the path);
   - `row_count`, `saved_count`, `failed_count SMALLINT`;
   - `rows JSON`: a list of `{line, employeeId, empNumber|null, name|null, weekdays: string[]|null, error: string|null}`.

   Index on `(location_id, subunit_id, effective_from)`.
3. **Effective date per upload, not per row.** The upload form takes `effectiveFrom` (a Monday). The file has no Effective from column.
4. **File columns.**
   - Required: `Employee Id` and `Weekdays`.
   - Accepted and ignored (informational, written by the template): `Name`, `Location`, `Sub-unit`, `Job title`, `Policy`, `Office days needed`, `Current office days`.
   - Any other header, including `Client`, `Client from`, `Client to` and `Effective from`, is refused with "Unknown column '<x>'. Use the template's columns".
   - Blank Weekdays → row error "Weekdays is required". A duplicate Employee Id in the file → both rows error "Employee Id appears more than once in the file".
5. **Scope check per row:**
   - The employee is current.
   - Some row of `hs_hr_emp_locations` = the upload's location.
   - Their sub-unit is in the scope sub-unit's subtree (lft/rgt; reuse `WfoLookupDao::getCurrentEmpNumbersMatching(['locationIds'=>[L],'subunitIds'=>[S]])`).

   Otherwise the row errors "Not in <Location> · <Sub-unit>".
6. **Narrower wins.** A row errors "Covered by the <Location> · <Sub-unit> upload" when an upload exists with the same location, a sub-unit strictly inside S's subtree that contains the employee's sub-unit, and `effective_from <=` this upload's effective date. Once a narrower scope has uploaded, it controls its people from then on.

   Uploads in a different location are not checked against each other (an employee with two locations can be set by either). Last write wins, and the detail view shows it.
7. **Upload status**, derived and never stored. Group by `(location_id, subunit_id)` and order by `effective_from`, then `id`:
   - Upcoming: `effective_from > today`.
   - Current: the last with `effective_from <= today`.
   - Replaced: all earlier ones, labelled "Replaced <next effective_from>".
8. **Check then save** (keeps the current two-step flow and the cache token):
   - `POST /api/v2/wfo/schedule-uploads` with body `{file, locationId, subunitId, effectiveFrom}` → dry-run result with `uploadId` (the cache token).
   - `PUT` with `{uploadId, saveValidRows}` → saves. On save:
     - write the file to storage;
     - insert the upload row;
     - run each valid row through `ScheduleService::save(emp, weekdays, effectiveFrom, null, $upload)` in its own transaction (as `runRow` does now; the policy and client branches go);
     - store the row results;
     - write one history row (`schedule_upload`, entity_id = upload id).

   If the storage write fails, nothing is saved (500 with "Couldn't store the file").
9. **File storage:** a new `ScheduleFileStore` service.
   - Directory: `Config::get(Config::SRC_DIR) . '/wfo-uploads'`, created on first use (0750), with an `.htaccess` (`Require all denied` + `Deny from all`) and an empty `index.html` written alongside.
   - Each file is named by `stored_name` with no extension. Add `src/wfo-uploads/` to `.gitignore`.
   - Methods: `store(string $content): string` (returns the UUID), `read(string $storedName): ?string`.
   - Served only by `GET /wfo/export/schedule-uploads/{id}/file` (HR only), with the original `file_name` as the download name.
10. **Template, per scope:** `GET /wfo/export/schedule-template.xlsx?locationId=&subunitId=&effectiveFrom=`. All three are required (otherwise 400).
    - One row per in-scope current employee not covered by a narrower upload (ruling 6), sorted by name.
    - Columns: `Employee Id, Name, Job title, Sub-unit, Policy, Office days needed, Current office days, Weekdays`.
    - `Policy` and `Office days needed` are the policy version on `effectiveFrom`: name and `required_days` for FIXED; "Exempt" / "Flexible" / "Block" with an empty needed count otherwise.
    - `Weekdays` is pre-filled with the current office days (e.g. `Tue,Thu`). The informational columns are greyed and locked; Weekdays stays editable. Drop the old Policies sheet and DataValidation.
11. **Upload list and detail APIs:**
    - `GET /api/v2/wfo/schedule-uploads?status=active|all&limit&offset`. `active` = Current + Upcoming. Each row has `{id, location{id,name}, subunit{id,name}, effectiveFrom, status, replacedOn|null, rowCount, savedCount, failedCount, fileName, uploadedBy{empNumber|null,name}, uploadedAt}`, newest first.
    - `GET /api/v2/wfo/schedule-uploads/{id}` → the header plus `rows`, each with `now`:
      - `IN_FORCE`: the employee's latest schedule row overall is this upload's row and starts on or before today.
      - `STARTS`: the same, but it starts later.
      - `CHANGED_BY_EDIT`: a later or same-date row exists without `upload_id`; carries `{effectiveFrom, by}`.
      - `CHANGED_BY_UPLOAD`: such a row with another `upload_id`; carries `{uploadId, scope}`.
      - `NOT_SAVED`: the row had an error; carries the error text.
    - Plus `counts` per `now` value.
12. **Set schedule, employee list:** `GET /api/v2/wfo/schedule-employees?locationId&subunitId&jobTitleId&empNumber&notSetOnly`.
    - Current employees, unpaginated, sorted by last then first name, capped at 1000 (a 1001st → 422 "Narrow the filters").
    - Row: `{empNumber, employeeId, name, jobTitle, subunit, locations: string[], policy: {name, type: FIXED|FLEX|BLOCK|EXEMPT|NONE, requiredDays|null}, weekdays: string[], effectiveFrom|null, source: {type: UPLOAD|EDIT|EARLIER|NONE, uploadId|null, date|null, by|null, remark|null}}`.
    - `notSetOnly` = no schedule row in force today.
13. **Set schedule, bulk save:** `POST /api/v2/wfo/schedules/bulk` with body `{empNumbers: int[1..1000], weekdays: string[], effectiveFrom (Monday), remark (required, 1..255), dryRun: bool}`.
    - Per employee: `ScheduleService::save(..., $remark)` in its own transaction (rolled back when `dryRun`). Catch `InvalidParamException`, `ForbiddenException` and `WfoEmployeeLockedException` and turn them into skip reasons.
    - Response `{saved: [{empNumber,name}], skipped: [{empNumber, name, reason}]}`. `evaluateAfterWrite(saved)` once, when not dry-run.
    - The UI runs `dryRun` first; if anyone would be skipped it shows them and the button reads "Save for N of M".
    - HR's own record → skipped with `AssignmentService::SELF_CHANGE_MESSAGE`.
14. **Policy check, reusable:** make `ScheduleService::assertValidWeekdays` public as `checkWeekdays(int $empNumber, array $weekdays, DateTimeInterface $date): ?string` (returns the message or null). `save()` throws with it. The template and the list use the same policy lookup.
15. **Current schedule export:** `GET /wfo/export/current-schedule.xlsx` (HR only).
    - One row per current employee: `Employee Id, Name, Location(s), Sub-unit, Job title, Policy, Office days, Effective from, Set by, Upload, Remark, Next change, Next office days`.
      - Locations are joined with ", ".
      - `Set by` = "Upload" / "Edit by <name>" / "Earlier setup" / "Not set".
      - `Upload` = "<Location> · <Sub-unit> from <date>" or blank.
      - `Next change` = the first schedule row after today, if any.
    - Header row bold and frozen, autofilter on, file name `wfo-current-schedule-YYYY-MM-DD.xlsx`.
16. **Client postings:**
    - Relabel "Client" → "Client location" (the `client_name` column stays).
    - `toDate` is required on create; open-ended rows already stored still show and can be ended.
    - `GET /api/v2/wfo/client-postings` works without `empNumber`, with `status=current|upcoming|past|all` (default `current`) plus `limit/offset`, sorted by `from_date` desc. Each row includes `employee{empNumber, employeeId, name}`.
    - A posting saves whether or not the employee has a schedule; they are exempt for its dates either way.
    - The engine and the exempt behaviour are unchanged.
17. **Page layout:**
    - `Schedules.vue` gets a tab bar (new `components/WfoTabs.vue`: buttons with `role="tab"`, `aria-selected`, orange underline as in the mockup). Tabs: `set`, `uploads`, `postings`, held in `?tab=` (via `history.replaceState`; default `set`).
    - The `empNumber`/`empName` props (Needs Setup link) open `set` filtered to that employee.
    - Upload detail is a new page, `/wfo/scheduleUpload/{id}` (controller with `validId`, component `wfo-schedule-upload`, same screen as Schedules, no menu item), with "← Back to uploads" → `/wfo/viewSchedules?tab=uploads`.
    - Delete `components/EmployeeSchedule.vue` and `components/ClientPostings.vue` and their spec, plus the old `ScheduleUpload.vue` once replaced.
    - Per-employee history: a "History" row action in Set schedule opens a dialog listing that employee's schedule rows (`GET /api/v2/wfo/employees/{n}/schedules`, its model gaining `remark` and `source`).
18. **Day picker:** new `components/WeekdayTiles.vue`.
    - v-model `string[]`; seven 56×56 toggle buttons Mon–Sun in one row (wrapping on narrow screens), each with `aria-pressed`.
    - Non-work-week days (from `/api/v2/wfo/lookups` work week, if present; otherwise Sat/Sun) are shown disabled.
    - A line under the tiles says "N days picked".

## Review Focus

1. **An employee with two locations** in the Pune · Engineering scope who also appears in a Mumbai upload: both saves are accepted, the later effective one wins, and the earlier upload's detail shows `CHANGED_BY_UPLOAD` (Task 3 test).
2. **A broad upload listing someone whose sub-unit already has its own upload** effective on or before it: the row errors "Covered by …" and their schedule is untouched (Task 3 test).
3. **Two uploads for the same scope on the same Monday:** the later id is Current, the earlier "Replaced", and the schedule rows point to the later upload (Task 3 test).
4. **Bulk save where some picked employees are Exempt, FLEX, or HR's own record (a client-posted FIXED employee is saved):** each is skipped with a specific reason, the rest save, and evaluation runs once (Task 2 test).
5. **The stored file can't be fetched from the web:** the directory has `.htaccess` deny + `index.html`, the name is a UUID with no extension, and the controller returns 403 for a non-HR user (Task 1 + Task 4 tests; the deploy step checks with curl that a direct URL gives 403/404).

---

### Task 1: Schema, entity, schedule source and file store

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (`createScheduleUploadTable()` before the schedule columns; `addScheduleSourceColumns()`), `entity/WfoSchedule.php` (`upload`, `remark`), `Service/ScheduleService.php` (ruling 1 signature; ruling 14 `checkWeekdays`), `Api/Model/WfoScheduleModel.php` (`remark`, `source`), `.gitignore`
- Create: `entity/WfoScheduleUpload.php`, `Dao/WfoScheduleUploadDao.php` (`saveUpload`, `getUpload(int)`, `getUploads(status, limit, offset)`, `countUploads`, `getNarrowerUploads(int $locationId, int $subunitId, DateTimeInterface $on): WfoScheduleUpload[]`), `Service/ScheduleFileStore.php` (ruling 9)
- Test: `test/Migration/SchemaUpdateTest.php`, `test/Service/ScheduleServiceTest.php`, `test/Service/ScheduleFileStoreTest.php`, `test/Dao/WfoScheduleUploadDaoTest.php`

**Interfaces:**
- Produces: `WfoScheduleUpload` getters/setters for every column; `WfoSchedule::getUpload(): ?WfoScheduleUpload`, `getRemark(): ?string`; `ScheduleService::save(int, array, DateTimeInterface, ?string $remark = null, ?WfoScheduleUpload $upload = null)`; `ScheduleService::checkWeekdays(int, array, DateTimeInterface): ?string`; `ScheduleFileStore::store(string): string`, `read(string): ?string`.

- [ ] Tests:
  - `testScheduleUploadTableAndScheduleSourceColumns`: the table, columns, FKs exist, and `apply()` twice is idempotent.
  - `testSaveStoresRemarkAndUploadAndReplacesThemOnSameDate`.
  - `testHistorySnapshotHasRemarkAndUploadId`.
  - `testCheckWeekdaysReturnsMessageForWrongCount` / `...ForNonFixedPolicy` / `...NullWhenValid`.
  - `testStoreWritesUuidNamedFileWithDenyHtaccess`: the dir has `.htaccess` containing `Require all denied` and `index.html`; the name matches a UUID.
  - `testReadUnknownNameReturnsNull`, `testReadRejectsPathTraversal` (`../x` → null).
  - Dao: `testGetNarrowerUploadsOnlyStrictDescendantsSameLocationOnOrBefore`.
- [ ] FAIL → implement → `tev.sh "--group Wfo"` PASS → php-cs-fix.
- [ ] Commit `feat(wfo): schedule upload table and schedule source`.

### Task 2: Set schedule backend (employee list + bulk save)

**Files:**
- Create: `Api/WfoScheduleEmployeeAPI.php` (ruling 12), `Api/WfoScheduleBulkAPI.php` (ruling 13), `Service/ScheduleBulkService.php` (`getEmployees(array $filters): array`, `saveMany(array $empNumbers, array $weekdays, DateTimeInterface $effectiveFrom, string $remark, bool $dryRun): array`)
- Modify: `config/routes.yaml` (`apiv2_wfo_schedule_employees` GET `/api/v2/wfo/schedule-employees`; `apiv2_wfo_schedules_bulk` POST `/api/v2/wfo/schedules/bulk`), `permission/api.yaml`, `config/WfoPluginConfiguration.php`, `Dao/WfoEmployeeSetupDao.php` (a batch query for current schedule + source + policy per employee; no N+1)
- Test: `test/Service/ScheduleBulkServiceTest.php`, `test/Api/WfoScheduleEmployeeAPITest.php`, `test/Api/WfoScheduleBulkAPITest.php`, `test/Authorization/WfoApiPermissionTest.php`

- [ ] Tests:
  - `testEmployeesFilteredByLocationSubunitTreeAndJobTitle`.
  - `testEmployeeRowCarriesPolicyWeekdaysAndSource` (UPLOAD / EDIT / EARLIER / NONE).
  - `testNotSetOnly`.
  - `testOverThousandRefused`.
  - `testSaveManySavesValidAndSkipsWithReasons`: wrong-count FIXED, Exempt, client-posted (posting → the policy is still FIXED but they get saved; assert saved), own record skipped.
  - `testDryRunSavesNothing`.
  - `testEvaluateCalledOnceForSaved`.
  - `testRemarkRequired` (422).
  - `testNonMondayRefused`.
  - Permissions: WfoViewer and ESS get 403 on both.
- [ ] FAIL → implement → Wfo group PASS → php-cs-fix.
- [ ] Commit `feat(wfo): set a schedule for many employees`.

### Task 3: Uploads backend (scoped upload, stored file, list, detail)

**Files:**
- Modify: `Service/ScheduleUploadReader.php` (ruling 4 headers: required + informational; drop the policy/client/effective-from columns and constants), `Service/ScheduleUploadService.php` (scope params, rulings 5/6/8; remove the policy and client branches and `ClientPostingServiceTrait`/`AssignmentServiceTrait` use if now unused), `Api/WfoScheduleUploadAPI.php` (POST gets `locationId`, `subunitId`, `effectiveFrom`; `getAll` + `getOne` per ruling 11), `config/routes.yaml` (add `apiv2_wfo_schedule_upload` GET `/api/v2/wfo/schedule-uploads/{id}`; the collection gains GET), `permission/api.yaml` (read true for uploads, plus the new single route)
- Create: `Api/Model/WfoScheduleUploadModel.php`, `Service/ScheduleUploadStatus.php` (pure: `statuses(array $uploads, DateTimeInterface $today): array<int id, array{status, replacedOn}>`)
- Test: `test/Service/ScheduleUploadReaderTest.php`, `test/Service/ScheduleUploadServiceTest.php`, `test/Service/ScheduleUploadStatusTest.php`, `test/Api/WfoScheduleUploadAPITest.php`

**Interfaces:**
- Consumes: Task 1 (`ScheduleFileStore`, `WfoScheduleUploadDao`, `ScheduleService::save` with `$upload`).
- Produces: `ScheduleUploadService::upload(string $fileName, string $content, int $locationId, int $subunitId, DateTimeInterface $effectiveFrom): array`; `save(string $uploadId, bool $saveValidRows): array{id, fileName, rows}`; `getUploadDetail(int $id): array` (ruling 11 shape).

- [ ] Tests:
  - Reader: `testRefusesClientAndEffectiveFromColumns`, `testIgnoresInformationalColumns`, `testDuplicateEmployeeIdErrorsBothRows`.
  - Service:
    - `testRowOutsideScopeErrors`.
    - `testSubunitScopeIncludesDescendants`.
    - `testNarrowerUploadCoversEmployee` (Review Focus 2).
    - `testTwoLocationsLastWins` (Review Focus 1).
    - `testSameScopeSameDateLaterWins` (Review Focus 3).
    - `testSaveStoresFileUploadRowRowsAndHistory`.
    - `testSaveWritesScheduleWithUploadId`.
    - `testMissingEmployeesKeepOldDays`.
    - `testStoreFailureSavesNothing`.
    - `testDetailNowStatuses` (all five values).
  - Status: `testCurrentUpcomingReplacedPerScope`, `testReplacedOnIsNextEffectiveDate`.
  - API: list `status=active` vs `all`, pagination total, detail 404 for an unknown id, POST without scope → 422.
- [ ] FAIL → implement → Wfo group PASS → php-cs-fix.
- [ ] Commit `feat(wfo): scoped schedule uploads with history and stored files`.

### Task 4: Excel files (per-scope template, current schedule export, original file download)

**Files:**
- Modify: `Controller/File/ScheduleTemplateController.php` (query params, ruling 10), `Service/ScheduleUploadService.php::getTemplate(int $locationId, int $subunitId, DateTimeInterface $effectiveFrom): string`
- Create: `Controller/File/CurrentScheduleExportController.php` + `Service/CurrentScheduleExport.php` (ruling 15), `Controller/File/ScheduleUploadFileController.php` (ruling 9)
- Modify: `config/routes.yaml` (`wfo_current_schedule_export` GET `/wfo/export/current-schedule.xlsx`; `wfo_schedule_upload_file` GET `/wfo/export/schedule-uploads/{id}/file`)
- Test: `test/Service/ScheduleUploadServiceTest.php`, `test/Service/CurrentScheduleExportTest.php`, `test/Controller/ScheduleUploadFileControllerTest.php`

- [ ] Tests:
  - `testTemplateRowsForScopeWithPolicyAndCurrentDays` (read back with Reader\Xlsx: headers in order, a FIXED row shows the required days, an exempt row "Exempt" with empty needed, Weekdays pre-filled).
  - `testTemplateLeavesOutNarrowerCovered`.
  - `testTemplateUploadsBackCleanly` (round trip: template → `upload()` → no row errors).
  - `testExportColumnsAndSetBy` (Upload / Edit by / Earlier setup / Not set; Next change).
  - `testExportHasAutofilterAndFrozenHeader`.
  - File controller: HR gets the bytes with `Content-Disposition` using `file_name`; non-HR 403; unknown id 404.
- [ ] FAIL → implement → Wfo group PASS → php-cs-fix.
- [ ] Commit `feat(wfo): schedule template per scope and current schedule export`.

### Task 5: Client postings backend

**Files:**
- Modify: `Api/WfoClientPostingAPI.php` (`getAll` without `empNumber`, `status` filter, paging, employee in model; `toDate` required on create), `Service/ClientPostingService.php` (`getPostingList(?int $empNumber, string $status, int $limit, int $offset): array`, `countPostings(...)`), its DAO, `Api/Model/WfoClientPostingModel.php`, `wfo.yaml` (label "Client location" via `renameChangedLangStrings`)
- Test: `test/Service/ClientPostingServiceTest.php`, `test/Api/WfoClientPostingAPITest.php` (+ yaml test cases)

- [ ] Tests:
  - `testListAcrossEmployeesByStatus` (current = from ≤ today ≤ to or to null; upcoming = from > today; past = to < today).
  - `testCreateRequiresToDate` (422).
  - `testOpenEndedStoredPostingStillListedAndEndable`.
  - `testEmployeeInRows`.
  - Existing per-employee calls still pass.
- [ ] FAIL → implement → Wfo group PASS → php-cs-fix.
- [ ] Commit `feat(wfo): client postings list across employees, end date required`.

### Task 6: Schedules page tabs + Set schedule tab

**Files:**
- Modify: `pages/Schedules.vue` (tabs, ruling 17)
- Create: `components/WfoTabs.vue`, `components/WeekdayTiles.vue` (ruling 18), `components/SetScheduleTab.vue`, `components/EmployeeScheduleHistory.vue` (dialog)
- Delete: `components/EmployeeSchedule.vue`, `components/__tests__/EmployeeSchedule.spec.ts`
- Modify: `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`, `util/__tests__/helpers/wfoLang.ts`
- Test: `components/__tests__/WeekdayTiles.spec.ts`, `components/__tests__/SetScheduleTab.spec.ts`, `pages/__tests__/Schedules.spec.ts`

**Layout (mockup "Schedules: Set schedule tab"):**
- Top line: a hint plus the "Download current schedule (Excel)" button (`window.open` of the export).
- A filter card: Location, Sub-unit, Job title (from `loadWfoLookups()`), Employee name (`WfoEmployeeAutocomplete`), Show All / Not set only.
- Left: the employee table with a select-all checkbox (Exempt/non-FIXED rows still selectable; dry-run explains them), columns Employee, Id, Job title, Policy, Office days now, Set by, plus a History action.
- Right: the "New schedule for N employees" panel with WeekdayTiles, Effective from (Monday rule), Remark, and the dry-run result list, then Save.
- After saving: a toast "Saved for N employees", the list reloads, and the selection clears.

- [ ] Jest:
  - `WeekdayTiles`: a click toggles and emits, `aria-pressed`, disabled weekend.
  - `SetScheduleTab`:
    - select-all selects the visible rows;
    - Save calls dryRun then shows skipped names and "Save for 3 of 4";
    - confirming posts `dryRun:false`;
    - Save is disabled with no selection, no days or no remark.
  - `Schedules`: `?tab=uploads` opens Uploads; an `empNumber` prop opens Set filtered.
- [ ] `yarn jest src/orangehrmWfoPlugin` + `npx eslint src/orangehrmWfoPlugin` PASS.
- [ ] Commit `feat(wfo): Schedules tabs and set schedule for many employees`.

### Task 7: Uploads tab + upload detail page

**Files:**
- Create: `components/UploadsTab.vue` (replaces `ScheduleUpload.vue`; delete that file), `pages/ScheduleUploadDetail.vue`, `Controller/ScheduleUploadController.php` (`validId`, prop `upload-id`), route `wfo_schedule_upload` GET `/wfo/scheduleUpload/{id}`, register `wfo-schedule-upload` in `index.ts`
- Modify: `util/scheduleUpload.ts` if row shapes change, `wfo.yaml` (+ `upload_note_columns` text via rename), `wfoLang.ts`
- Test: `components/__tests__/UploadsTab.spec.ts`, `pages/__tests__/ScheduleUploadDetail.spec.ts`, `test/Controller/ScheduleUploadControllerTest.php`

**Layout (mockups "Schedules: Uploads tab" and "Schedules: upload detail"):**
- Upload card:
  - fields: Location, Sub-unit, Effective from, File;
  - a "Download template for <scope>" link, enabled once all three are set;
  - Check file → the row table as today → Save.
  - Note: "Every employee in the file must be in the chosen location and sub-unit. A narrower sub-unit's upload wins over its parent's for its own people."
- List card:
  - chips "Current & upcoming" / "All";
  - the export button;
  - table columns per mockup, with status pills (Current green `#e3f5ea/#1d6b3a`, Upcoming blue `#e6effc/#1f4e96`, Replaced grey);
  - the row click goes to the detail page, and the file link downloads.
- Detail: header, count tiles, a filter select (All / In force / Changed later / Not saved), and the rows table with a "Now" pill + text.

- [ ] Jest:
  - the template link is disabled until the scope is set;
  - check sends `locationId/subunitId/effectiveFrom`;
  - a row click navigates;
  - the detail filter narrows the rows;
  - the `NOT_SAVED` row shows the error.
- [ ] PHP: the controller's bad id → 404 page props.
- [ ] Both suites PASS.
- [ ] Commit `feat(wfo): uploads tab and upload detail`.

### Task 8: Client postings tab

**Files:**
- Create: `components/ClientPostingsTab.vue` (filter Employee + Status chips Current/Upcoming/Past/All; a paginated list Employee, Client location, From, To, Note, Status, actions End/Delete; an Add dialog with Employee, Client location, From, To (required), Note); delete `components/ClientPostings.vue`
- Modify: `wfo.yaml`, `wfoLang.ts`
- Test: `components/__tests__/ClientPostingsTab.spec.ts`

- [ ] Jest:
  - the list loads with `status=current`;
  - Add requires To;
  - End opens the end dialog;
  - a hint line "Posted employees are exempt from office days for these dates."
- [ ] PASS.
- [ ] Commit `feat(wfo): client postings tab`.

### Task 9: Docs and build

**Files:** `docs/fork-wfo.md` (the Schedules section: tabs, upload scope, narrower rule, storage dir `src/wfo-uploads` with backup note, export, client postings), `web/dist` build.

- [ ] Run `yarn build`.
- [ ] Commit `docs(wfo): schedules redesign`, then `build: rebuild frontend for the schedules redesign`.

**Deploy (only when the user says so):** the usual incremental steps. Afterwards:
- check `curl -sk -o /dev/null -w '%{http_code}' https://localhost/orangehrm/src/wfo-uploads/index.html` gives 403/404;
- check `sudo -u www-data test -w /var/www/html/orangehrm/src` (or create `src/wfo-uploads` owned by www-data, 0750).
