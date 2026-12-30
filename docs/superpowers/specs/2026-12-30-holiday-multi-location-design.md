# Holidays and optional holidays for several locations

Branch `feat/holiday-multi-location` (from main). Ships with the biz4.16 release.

## Why

Many holidays will apply to every location except one. Today the Holiday and Optional Holiday
add/edit screens take one location, so HR enters the same holiday once per location and the list
shows it several times.

## Goal

- Add and Edit take several locations (multi-select). No location = org-wide, as now.
- The admin lists (Leave > Configure > Holidays, Optional Holidays) show each holiday once, with
  a Location column listing its locations ("Indore, Pune").
- On Edit, HR can add or remove a single location.

## Non-goals

- No change to how holidays are stored or read: one `ohrm_holiday` / `ohrm_optional_holiday` row
  per location stays. Leave length, attendance, accrual, WFO, the employee Holiday List, the
  dashboard widget and date-picker shading are untouched. A link table (one holiday, many
  locations) may come later.
- No schema change. New lang strings are seeded by the existing fork step.

## Approaches

- **A. Link table** (one holiday row, many locations): the clean model, but every holiday reader
  (holiday DAO, optional holiday DAO, WFO input loader) and the leave calculations on live change,
  plus a migration. Deferred.
- **B. Rows per location, grouped for display (chosen by the user)**: storage unchanged; the API
  groups rows for the admin list and saves a group as several rows. The user's direction: group in
  the controller, add a display field, keep the location array for the front end.

## Design

### The group

Rows are one holiday when they share the group key:
- holidays: name, recurring, length, and the date: the full date, or only month-day when recurring
  (R6: recurring rows stored in different base years are the same holiday);
- optional holidays: name, date.

The key is used everywhere: list grouping, get one, update, delete and the rows left out of the
checks. When a group is saved, every row gets the new date, so stored years line up.

### Normalising `locationIds`

`locationIds` is an int array; every id must exist in `ohrm_location` (422 otherwise). The server
removes duplicates. "Every location" means the distinct set equals the set of all location ids
(not equal counts). Empty or every location = one org-wide row. This applies to holidays and
optional holidays alike (a location added later then inherits it, R10).

### Checks (one whole-set check, before any write)

New `HolidayService::validateHolidayGroup(date, recurring, locationIds, excludeIds)` returns
`null` or `{reason, location}`:
1. `E` = the same-date rows (R6 matching on the new date and recurring), leaving out `excludeIds`
   (the stored group's ids).
2. `T` = the normalised target set.
3. Org-wide target: `E` must be empty (R2, reason `clash`).
4. Otherwise `E` has no org-wide row (R2, `clash`) and no row for a location in `T` (R3,
   `clash`, with that location).
5. R4: `|T ∪ locations(E)| < locationCount`, else `allLocations`. (A target that is itself every
   location never gets here: it was normalised to org-wide.)

The single-row `validateHoliday()` keeps its signature and calls it with one location. Optional
holidays get `OptionalHolidayService::validateOptionalHolidayGroup(date, locationIds, excludeIds)`
with steps 1-4 (O1), no R4.

### Live validation (the date field)

- `GET /api/v2/leave/validation/holiday-date` takes `locationIds[]` (replaces `locationId`, which
  is still accepted alone) and `holidayId`; the server expands `holidayId` to its group's ids and
  leaves them out. It runs `validateHolidayGroup`. The response adds `location: {id, name}|null`.
- Optional holidays keep their client-side check (as today), changed to leave out every id of the
  group (`ids` from get one) and to test each selected location; the save is checked on the server
  anyway.
- The pages show `$t('leave.holiday_location_clash', {location})` when a location is named,
  otherwise the existing texts; for R4 the existing `holiday_all_locations` text stays (cause is
  the other locations' holidays).

### List (`GET /api/v2/leave/holidays`, `GET /api/v2/leave/optional-holidays`)

- New query flag `grouped` (`BOOL_VAL`), sent only by the two admin list pages. Without it the
  endpoints behave exactly as today (date pickers, employee Holiday List, widget, WFO depend on it).
  `grouped` with `empNumber`, `currentEmployee` or `includeOrgWide` is a 422.
- With it: load every row in the range with no location filter and no limit (sizes are small; an
  optional-holiday call with no range loads the table), group, then keep the groups whose
  locations contain `locationId`, or the org-wide groups for `orgWideOnly`; then sort and page in
  PHP. `total` counts groups.
- Sort: holidays by date then lowest id (as today); optional holidays by the requested
  `sortField`/`sortOrder` (date or name), tie-break lowest id.
- The list groups by the key plus the shown date, so a recurring holiday in a range spanning two
  years is two items (one per year, as today), while base years 2025/2026 shown in 2027 merge.
- Each item: the usual fields of the group's lowest-id row (no single `location`), plus `ids` (all rows) and `locations`
  (`[{id, name}]` sorted by name, `[]` when org-wide). The client builds the Location text from
  `locations` (empty = `$t('leave.all_locations')`, as today) so it is translated.

### Get one (`GET .../{id}`)

Adds `ids` and `locations` of the row's group.

### Create (`POST`)

- Body takes `locationIds`; the old `locationId` is still accepted when `locationIds` is absent;
  if both are sent, `locationIds` wins.
- Checks first (above), then one row per location, or one org-wide row, in one transaction.

### Update (`PUT .../{id}`)

- Body: the fields plus `locationIds` and `ids` (the group the client loaded). The server acts on
  `ids ∩` the stored group of `{id}`, so a same-key row added by someone else meanwhile is left
  alone. Without `ids` it uses the stored group.
- Without `locationIds`, only the one row is updated, as today.
- Checks first, with the group's ids left out. Then in one transaction: rows whose location is in
  the target keep their id; remaining target locations (or the org-wide row) reuse the remaining
  rows in ascending id order; any rows left over (including extra org-wide rows) are deleted; new
  rows are inserted for what is still missing. Every row gets the new name, date, recurring and
  length.
- The response is the grouped model of the saved group; `id` = its lowest surviving id (the
  `{id}` row may have been deleted).

### Delete

Unchanged endpoint; both delete paths on the list (row and bulk) send every id of the selected
groups.

### Transactions and cache

Group create, update and delete run in a DAO method between `beginTransaction` and
`commitTransaction`, rolling back on any exception. The holiday cache (`leave.holidays`) is cleared
after commit and on rollback. Optional holidays have no cache.

### Screens

- Holiday list, Optional Holiday list: send `grouped=true`; the normaliser keeps `ids` and
  `locations`; the Location column shows the names; delete sends `ids`. The list filter keeps
  id 0 = Org Wide (`orgWideOnly`).
- Save Holiday, Edit Holiday, Save Optional Holiday (add and edit): the location field becomes a
  multi-select with no id-0 option; empty = all locations (hint text says so); Edit preselects the
  group's locations and sends `ids` on save.

### Lang strings and deploy

New strings (`holiday_location_clash`, `optional_holiday_location_clash`, the multi-select hint) go in
`installer/Migration/Fork/LocationHolidays/lang-string/leave.yaml`, seeded by the existing
idempotent `orangehrm:leave:location-holidays-schema`. Deploy: run it, then `cache:clear`. No
schema change. Values must not equal any existing value in any installer yaml.

## Left to the builder

- Where the grouping lives (a small shared helper used by both APIs is expected).
- Tests: grouping (recurring years, sort, paging, total, filter), create (some, all, none,
  duplicates, unknown id), update (add one, remove one, all, none, org-wide to locations, extra
  org-wide rows, `{id}` row deleted, `ids` guard), the whole-set check (the R4 example: C already
  has a holiday, add A+B → refused), the live validator with a group, rollback leaves nothing,
  ungrouped callers unchanged, Jest for the multi-select, the list column and delete ids.
