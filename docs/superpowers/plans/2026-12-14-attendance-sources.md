# Attendance Sources Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every attendance punch records its source (web, app, api, unknown, essl, teams) in a side table; eSSL and Teams become plugins with module switches that use Attendance service functions only.

**Architecture:** Attendance owns the source tables, a lazily-collecting source registry, one write path (`AttendanceService::savePunchRecord` → DAO), a request-based source resolver, and value-object service functions. `orangehrmEsslDevicePlugin` (moved device import) and `orangehrmTeamsBotPlugin` provide their source definitions and write through those functions. WFO changes are a follow-up on `feat/wfo-setup` (spec §8), not in this plan.

**Tech Stack:** PHP 8.2, Doctrine ORM 2 + DBAL, Symfony components, Vue 3 / oxd, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-14-attendance-sources-design.md` (rev 2, decisions confirmed)

Plan rev 2: after independent plan review (1 critical, 12 important, 14 minor), all addressed.

## Global Constraints

- Worktree `/Volumes/work/orangehrm/.worktrees/attendance-sources`, branch `feat/attendance-sources` (from `main` = `v5.9.1-biz4.7`). Never touch `/Volumes/work/orangehrm` working files. Nothing is created directly in `/Volumes/work/`.
- Every new PHP/Vue file starts with the GPL header copied from an existing file. Every patched upstream spot carries a `// Fork patch (attendance sources)` comment.
- Plugins other than Attendance never use `OrangeHRM\Entity\AttendanceRecord`, `AttendanceDao`, or Attendance tables; they use `AttendanceSourceService`, `AttendancePunchService`, `AttendanceQueryService` and their value objects.
- Source keys exactly: `web`, `app`, `api`, `unknown`, `essl`, `teams`. Only `essl` has `office_presence = 1`.
- Module names exactly: `essl_device`, `teams_bot`. Config keys exactly: `essl_device.oauth_client_ids`, `teams_bot.oauth_client_ids` (JSON array of `ohrm_oauth2_client.id` ints), `attendance.sources_recorded_since` (`Y-m-d`).
- Device endpoint stays `POST /api/v2/attendance/device-import`, data group `apiv2_attendance_device_import`, payload unchanged. eSSL day start `08:00`. The existing client is `ohrm_oauth2_client.client_id = 'essl-sync'`.
- `ohrm_attendance_record_source.attendance_record_id` is `BIGINT` (signed, = `ohrm_attendance_record.id`), FK ON DELETE CASCADE, InnoDB.
- No new `mb_*` calls (prod PHP has no mbstring); moved code keeps its `mb_strlen` (served by `symfony/polyfill-mbstring`).
- Lang strings are matched by value and the helper *updates* a matching row: before inserting, check each value is unused (`ohrm_i18n_lang_string.value`); a clash → pick a different text.
- Plugin configuration classes are global-namespace classes in `config/<Name>PluginConfiguration.php` (class name derived from the file name, as `AttendancePluginConfiguration.php`).
- Fork migration steps are idempotent piece by piece, registered under `'5.9.1'` in `installer/Util/AppSetupUtility.php` MIGRATIONS_MAP after `JobTitleSubunits`, in order `AttendanceSources`, `EsslDevice`, `TeamsBot`; each has a console command.
- **Fixture hygiene:** `TestDataService` deletes with FK checks off, so cascades don't fire. Every fixture that loads `AttendanceRecord` and is used by a test asserting sources also lists `AttendanceRecordSource: []` (or its rows). A fixture that lists `AttendanceSource` lists all six rows with fixed ids (1 web, 2 app, 3 api, 4 unknown, 5 essl, 6 teams). A fixture that lists `Module` includes `essl_device` / `teams_bot` when the test needs them.
- Tests (container): `docker run --rm --network ohrmtest-int -v /Volumes/work/orangehrm/.worktrees/attendance-sources:/var/www/html -w /var/www/html/src ohrm-php82-test:latest php vendor/bin/phpunit -c ../phpunit.xml --testsuite <Suite>`; after adding classes run `composer dump-autoload -q --no-scripts` first; after adding or changing a migration step rebuild the test DB: `php devTools/core/console.php instance:create-test-db -p root --dump-options=--ssl=0` (from `/var/www/html`). Never run two test runs at once (shared DB).
- `php devTools/core/console.php php-cs-fix` before each commit; it also reformats 5 upstream Attendance/Time files (`PunchInDetailsReportController.php`, `AttendanceDao.php`, `AttendanceDetailsReportSearchFilterParams.php`, `AttendanceDetailsReport.php`, `AttendanceDetailsReportData.php`): revert those hunks unless this plan changed the file; for `AttendanceDao.php` stage only this plan's hunks (`git add -p`).
- Commits: Conventional Commits, ending `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Fork docs need `git add -f`.

## Deviations from the spec (rulings)

- **Backfill writes rows only for eSSL punches** (no row already reads `unknown`). Cost if wrong: none.
- **Backfill rule for punch-out corrected:** device records never get a punch-out note, so out = `essl` when the punch-out exists and (`punch_out_note = 'eSSL device'` OR (`punch_in_note = 'eSSL device'` AND out note NULL/empty)); else `unknown`. Spec §7.2 "likewise" was wrong.
- **eSSL and teams rows are created in their own plugin steps**, not Attendance's step 1. `attendance.sources_recorded_since` stays in the Attendance step.
- **Punch service is generic:** `createRecord`, `replacePunches`, `setPunchOut` instead of spec's `punchIn`/`punchOut`/`fillPunchOut`/`mergeDevicePunches`. `PunchData` holds `empNumber, userTime, timezone, note`; UTC, offset and timezone name are derived.
- **Status log** table `ohrm_attendance_source_status_log`, keyed by `source_key` (spec §4.5 said module), with an initial row when a source module is inserted.
- **Display** via `meta.sources` on existing list endpoints.
- **Deferred to the WFO branch:** `AttendanceQueryService::getRecordsFromSources` and `getEmpNumbersWithRecordsFromSources` (no consumer here). Cost if wrong: added with their consumer.
- **The old `Fork/AttendanceDeviceImport` step is removed** from MIGRATIONS_MAP and the tree; `Fork/EsslDevice` inserts the data group (new class name) when missing, else renames `api_name`.
- **Device imports are serialised** with a MySQL named lock (multi-location clients could otherwise create duplicate device records).
- **Accepted:** an eSSL token can still call the record edit API as its Admin user; edits keep sources, so it can't create presence.

## Review Focus

1. Any bearer-token call to a validated endpoint with `_oauth_client_id` set → no 422 (Task 3 test).
2. The eSSL client's token on own/proxy punch APIs → 403 (Task 4 test).
3. hr-automation record (no row) punched out on the web → row in `unknown`, out `web` (Task 4).
4. Edit that changes only the note → `*_edited_at` stays null; HR-edited in-note survives a device merge (Tasks 4, 8).
5. PUT to Admin > Modules without `esslDevice`/`teamsBot` → both keep status (Task 7).

---

### Task 1: Source tables, entities, Attendance migration step

**Files:**
- Create: `src/plugins/orangehrmAttendancePlugin/entity/AttendanceSource.php`, `AttendanceRecordSource.php`, `AttendanceSourceStatusLog.php`
- Create: `installer/Migration/Fork/AttendanceSources/{Migration.php,SchemaUpdate.php,lang-string/attendance.yaml,lang-string/admin.yaml}`
- Create: `src/plugins/orangehrmAttendancePlugin/Command/AttendanceSourcesSchemaCommand.php`
- Modify: `installer/Util/AppSetupUtility.php` (MIGRATIONS_MAP), `src/plugins/orangehrmAttendancePlugin/config/AttendancePluginConfiguration.php` (register command)
- Test: `src/plugins/orangehrmAttendancePlugin/test/Migration/AttendanceSourcesSchemaUpdateTest.php`

**Interfaces:**
- Tables:
  - `ohrm_attendance_source(id INT PK AI, source_key VARCHAR(30) UNIQUE, module_name VARCHAR(30) NULL, office_presence TINYINT(1) NOT NULL DEFAULT 0)`
  - `ohrm_attendance_record_source(attendance_record_id BIGINT PK FK→ohrm_attendance_record.id ON DELETE CASCADE, punch_in_source_id INT NOT NULL FK, punch_out_source_id INT NULL FK, punch_in_edited_at DATETIME NULL, punch_out_edited_at DATETIME NULL, punch_in_client_id INT NULL, punch_out_client_id INT NULL)` (no FK on client ids)
  - `ohrm_attendance_source_status_log(id INT PK AI, source_key VARCHAR(30) NOT NULL, enabled TINYINT(1) NOT NULL, changed_at DATETIME NOT NULL)` (UTC)
- Rows: built-ins `web`, `app`, `api`, `unknown` (module_name NULL, office_presence 0). Config `attendance.sources_recorded_since` = today if unset.
- Lang strings: group `attendance`: `source_web` 'Web', `source_app` 'Mobile App', `source_api` 'API Client', `source_unknown` 'Not recorded', `source_essl` 'eSSL Device', `source_teams` 'Teams Bot', `punch_in_source` 'Punch In Source', `punch_out_source` 'Punch Out Source'; group `admin`: `essl_device_module` 'eSSL Device Module', `teams_bot_module` 'Teams Bot Module' (all values pre-checked unique; if not, change the text).
- Entities in `OrangeHRM\Entity`; `AttendanceRecordSource` has `@ORM\Id` on a `OneToOne` to `AttendanceRecord` (`attendance_record_id`; precedent `EmpPicture`) and ManyToOne to `AttendanceSource` for in/out.
- Console `orangehrm:attendance:sources-schema` → `(new SchemaUpdate($conn))->apply()`.

- [ ] **Step 1: Failing test** `AttendanceSourcesSchemaUpdateTest` (KernelTestCase, test DB connection): `testApplyIsIdempotent` (apply twice → 4 built-in rows, no error); `testRecordIdColumnIsBigint` (information_schema `DATA_TYPE = 'bigint'`); `testCascadeOnDqlBulkDelete` (insert record + source row with FK checks on, `AttendanceDao::deleteAttendanceRecords([$id])`, source rows 0); `testRecordedSinceSetOnce`.
- [ ] **Step 2:** Run `--testsuite Attendance --filter AttendanceSourcesSchemaUpdateTest` → FAIL (class not found).
- [ ] **Step 3:** Implement following `installer/Migration/Fork/JobTitleSubunits/SchemaUpdate.php`; Migration `getVersion(): '5.9.1'`; MIGRATIONS_MAP entry `// Fork patch, see docs/fork-attendance-sources.md`.
- [ ] **Step 4:** dump-autoload, rebuild test DB, run test → PASS; full `Attendance` suite → PASS.
- [ ] **Step 5:** Commit `feat(attendance): add attendance source tables`.

### Task 2: Source registry, source service, status log

**Files:**
- Create: `src/plugins/orangehrmAttendancePlugin/Source/{AttendanceSourceDefinition.php,AttendanceSourceProviderInterface.php,AttendanceSourceRegistry.php,AttendanceSourceView.php,SourceStatusChange.php}`
- Create: `Service/AttendanceSourceService.php`, `Dao/AttendanceSourceDao.php`, `Traits/Service/AttendanceSourceServiceTrait.php`, `Exception/AttendanceSourceInactiveException.php`, `Subscriber/AttendanceSourceModuleStatusSubscriber.php`
- Modify: `src/lib/framework/Services.php` (fork patch constant `ATTENDANCE_SOURCE_SERVICE`), `AttendancePluginConfiguration.php` (register service + subscriber)
- Test: `test/Source/AttendanceSourceRegistryTest.php`, `test/Service/AttendanceSourceServiceTest.php` + `test/fixtures/AttendanceSourceService.yml`, `test/Subscriber/AttendanceSourceModuleStatusSubscriberTest.php`

**Interfaces:**
- `AttendanceSourceDefinition(string $key, ?string $moduleName, ?string $dayStart, ?string $oauthClientIdsConfigKey)`; getters.
- `AttendanceSourceProviderInterface::getAttendanceSourceDefinitions(): AttendanceSourceDefinition[]` — implemented by source plugins' PluginConfiguration classes.
- `AttendanceSourceRegistry`: hard-codes the four built-ins; on first `all()`/`get()` iterates `Config::get(Config::PLUGIN_CONFIGS)`, instantiates classes implementing the interface, collects their definitions (works for HTTP, console, PHPUnit; no init order). `get(string $key): ?AttendanceSourceDefinition`, `all(): AttendanceSourceDefinition[]`, `register(AttendanceSourceDefinition): void` (tests only). Owned by `AttendanceSourceService` (lazy property), not the container.
- `AttendanceSourceView(key, officePresence, active, dayStart)` read-only (label comes from the lang key on the client).
- `SourceStatusChange(bool $enabled, DateTime $changedAt)` read-only.
- `AttendanceSourceService`:
  - `getSources(bool $activeOnly = true, bool $officePresenceOnly = false): AttendanceSourceView[]`
  - `isActive(string $key): bool` — row exists AND definition exists AND (module_name null OR module enabled)
  - `assertActive(string $key): void` — throws `AttendanceSourceInactiveException`
  - `getDayStart(string $key): string` — definition's dayStart or `'00:00'`
  - `getSourceIdByKey(string $key): ?int`
  - `getDefinitions(): AttendanceSourceDefinition[]` (for the resolver)
  - `getStatusChanges(string $key): SourceStatusChange[]`
  - `logStatus(string $key, bool $enabled): void`
- Subscriber on `ModuleEvent::MODULE_STATUS_CHANGE`: for each definition whose `moduleName` is the changed module, `logStatus(key, new status)`.

- [ ] **Step 1: Failing tests**: registry — built-ins present without any plugin; a test provider registered via `register()` is returned. Service — `web` active; `essl` row + definition + module on → active; module off → inactive; row without definition → inactive; definition without row → inactive; `assertActive('essl')` module off throws; `getSources(true, true)` only `essl`; `getDayStart('essl') === '08:00'`, `getDayStart('web') === '00:00'`. Subscriber — disabling `essl_device` logs `{essl, false}`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `feat(attendance): add attendance source registry and service`.

### Task 3: Source resolver and OAuth client attribute

**Files:**
- Modify: `src/plugins/orangehrmCoreOAuthPlugin/Subscriber/OAuthSubscriber.php` (after authentication: `$event->getRequest()->attributes->set('_oauth_client_id', $accessToken->getClientId())`)
- Modify: `src/plugins/orangehrmCorePlugin/Api/V2/Validator/ParamRuleCollection.php` (`'_oauth_client_id'` in `DEFAULT_EXCLUDED_PARAM_KEYS`); check every `setExcludedParamKeys()` caller (`grep -rn setExcludedParamKeys src/plugins`) and add the key where defaults are replaced.
- Create: `src/plugins/orangehrmAttendancePlugin/Source/PunchOrigin.php`, `Source/SourceResolver.php`
- Test: `test/Source/SourceResolverTest.php`; `src/plugins/orangehrmCorePlugin/test/Api/V2/Validator/OAuthClientAttributeValidationTest.php`; `src/plugins/orangehrmCoreOAuthPlugin/test/Subscriber/OAuthSubscriberClientAttributeTest.php`

**Interfaces:**
- `PunchOrigin(string $sourceKey, ?int $clientId)`; getters.
- `SourceResolver::resolve(\Symfony\Component\HttpFoundation\Request $request): PunchOrigin`:
  - no `_oauth_client_id` → (`web`, null)
  - client id = `OAuthService::getMobileClientId()` → `app`
  - client id in the JSON list under a definition's `oauthClientIdsConfigKey` → that key
  - otherwise → `api`

- [ ] **Step 1: Failing tests**: four resolver cases (config via `ConfigService`); a validated endpoint request (e.g. `MyAttendanceRecordAPI` create validation via `Validator::validate`) with `_oauth_client_id` in attributes → no "Unexpected Parameter"; bearer request sets the attribute.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `Attendance`, `OAuth`, `Core` → PASS.
- [ ] **Step 5:** Commit `feat(attendance): resolve the source of a punch from the request`.

### Task 4: Write path and upstream punch paths

**Files:**
- Create: `Source/SourceChange.php`, `Dao/AttendanceRecordSourceDao.php`
- Modify: `Service/AttendanceService.php` (`savePunchRecord`), `Dao/AttendanceDao.php` (`savePunchRecord` flushes)
- Modify: `Api/EmployeeAttendanceRecordAPI.php` (create ≈L296-342; update ≈L631-671: add transaction), `Api/AttendanceRecordAPI.php::update` (≈L188-201: add transaction)
- Modify fixtures: `test/fixtures/MyAttendanceRecord.yaml`, `EmployeeAttendanceRecord.yaml`, `AttendanceRecord.yaml` (+ `AttendanceRecordSource: []`, six `AttendanceSource` rows where sources are asserted)
- Test: `test/Dao/AttendanceRecordSourceDaoTest.php` + fixture; new methods in `test/Api/MyAttendanceRecordAPITest.php`, `EmployeeAttendanceRecordAPITest.php`, `AttendanceRecordAPITest.php`

**Interfaces:**
- `SourceChange(?PunchOrigin $in = null, ?PunchOrigin $out = null, bool $inEdited = false, bool $outEdited = false)`; null origin = keep.
- `AttendanceService::savePunchRecord(AttendanceRecord $record, ?SourceChange $change = null): AttendanceRecord` — the single write path: `assertActive` for each non-null origin, DAO saves + flushes, then `AttendanceRecordSourceDao::apply`. Callers hold a transaction. All upstream writers switch from `getAttendanceDao()->savePunchRecord` to this.
- `AttendanceRecordSourceDao` (SQL only, ids resolved by the service):
  - `apply(int $recordId, ?int $inSourceId, ?int $outSourceId, ?int $inClientId, ?int $outClientId, bool $inEdited, bool $outEdited, int $unknownSourceId): void` — one DBAL `INSERT … ON DUPLICATE KEY UPDATE`; missing row → in = given or unknown; only given values update; `*_edited_at = UTC_TIMESTAMP()` when flagged.
  - `getSourceKeys(int[] $recordIds): array<int, array{punchIn: string, punchOut: ?string}>` — read rules: no row → `unknown`; punch-out time set and out source null → `unknown`; no punch-out → null.
- API wiring: own/proxy punch in → `new SourceChange($origin)`; punch out → `new SourceChange(null, $origin)`; edit → `new SourceChange(null, null, $inChanged, $outChanged)`, where changed = `Y-m-d H:i` of user time differs, snapshotted **before** `setAttendanceRecord()` mutates the entity.
- Guards in own/proxy punch (create and update), right after resolving: origin's source is a plugin source with office presence → `getForbiddenException('Punches from this client are not allowed here')`; `AttendanceSourceInactiveException` → `getForbiddenException('This attendance source is disabled')`.

- [ ] **Step 1: Failing tests**: DAO — new row; upsert keeps in; missing row + out → in `unknown`; read rules (three cases). API — own punch in → `web`; proxy punch out of a no-row record → `unknown`/`web`; edit time → `punch_in_edited_at` set, source kept; edit note only → null; eSSL module off + device record `PUNCHED IN` → proxy punch-out OK, out `web`; eSSL client on own punch → 403; teams-mapped client with `teams_bot` off → 403; failure in the source write rolls back proxy punch-out and edit (mock DAO throwing → record unchanged).
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Full `Attendance` suite → PASS (existing cases unchanged).
- [ ] **Step 5:** Commit `feat(attendance): record the source of every punch`.

### Task 5: Service functions for source plugins

**Files:**
- Create: `Service/AttendancePunchService.php`, `Service/AttendanceQueryService.php`, `Dto/PunchData.php`, `Dto/AttendanceRecordView.php`, `Traits/Service/AttendancePunchServiceTrait.php`, `Traits/Service/AttendanceQueryServiceTrait.php`
- Modify: `src/plugins/orangehrmPimPlugin/Service/EmployeeService.php` + `Dao/EmployeeDao.php` (add `getEmpNumbersByEmployeeIds`, body moved from `AttendanceDao`); `AttendanceDao.php` (remove `getEmpNumbersByEmployeeIds`); `Service/AttendanceDeviceImportService.php` (switch that call to `EmployeeService` in this task)
- Test: `test/Service/AttendancePunchServiceTest.php`, `test/Service/AttendanceQueryServiceTest.php`, `src/plugins/orangehrmPimPlugin/test/Service/EmployeeServiceEmployeeIdsTest.php`

**Interfaces:**
- `PunchData(int $empNumber, DateTime $userTime, DateTimeZone $timezone, ?string $note)`; service derives UTC time, offset `(string)($offset / 3600)`, timezone name.
- `AttendanceRecordView` read-only: `id, empNumber, state, punchInUserTime, punchInUtcTime, punchInTimezoneName, punchInNote, punchOutUserTime, punchOutUtcTime, punchOutNote, inSource, outSource, inEditedAt, outEditedAt` (DateTimes cloned).
- `AttendancePunchService` (writes via `AttendanceService::savePunchRecord`; caller holds a transaction):
  - `createRecord(PunchData $in, ?PunchData $out, PunchOrigin $origin): int` — notes written as given
  - `replacePunches(int $recordId, PunchData $in, ?PunchData $out, ?PunchOrigin $outOrigin): void` — sets times and state; **a null note keeps the current note**; `$outOrigin` null keeps the out source; `$out` null clears the punch-out
  - `setPunchOut(int $recordId, PunchData $out, PunchOrigin $origin): void` — null note keeps the current note
- `AttendanceQueryService::getRecordsInWorkDay(int $empNumber, string $fromUserTime, string $toUserTime): AttendanceRecordView[]` — `Y-m-d H:i:s` wall clock on `punch_in_user_time` plus `punch_in_utc_time BETWEEN from-1d AND to+1d` for the index.
- `EmployeeService::getEmpNumbersByEmployeeIds(string[] $employeeIds): array<string, int[]>`.

- [ ] **Step 1: Failing tests**: create with/without out → state, sources; replacePunches with null out-origin keeps `web`; null note keeps HR's note; setPunchOut; views are copies; work-day query boundaries (punch at 07:59 vs 08:00, cross-midnight); PIM lookup excludes purged, groups duplicates.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** `Attendance`, `Pim` → PASS.
- [ ] **Step 5:** Commit `feat(attendance): add punch and query services for source plugins`.

### Task 6: Show sources on record lists

**Files:**
- Modify: `Api/EmployeeAttendanceRecordAPI.php::getAll` (inherited by `MyAttendanceRecordAPI`): meta `sources: {recordId: {punchIn, punchOut}}` via `getSourceKeys`; OpenAPI.
- Modify: `src/client/src/orangehrmAttendancePlugin/pages/ViewMyAttendance.vue`, `ViewEmployeeAttendanceDetailed.vue`: columns `attendance.punch_in_source`, `attendance.punch_out_source`, cell `$t('attendance.source_' + key)`, empty when null.
- Test: GetAll metas in both APIs' testcases (add `sources`; empty page → `sources: []`); fixtures per Fixture hygiene; Jest `pages/__tests__/ViewMyAttendance.spec.ts` (renders "eSSL Device" for `essl`).

- [ ] Steps: failing API case → implement → `Attendance` suite, `npx jest <spec>`, `npx eslint --ext .js,.ts,.vue <files>` → commit `feat(attendance): show punch sources on attendance records`.

### Task 7: Admin > Modules switches

**Files:**
- Modify: `src/plugins/orangehrmAdminPlugin/Api/ModulesAPI.php`: request keys `esslDevice`, `teamsBot` ↔ module names `essl_device`, `teams_bot`; validation `notRequiredParamRule(BOOL_TYPE)`; in `update()` the array passed to `updateModuleStatus` is keyed by module name and **omits a fork key that is missing from the request** (so its status is unchanged); output includes both keys; OpenAPI.
- Modify: `src/client/src/orangehrmAdminPlugin/pages/moduleConfiguration/EditModuleConfiguration.vue`: two switches labelled `admin.essl_device_module`, `admin.teams_bot_module` (from Task 1).
- Modify tests: `src/plugins/orangehrmAdminPlugin/test/fixtures/ModulesAPI.yaml` (add `essl_device` id 11, `teams_bot` id 12), `test/fixtures/testcases/ModulesAPITestCases.yaml` (both keys in every expected `data`), new cases.

- [ ] Steps: failing cases (PUT without keys keeps both; `esslDevice: false` turns it off and logs a status change) → implement → `Admin` suite + Jest/lint → commit `feat(admin): switch the eSSL device and Teams bot modules`.
- Merge note: `feat/wfo-setup` patches the same method for `wfo`; on merge fold `wfo` into the same "omit when missing" rule.

### Task 8: eSSL Device plugin

**Files:**
- Create `src/plugins/orangehrmEsslDevicePlugin/config/EsslDevicePluginConfiguration.php` (global class; implements `AttendanceSourceProviderInterface`: `essl`, module `essl_device`, dayStart `08:00`, client key `essl_device.oauth_client_ids`; registers commands), `config/routes.yaml` (route name and path moved from Attendance's `routes.yaml`).
- Move (git mv, namespace `OrangeHRM\EsslDevice\…`): `AttendanceDeviceImportAPI` → `Api/DeviceImportAPI.php`; `AttendanceDeviceImportService` → `Service/DeviceImportService.php`; tests and fixture → `test/Api`, `test/Service`, `test/fixtures`.
- Replace `Command/DeviceImportSchemaCommand.php` with `Command/EsslDeviceSchemaCommand.php` (`orangehrm:essl-device:schema`, alias `orangehrm:attendance:device-import-schema`, runs `Fork/EsslDevice/SchemaUpdate`) and `Command/EsslDeviceClientsCommand.php` (`orangehrm:essl-device:clients --list | --add <client_id> | --remove <client_id>`, resolves `client_id` → numeric id, edits `essl_device.oauth_client_ids`).
- Create: `installer/Migration/Fork/EsslDevice/{Migration.php,SchemaUpdate.php,permission/api.yaml}` (api `OrangeHRM\EsslDevice\Api\DeviceImportAPI`, module `attendance`, Admin create only — as today).
- Delete: `installer/Migration/Fork/AttendanceDeviceImport/` and its MIGRATIONS_MAP entry.
- Modify: `src/composer.json` (`OrangeHRM\\EsslDevice\\`, `OrangeHRM\\Tests\\EsslDevice\\`), `phpunit.xml` (`EsslDevice`), MIGRATIONS_MAP, `AttendancePluginConfiguration.php` (drop the old command), every reference to `docs/fork-attendance-device-import.md`.
- Docs: `git mv docs/fork-attendance-device-import.md docs/fork-essl-device.md`; update R3, client binding and per-location clients command, day-start 422, module switch, lock.

**Behaviour:**
- `create()` order: `assertActive('essl')` → 403 `'The eSSL device module is disabled'`; resolved origin must be `essl` → else 403 `'Only eSSL device clients may import punches'`; `dayStartsAt !== getDayStart('essl')` → `InvalidParamException` on `dayStartsAt`; `SELECT GET_LOCK('essl_device_import', 30)` (0/NULL → 409 `getBadRequestException`-style conflict "Another import is running, retry"), then the import in a transaction, `RELEASE_LOCK` in `finally`.
- Service uses only `AttendanceQueryService::getRecordsInWorkDay`, `AttendancePunchService`, `EmployeeService::getEmpNumbersByEmployeeIds`. Device record = `inSource === 'essl'`; web punch-out guard = existing punch-out with `outSource !== 'essl'` → skipped. Notes: `DEVICE_NOTE` on create (in) and on filling a web record's out; null (keep) on merges. Merge passes the essl `$outOrigin` only if the chosen punch-out came from this request's punches. Origin = `new PunchOrigin('essl', resolved client id)`.
- SchemaUpdate, in order, each guarded: 1 source `essl` (module `essl_device`, office_presence 1); 2 backfill with the corrected out rule (Deviations), then heal rows whose in/out is `unknown` but match the rule; 3 data group missing → insert from `permission/api.yaml`, else `UPDATE ohrm_api_permission SET api_name = :new WHERE api_name = :old` (bound params); 4 `essl_device.oauth_client_ids` unset → `[id]` of `ohrm_oauth2_client` with `client_id = 'essl-sync'`, or `[]` with a returned warning that the command prints; 5 module `essl_device` missing → insert (display_name 'eSSL Device', status 1 if any `essl` row else 0) and `logStatus('essl', status)`.

- [ ] **Step 1: Failing tests**: moved import tests (fixtures gain source rows); R3 by source with an edited note; HR-edited in-note survives a merge; module row absent → 403; Admin session → 403; other client → 403; `dayStartsAt: "07:00"` → 422; lock held by another connection → 409; permission found under the new class name; SchemaUpdate backfill (device record with NULL out note → out `essl`), heal, idempotent re-run, `essl-sync` absent → `[]` + warning, module inserted last; clients command add/remove/list.
- [ ] **Step 2:** `--testsuite EsslDevice` → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** dump-autoload, rebuild test DB, `EsslDevice` + `Attendance` → PASS; `grep -rn "Entity\\\\AttendanceRecord\|AttendanceDao" src/plugins/orangehrmEsslDevicePlugin` → no output.
- [ ] **Step 5:** Commit `feat(essl-device): move the eSSL import into its own plugin`.

### Task 9: Teams Bot plugin

**Files:**
- Create: `src/plugins/orangehrmTeamsBotPlugin/config/TeamsBotPluginConfiguration.php` (global class; provider: `teams`, module `teams_bot`, no day start, client key `teams_bot.oauth_client_ids`), `Command/TeamsBotSchemaCommand.php` (`orangehrm:teams-bot:schema`)
- Create: `installer/Migration/Fork/TeamsBot/{Migration.php,SchemaUpdate.php}`: source `teams` (office_presence 0), config `teams_bot.oauth_client_ids` = `[]` if unset, module `teams_bot` (display 'Teams Bot', status 1) if missing + `logStatus('teams', true)`.
- Modify: `src/composer.json`, `phpunit.xml` (`TeamsBot`), MIGRATIONS_MAP.
- Test: `src/plugins/orangehrmTeamsBotPlugin/test/TeamsBotSourceTest.php`: `teams` active; resolver maps a configured client to `teams`; SchemaUpdate idempotent.

- [ ] Steps 1–5 → commit `feat(teams-bot): register the Teams bot attendance source`.

### Task 10: Setup command, docs, build artifacts, full verification

**Files:**
- Create: `src/plugins/orangehrmAttendancePlugin/Command/AttendanceSourcesSetupCommand.php` — `orangehrm:attendance:sources-setup` runs the three SchemaUpdates in order (AttendanceSources, EsslDevice, TeamsBot), prints each step and any warning.
- Create: `docs/fork-attendance-sources.md` (rules, tables, service functions, deploy runbook from spec §7 incl. PC task pause, maintenance mode, `essl-sync` check, smoke tests; rollback: reverse `api_name` UPDATE, `DROP TABLE` statements, delete the two modules and config keys; hr-automation pointer).
- Rebuild: `cd src/client && yarn build` → commit `web/dist`; `composer dump-autoload -o -q --no-scripts`, `git checkout src/vendor/composer/platform_check.php`, `git add -f` changed `src/vendor/composer/autoload_*.php` → commit.

- [ ] **Step 1:** Test: setup command on a DB where all steps ran → success, no changes.
- [ ] **Step 2:** Implement; register in Attendance plugin config.
- [ ] **Step 3:** Suites `Attendance`, `EsslDevice`, `TeamsBot`, `Admin`, `Pim`, `OAuth`, `Core`, `Maintenance`, `Time`, `Leave`, `Dashboard` → PASS (the last four load attendance fixtures). Jest + eslint for changed files.
- [ ] **Step 4:** Test-DB rebuild runs all three fork steps; `select source_key from ohrm_attendance_source` → 6 rows.
- [ ] **Step 5:** Commits: `feat(attendance): add the attendance sources setup command`, `docs: attendance sources fork notes`, `build: rebuild frontend for attendance sources`, `build: regenerate optimized autoload for attendance sources`.
