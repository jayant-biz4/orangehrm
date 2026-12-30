# Holidays on Several Locations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Holiday and Optional Holiday add/edit take several locations, and the admin lists show each holiday once with all its locations.

**Architecture:** Storage stays one row per location. A group (rows sharing a key) is checked as a whole, written in one DAO transaction, and grouped for the admin list only when it sends `grouped=true`. Every other reader of holidays is untouched.

**Tech Stack:** PHP 8.2, Doctrine ORM, OrangeHRM REST API v2, Vue 3 + oxd components, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-30-holiday-multi-location-design.md` (binding; read it before your task).

## Global Constraints

- No schema change. One `ohrm_holiday` / `ohrm_optional_holiday` row per location; org-wide = `location_id` NULL.
- Callers that don't send `grouped=true` (date pickers, employee Holiday List, dashboard widget, WFO, leave calculations) see exactly today's behaviour and payloads.
- Holiday group key: name, recurring, length, and the full date, or `m-d` when recurring. Optional holiday key: name, date.
- `locationIds`: int array, every id must exist in `ohrm_location`, duplicates removed; empty or the full set of location ids = one org-wide row.
- Checks run before any write; writes run in one DAO transaction (`beginTransaction`/`commitTransaction`/`rollBackTransaction` from `EntityManagerHelperTrait`); holiday cache (`HolidayService::LEAVE_HOLIDAYS_CACHE_KEY_PREFIX`) cleared after commit and on rollback.
- New lang strings go in `installer/Migration/Fork/LocationHolidays/lang-string/leave.yaml` (group `leave`); a value must not equal any existing value in any installer yaml (case-sensitive compare is not enough: avoid near-duplicates too).
- Every PHP/Vue file keeps the GPL header. Run `php-cs-fix` before each commit and revert any files it touches outside this task. Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Tests: `.superpowers/rel/run.sh "cd .. && php src/vendor/bin/phpunit --testsuite Leave --filter <X>"`; never two PHPUnit runs at once. Jest: `cd src/client && npx jest src/orangehrmLeavePlugin`.
- Fixtures use fictional names; no real people, clients or hostnames.

## Review Focus

1. A recurring holiday stored as 2025-01-26 (Pune) and 2026-01-26 (Indore): list, Edit and Delete must all treat it as one holiday (Task 1 `testRecurringRowsOfDifferentYearsAreOneGroup`, Task 3 `testGroupedListMergesRecurringYears`).
2. Location C already has "Local fair" on a date; adding "Holi" for A and B on that date (3 locations) must be refused as all-locations, before anything is written (Task 1 `testGroupRefusedWhenTargetPlusOthersCoverEveryLocation`).
3. Editing a two-location group (no other changes) must pass the live date check and the save (Task 3 `testValidationLeavesOutTheWholeGroup`, Task 1 `testUpdateGroupUnchangedIsValid`).
4. A failure mid-write (e.g. second insert throws) leaves the stored group exactly as before and the cache cleared (Task 1 `testFailedGroupWriteRollsBack`).
5. Ungrouped list calls return the same rows and fields as before (Task 3 `testUngroupedListUnchanged`, both APIs).

---

### Task 1: Holiday groups in the service and DAO

**Files:**
- Create: `src/plugins/orangehrmLeavePlugin/Service/HolidayGroup.php` (pure helpers, no DB)
- Modify: `src/plugins/orangehrmLeavePlugin/Dao/HolidayDao.php`, `src/plugins/orangehrmLeavePlugin/Service/HolidayService.php`
- Test: `src/plugins/orangehrmLeavePlugin/test/Service/HolidayGroupTest.php` (new), `test/Service/HolidayServiceTest.php`, `test/Dao/HolidayDaoTest.php`

**Interfaces:**
- Produces:
  - `HolidayGroup::holidayKey(Holiday $h): string` and `HolidayGroup::optionalKey(OptionalHoliday $o): string`.
  - `HolidayGroup::normaliseLocationIds(array $ids, array $allLocationIds): array` → sorted distinct ids, or `[]` meaning org-wide when empty or equal to the full set.
  - `HolidayGroup::group(array $rows, callable $key): array` → list of `['rows' => Entity[] (ascending id), 'ids' => int[], 'locations' => [['id'=>int,'name'=>string]] sorted by name ([] for org-wide)]`, in first-seen order.
  - `HolidayDao::getGroupOf(Holiday $holiday): Holiday[]` (rows matching its key, ascending id; recurring matched on month-day).
  - `HolidayDao::getAllLocationIds(): int[]`.
  - `HolidayDao::getSameDateHolidays(DateTime $date, bool $recurring, int|array|null $exclude)`: the exclusion also takes an id list (`NOT IN`); existing int/null callers and tests unchanged.
  - `HolidayDao::writeHolidayGroup(Holiday[] $save, int[] $deleteIds): void` (transaction; `catch (Throwable)` → rollback → rethrow; a failed flush closes the EM, so tests assert through a fresh query helper).
  - `HolidayService::getHolidayGroups(DateTime $from, DateTime $to, ?int $locationId, bool $orgWideOnly, int $limit, int $offset): array{items: array, total: int}`: rows from the cached, year-expanded `searchHolidays()` with limit 0 and no location filter; grouped with the **list key** `holidayKey($h) . '|' . $h->getDate()->format('Y-m-d')` (so a recurring holiday shown in two years of a range stays two items, while base years 2025/2026 shown in 2027 merge); then filtered (`locationId` = groups containing it; `orgWideOnly` = org-wide groups), sorted by date then lowest id, paged (`limit` 0 = all). `items` are `HolidayGroup::group` entries.
  - `HolidayService::validateHolidayGroup(DateTime $date, bool $recurring, array $locationIds, array $excludeIds): ?array` → `null` or `['reason' => 'clash'|'allLocations', 'location' => ?['id'=>int,'name'=>string]]`; `$locationIds` already normalised.
  - `HolidayService::createHolidayGroup(string $name, DateTime $date, bool $recurring, int $length, array $locationIds): Holiday[]`.
  - `HolidayService::updateHolidayGroup(Holiday $row, string $name, DateTime $date, bool $recurring, int $length, array $locationIds, ?array $loadedIds): Holiday[]` (saved rows, ascending id).
  - Both create/update throw `HolidayGroupException` (new, in `Service/`, carries `getReason(): string`, `getLocation(): ?array`) when the check fails.
  - `validateHoliday(Holiday)` keeps its signature and return values, now delegating to `validateHolidayGroup` with one location (or `[]`) and `[$id]`.

- [ ] **Step 1: Write the failing tests**

`HolidayGroupTest` (plain `TestCase`):
- `testRecurringRowsOfDifferentYearsAreOneGroup`: two recurring holidays "Republic Day", length 8, dates 2025-01-26 and 2026-01-26 → same `holidayKey`; non-recurring same pair → different keys.
- `testNormaliseLocationIds`: `([3, 1, 3], [1, 2, 3])` → `[1, 3]`; `([3, 2, 1], [1, 2, 3])` → `[]`; `([], [1, 2])` → `[]`.
- `testGroupSortsLocationsByNameAndKeepsIds`: rows Pune(id 7), Indore(id 5) same key → one group, `ids` `[5, 7]`, `locations` names `['Indore', 'Pune']`; an org-wide row → `locations` `[]`.

`HolidayServiceTest` (DB; locations A, B, C; add fixture rows as needed):
- `testGroupRefusedWhenTargetPlusOthersCoverEveryLocation`: C has "Local fair" on 2027-03-10; `validateHolidayGroup(2027-03-10, false, [A, B], [])` → `['reason' => 'allLocations', 'location' => null]`; `createHolidayGroup('Holi', …, [A, B])` throws and no "Holi" row exists.
- `testGroupClashNamesTheLocation`: B has a holiday on 2027-04-01; `validateHolidayGroup(…, [A, B], [])` → reason `clash`, location `['id' => B, 'name' => 'B…']`.
- `testOrgWideTargetClashesWithAnyRow`: any row on the date → `clash`, location `null`.
- `testCreateGroupWritesOneRowPerLocation`: `[A, B]` → 2 rows, same name/date/length/recurring; `[A, B, C]` and `[]` → 1 org-wide row.
- `testUpdateGroupUnchangedIsValid`: group A+B, update with same fields and `[A, B]` → no exception, same 2 ids.
- `testUpdateGroupAddsAndRemovesOneLocation`: group A+B → `[A]` deletes B's row, keeps A's id; then `[A, C]` adds C.
- `testUpdateGroupToOrgWideAndBack`: A+B → `[]` leaves one row (lowest id) org-wide; then → `[A, B]` turns it into A and inserts B.
- `testUpdateGroupDeletesExtraOrgWideRows`: two org-wide rows same key (insert by SQL) → update to `[A]` leaves exactly one row, for A.
- `testUpdateGroupMovesDateOfEveryRow`: recurring group stored in 2025 and 2026 → update date 2027-01-26 → both rows dated 2027-01-26.
- `testUpdateGroupOnlyTouchesLoadedIds`: group A+B; a third same-key row for C inserted after load; update with `loadedIds` = [A's id, B's id] and `[A]` → B deleted, C untouched.
- `testValidateHolidayUnchangedForSingleRows`: the existing single-row cases still return `null` / `clash` / `allLocations` (keep existing tests green).

`HolidayDaoTest`:
- `testSameDateHolidaysExcludesIdList`: `getSameDateHolidays(date, false, [id1, id2])` leaves both out.
- `testFailedGroupWriteRollsBack`: a test subclass of `HolidayDao` whose `persist` throws on the second call; `writeHolidayGroup([new A, new B], [existingId])` throws; the stored rows (including `existingId`) are as before.

`HolidayServiceTest` also:
- `testFailedGroupWriteClearsCache`: service with that failing DAO and a real cache holding a `leave.holidays` key → `createHolidayGroup` throws and the key is gone.
- `testHolidayGroupsListKeepsYearsApart`: one recurring holiday, range 2027-01-01..2028-12-31 → 2 items; base years 2025 (A) and 2026 (B), range 2027 → 1 item with both locations.

Fixtures: extend `test/fixtures/HolidayService.yml` (locations Colombo, Kandy, Galle) with rows on fresh 2027 dates; duplicate org-wide rows for the extra-rows test are inserted with a DBAL `insert` inside the test (fixture loading replaces tables).

- [ ] **Step 2: Run the tests, verify they fail**

Run: `.superpowers/rel/run.sh "cd .. && php src/vendor/bin/phpunit --testsuite Leave --filter 'HolidayGroupTest|HolidayServiceTest|HolidayDaoTest'"`
Expected: FAIL (class/method not found).

- [ ] **Step 3: Implement**

`validateHolidayGroup` follows the spec's "Checks" steps 1-5 exactly (E from `getSameDateHolidays` minus `excludeIds`; R4 as `|T ∪ locations(E)| < getLocationCount()`). `updateHolidayGroup` row reuse order (spec "Update"): rows whose location is in the target keep their id; remaining targets reuse the remaining rows in ascending id order; leftovers deleted; missing targets inserted. The group acted on = `getGroupOf($row)` ∩ `$loadedIds` when given. Cache cleared after `writeHolidayGroup` returns and in a `finally`.

- [ ] **Step 4: Run the tests, verify they pass**

Same command. Expected: PASS. Then the whole Leave suite: `--testsuite Leave` → OK.

- [ ] **Step 5: Commit**

`feat(leave): holiday groups across several locations (service and DAO)`

---

### Task 2: Optional holiday groups in the service and DAO

**Files:**
- Modify: `src/plugins/orangehrmLeavePlugin/Dao/OptionalHolidayDao.php`, `src/plugins/orangehrmLeavePlugin/Service/OptionalHolidayService.php`
- Test: `src/plugins/orangehrmLeavePlugin/test/Service/OptionalHolidayServiceTest.php`

**Interfaces:**
- Consumes: `HolidayGroup::optionalKey`, `normaliseLocationIds`, `group`; `HolidayGroupException` (Task 1); `HolidayDao::getAllLocationIds()`.
- Produces:
  - `OptionalHolidayDao::getGroupOf(OptionalHoliday $o): OptionalHoliday[]`, `OptionalHolidayDao::writeOptionalHolidayGroup(OptionalHoliday[] $save, int[] $deleteIds): void` (transaction, `catch (Throwable)`).
  - `OptionalHolidayDao::getSameDateOptionalHolidays(DateTime $date, int|array|null $exclude)` (id list allowed, as Task 1).
  - `OptionalHolidayService::getOptionalHolidayGroups(?DateTime $from, ?DateTime $to, ?int $locationId, bool $orgWideOnly, string $sortField, string $sortOrder, int $limit, int $offset): array{items: array, total: int}`: raw DAO rows, no limit, no location filter; key `optionalKey`; filter, then sort by `sortField` (`optionalHoliday.date` or `optionalHoliday.name`) and `sortOrder`, tie-break lowest id; page (`limit` 0 = all).
  - `OptionalHolidayService::validateOptionalHolidayGroup(DateTime $date, array $locationIds, array $excludeIds): ?array` (spec steps 1-4, O1, no R4; same return shape as Task 1).
  - `OptionalHolidayService::createOptionalHolidayGroup(string $name, DateTime $date, array $locationIds): OptionalHoliday[]`, `updateOptionalHolidayGroup(OptionalHoliday $row, string $name, DateTime $date, array $locationIds, ?array $loadedIds): OptionalHoliday[]` (same row-reuse order as Task 1).
  - `validateOptionalHoliday(OptionalHoliday)` keeps its signature, delegating.

- [ ] **Step 1: Write the failing tests** in `OptionalHolidayServiceTest`: `testOptionalGroupCreateSomeAllNone` (2 rows / 1 org-wide / 1 org-wide), `testOptionalGroupClashNamesTheLocation`, `testOptionalOrgWideClashesWithAnyRow`, `testOptionalUpdateAddsAndRemovesOneLocation`, `testOptionalUpdateUnchangedIsValid`, `testOptionalUpdateOnlyTouchesLoadedIds`, `testOptionalFailedWriteRollsBack` (failing DAO subclass, as Task 1), `testOptionalEveryLocationIsOrgWide`, `testOptionalGroupsSortAndPage`; existing tests stay green.
- [ ] **Step 2: Run, verify they fail** — `--filter OptionalHolidayServiceTest` → FAIL.
- [ ] **Step 3: Implement** per the interfaces.
- [ ] **Step 4: Run, verify they pass**, then `--testsuite Leave` → OK.
- [ ] **Step 5: Commit** `feat(leave): optional holiday groups across several locations`

---

### Task 3: REST endpoints

**Files:**
- Modify: `src/plugins/orangehrmLeavePlugin/Api/HolidayAPI.php`, `Api/OptionalHolidayAPI.php`, `Api/HolidayDateValidationAPI.php`
- Create: `src/plugins/orangehrmLeavePlugin/Api/Model/HolidayGroupModel.php`, `Api/Model/OptionalHolidayGroupModel.php` (normalise a Task 1 group: the lowest-id row's usual model fields + `ids` + `locations`)
- Test: `test/Api/HolidayAPITest.php`, `test/Api/HolidayDateValidationAPITest.php`, `test/Api/OptionalHolidayAPITest.php` (create if absent, following `HolidayAPITest`'s style)

**Interfaces:**
- Consumes: Task 1 and Task 2 services.
- Old paths stay: a create or update **without** `locationIds` takes the existing single-row path (`validateHoliday` / `validateOptionalHoliday`, `saveHoliday`), so existing mocked tests of those paths keep working.
- Grouped items carry no single `location` field (it would be misleading); they carry `locations`.
- Produces (HTTP, both `/api/v2/leave/holidays` and `/api/v2/leave/optional-holidays`):
  - `GET ?grouped=true` (`BOOL_VAL`): grouped items `{…usual fields of lowest-id row, ids: int[], locations: [{id, name}]}`; `meta.total` = group count; 422 if combined with `empNumber`, `currentEmployee` or `includeOrgWide`.
  - `GET /{id}`: usual fields + `ids` + `locations` of its group.
  - `POST` body `locationIds?: int[]` (each `ENTITY_ID_EXISTS` Location), old `locationId` accepted when `locationIds` absent; returns the grouped model.
  - `PUT /{id}` body adds `locationIds?: int[]`, `ids?: int[]`; with `locationIds` → group update, returns grouped model (`id` = lowest surviving id); without → old single-row update.
  - A failed group check → 422 on `date` with the reason; the validation endpoint carries the location.
  - `GET /api/v2/leave/validation/holiday-date`: new `locationIds[]` (wins over `locationId`), `holidayId` expanded to its group's ids; response `{valid, reason, location: {id, name}|null}`.

- [ ] **Step 1: Write the failing tests**
  - `testUngroupedListUnchanged` (both APIs): same rows/fields as before for a range with a two-location group.
  - `testGroupedListMergesRecurringYears`: recurring rows 2025/2026 for two locations, list range 2027 → one item, `ids` both, `locations` both sorted by name.
  - `testGroupedListFilterPagingTotal`: three groups, one including location A; `grouped=true&locationId=A` → that group with all its locations; `orgWideOnly=true` → only org-wide; `limit=1&offset=1` pages groups; `total` = groups.
  - `testGroupedOptionalSortsByRequestedField`: `sortField=optionalHoliday.name&sortOrder=DESC`.
  - `testGroupedRejectsEmployeeFilters`: `grouped=true&currentEmployee=true` → 422.
  - `testCreateWithLocationIds` (some/all/none, duplicate ids, unknown id → 422, old `locationId` still works).
  - `testUpdateGroupViaApi`: add one location, remove the `{id}` row's location → response `id` = surviving lowest id.
  - `testValidationLeavesOutTheWholeGroup`: group A+B, `holidayId` = A's id, `locationIds=[A,B]`, same date → valid; `locationIds=[A,B]` with B clashing elsewhere → `reason clash`, `location` B.
  - `testBothLocationParamsLocationIdsWins`, `testValidationLocationIdAloneStillWorks`, `testGroupedRejectsIncludeOrgWideAndEmpNumber`, `testUpdateWhenLoadedIdsLackTheUrlId` (acts on the loaded ids that are in the group).
  - These group-path API tests use the real services over the fixtures (as `HolidayServiceTest` does), not mocks.
- [ ] **Step 2: Run, verify they fail** — `--filter 'HolidayAPITest|OptionalHolidayAPITest|HolidayDateValidationAPITest'` → FAIL.
- [ ] **Step 3: Implement**; OpenAPI: `grouped`, `locationIds`, `ids` params, and `@OA\Schema` for `Leave-HolidayGroupModel` / `Leave-OptionalHolidayGroupModel` following `HolidayModel.php:28-44`.
- [ ] **Step 3b: Update existing mocked tests** whose expectations change: `HolidayDateValidationAPITest` (`testValidDate`, `testClash`, `testUpdateExcludesSelf`: the response gains `location`, and the endpoint now calls `validateHolidayGroup`); any `HolidayAPITest` case the new branches touch. Keep each test's intent.
- [ ] **Step 4: Run, verify they pass**, then `--testsuite Leave` → OK.
- [ ] **Step 5: Commit** `feat(leave): holiday APIs take several locations and list grouped`

---

### Task 4: Screens, lang strings, docs

**Files:**
- Modify: `src/client/src/orangehrmLeavePlugin/pages/configure/holiday/Holiday.vue`, `SaveHoliday.vue`, `EditHoliday.vue`, `pages/configure/optionalHoliday/OptionalHoliday.vue`, `SaveOptionalHoliday.vue`
- Modify: `installer/Migration/Fork/LocationHolidays/lang-string/leave.yaml`, `docs/fork-location-holidays.md`, `docs/fork-leave-policy.md`
- Create: `src/client/src/orangehrmLeavePlugin/util/holidayGroups.ts` (pure: list normaliser → `{…, ids, locationNames}`, flatten delete ids, save payload builder, clash message chooser `(reason, location, t) => string`)
- Test (all new): `src/client/src/orangehrmLeavePlugin/util/__tests__/holidayGroups.spec.ts` for the pure logic; `pages/configure/holiday/__tests__/EditHoliday.spec.ts` and `pages/configure/optionalHoliday/__tests__/SaveOptionalHoliday.spec.ts`, one or two mount tests each, set up like `src/client/src/orangehrmLeavePlugin/components/__tests__/OptionalHolidayPicker.spec.ts` (shallowMount; `jest.mock` of `@ohrm/oxd`, the api service, `useLocale`, rules).

**Interfaces:**
- Consumes: Task 3 HTTP contract.
- Produces: lang keys (ICU params: check an existing `{name}` string in `installer/Migration/Fork/LocationHolidays/lang-string/leave.yaml` or core `leave.yaml` for style) `leave.holiday_location_clash` (value `'{location} already has a holiday on this date'`), `leave.optional_holiday_location_clash` (value `'{location} already has an optional holiday on this date'`), `leave.locations_hint` (value `'Leave empty for all locations'`). Check each value is unique across `installer/**/lang-string/*.yaml` before use.

- [ ] **Step 1: Write the failing Jest tests** (pure-logic cases in `holidayGroups.spec.ts`; mount cases in the two page specs)
  - Holiday list: requests `grouped: true`; Location cell shows "Indore, Pune" from `locations`, "All Locations" (`leave.all_locations`) for `[]`; row delete and bulk delete send the flattened `ids`; filter "Org Wide" still sends `orgWideOnly`.
  - EditHoliday: preselects the group's locations from GET one; save sends `locationIds` and `ids`; date check sends `locationIds[]` and `holidayId`; a `clash` with `location` shows "Pune already has a holiday on this date".
  - SaveHoliday (add): multi-select has no id-0 option; empty sends `locationIds: []`.
  - SaveOptionalHoliday: add and edit send `locationIds` (+ `ids` on edit); the client date check leaves out every id of the group and tests each selected location.
  - Same list assertions for OptionalHoliday.vue.
- [ ] **Step 2: Run, verify they fail** — `cd src/client && npx jest src/orangehrmLeavePlugin` → FAIL.
- [ ] **Step 3: Implement**: `type="multiselect"` field (as in `orangehrmWfoPlugin/components/AssignmentRuleDialog.vue`), hint text below it, the lang strings, and the doc sections (grouping, API params, deploy step: run `php bin/console orangehrm:leave:location-holidays-schema` then `cache:clear`).
- [ ] **Step 4: Run Jest and eslint** — all Leave suites pass; `npx eslint` on changed files clean. Check the new values with `grep -rn "value: '<text>'" installer/` → only the new line.
- [ ] **Step 5: Commit** `feat(leave): holiday screens pick several locations`; then `yarn build` and commit `build: rebuild frontend for holiday locations` separately.
