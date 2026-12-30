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
- No schema change, no migration.

## Approaches

- **A. Link table** (one holiday row, many locations): the clean model, but every holiday reader
  (holiday DAO, optional holiday DAO, WFO input loader) and the leave calculations on live change,
  plus a migration. Deferred.
- **B. Rows per location, grouped for display (chosen by the user)**: storage unchanged; the API
  groups rows for the admin list and saves a group as several rows. The user's direction: group in
  the controller, add a display field, keep the location array for the front end.

## Design

### The group

Rows are one holiday when they share:
- holidays: name, date, recurring, length;
- optional holidays: name, date.

A group is either one org-wide row or one row per location. Two holidays entered separately with
the same name, date and settings merge into one on the list (they mean the same holiday).

### List (`GET /api/v2/leave/holidays`, `GET /api/v2/leave/optional-holidays`)

- New query flag `grouped=true`, sent only by the two admin list pages. Without it the endpoints
  behave exactly as today (other screens depend on that).
- With it: the API loads every matching row in the range, groups them, then sorts and pages the
  groups; `total` counts groups.
- Each grouped item has the usual holiday fields (the first row's `id`) plus:
  - `ids`: every row in the group;
  - `locations`: `[{id, name}]` sorted by name, `[]` when org-wide;
  - `locationNames`: the display text, "Indore, Pune", or the existing org-wide label.
- A location filter keeps the groups that include that location, and still lists all of their
  locations. "Org Wide" keeps org-wide groups.

### Get one (`GET .../{id}`)

Adds `ids`, `locations` and `locationNames` of the row's group, so Edit can show every location.

### Create (`POST`)

- Body takes `locationIds` (int array, may be empty). The old `locationId` is still accepted
  when `locationIds` is absent.
- Empty, or every location in `ohrm_location`: one org-wide row. Otherwise one row per location.
- All rows are saved in one transaction, or none.

### Update (`PUT .../{id}`)

- The row's group is found from the stored row (by the group key above).
- Body: name, date, recurring, length (holidays) and `locationIds`.
- In one transaction: rows of locations still selected are updated (keep their ids); rows of
  removed locations are deleted; new locations get new rows. Org-wide to locations: the org-wide
  row becomes the first location's row. Locations to org-wide (empty or all): one row is kept as
  the org-wide row, the rest are deleted.
- Without `locationIds` in the body, only the one row is updated, as today.

### Checks

- Each saved row is checked with the existing rules (holidays R2-R4, optional holidays O1), with
  the group's own rows left out of the comparison.
- A clash names the location ("Pune already has a holiday on this date").
- Holidays R4 (a holiday on every location must be org-wide) is met by saving all as org-wide.

### Delete

Unchanged endpoint; the list sends every id of the selected groups.

### Screens

- Holiday list, Optional Holiday list: send `grouped=true`; Location column shows
  `locationNames`; delete sends `ids`.
- Save Holiday, Edit Holiday, Save Optional Holiday (add and edit): the location field becomes a
  multi-select; empty = org-wide (hint text says so).

### Cache

Every save or delete clears the holiday cache, as today.

## Left to the builder

- Where the grouping lives (a small shared helper used by both APIs is expected).
- Lang strings for the hint and the per-location clash text; values must not equal any existing
  value in any installer yaml.
- Tests: grouping (sort, paging, total, filter), create (some, all, none), update (add one, remove
  one, all, none, org-wide to locations), the clash naming a location, ungrouped callers
  unchanged, Jest for the multi-select and the list column.
