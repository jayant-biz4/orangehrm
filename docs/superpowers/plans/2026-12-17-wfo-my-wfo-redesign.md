# My WFO Redesign (desktop) and Exception Dialog Fix Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:**
- Rebuild My WFO as the approved one-screen dashboard: This Week tiles, Today, Upcoming Office Days by week, and Missed Office Days with exception actions.
- Turn "Apply for Exception" into a "WFO Exceptions" page that holds the form plus the employee's exceptions, where a pending exception can be edited.
- Fix the HR exception dialog on Requests.

**Architecture:**
- `/my/summary` gains four computed blocks: `thisWeek`, `today`, `upcomingOfficeDays`, `missedDays`. They are built in a new `MyWfoService` from stored day rows, the live overlay (`ReportService::overlay`), holidays, optional holidays and exceptions.
- `ExceptionService` gains `update()` for PENDING exceptions.
- The two pages and the dialog are Vue changes.

**Tech Stack:** PHP 8.2, Doctrine/DBAL, Vue 3 Options API + oxd, PHPUnit, Jest.

**Design:** the approved mockups at https://claude.ai/artifact/TMrg2o9NXhuhnsGSwQDk4C (artboards "My WFO (desktop)" and "WFO Exceptions tab (desktop)"). Requirements: FR-3.8, FR-7.1–7.3, FR-9.7. The user's feedback (2026-12-17) is the binding source:
1. Don't show the policy name.
2. Fit one screen vertically.
3. "This Week" tiles with tick/cross overlays, plus today's status beside them.
4. Upcoming office days as tiles grouped in week boxes, with distinct colours for holiday, optional holiday and exception applied.
5. Previous missed office days with apply/edit exception, made-up days in a different colour, the last 6.
6. My applications move to a tab named "WFO Exceptions" (renamed from Apply for Exception).
7. In the HR exception dialog: proper styling, no raw `recruitment.history` key, a bigger dialog, and the employee's last 8 exceptions at the bottom.

**Branch:** `feat/wfo-evaluation` (HEAD `35469a9f3`). This plan runs before the step 4 plan. Mobile is out of scope.

## Global Constraints

- GPL header, `Fork patch (WFO)`, `php-cs-fix`, Asia/Kolkata dates through `WfoClock`, one test run at a time.
- Lang values must be unique across all installer lang yaml files. New keys go in `installer/Migration/Fork/Wfo/lang-string/wfo.yaml` under group `wfo`.
- Only `wfo` and `general` lang groups load on WFO pages. Never use another module's key (the `recruitment.history` bug).
- `/my/*` reads only `authUser.empNumber`; no employee → 403 (T-R48). Edit/cancel by `(id, authUser.empNumber)`, mismatch → 404 (T-R26).
- A 422 carries the specific message in `error.message`.
- Pages say "Results update nightly" where stored results show.
- oxd components and existing OrangeHRM classes first (`orangehrm-card-container`, `orangehrm-main-title`, `oxd-grid`). Page-specific styles go in a scoped `<style lang="scss">`. Colours from the mockup:

| Use | Background | Border | Text |
|---|---|---|---|
| Attended | `#e7f4ea` | `#b7dcc0` | badge `#2f8a46` |
| Missed | — | — | badge `#c8372d` |
| Made up | — | — | badge `#c27a00` |
| Excused/waived | — | — | badge `#2f6fb5` |
| Violation | — | — | badge `#5b1e1a` |
| Holiday | `#ece6fb` | `#7b61c9` | — |
| Optional holiday | `#fff7dd` | dashed `#b08400` | — |
| Exception applied | `#e5f0fb` | `#2f6fb5` | — |
| Make-up day | — | `#ff7b1d` | — |
| Today | — | 2px `#ff7b1d` | — |

## Decisions (rulings, binding)

1. **`thisWeek`:** the current Monday–Sunday, work-week days only (full or half). Each day: `{date, officeDay: bool, status|null, statusReason|null, isToday}`.
   - `officeDay` = a stored or overlaid row with `expected` ≠ `NONE`.
   - Status is the overlaid status (`ReportService::overlay`).
   - The header shows "x of y office days done", where x counts ATTENDED, ATTENDED_MANUAL, MADE_UP, EXCUSED and EXCUSED_PENDING, and y counts office days.
2. **`today`:** `{date, officeDay, status, punchIn: 'HH:mm'|null, nextOfficeDay: {date, holidayName|null}|null}`.
   - `punchIn` = the earliest presence today from the configured presence sources (the same query the overlay uses). Null if none.
   - Not an office day → "Not an office day".
3. **`upcomingOfficeDays`:** the next 8 dates after today that are expected (stored NOT_YET rows), plus named make-up dates (`makeup_named`) in the same span, merged and ascending, then cut to 8. Each entry: `{date, kind: 'OFFICE'|'MAKEUP', holiday: {name, half: bool}|null, optionalHoliday: {name}|null, exception: {id, status}|null}`.
   - Holidays come from the employee's location holidays; optional holidays from `OptionalHolidayService::getOptionalHolidayDatesForEmployee` (check its return shape).
   - The UI groups the entries by ISO week ("Week of <Monday>").
4. **`missedDays`:** the last 6 past expected days (date ≤ asOf, descending), each with status MISSED_OPEN, MADE_UP, VIOLATION, or EXCUSED with reason WAIVED. Each entry: `{date, status, windowEnd, makeupDay, flagNoApproval, exception: {id, status, category}|null, canApply, canEdit}`.
   - `canApply` = no active exception, and date ≥ today − `exception_backdate_days`.
   - `canEdit` = the exception is PENDING.
   - UI: Apply → `/wfo/applyException?date=YYYY-MM-DD`. Edit → `/wfo/applyException?id=<id>`. Otherwise "Too late to apply" (when `!canApply && !exception`), or nothing.
5. **Edit a pending exception:** `PUT /api/v2/wfo/my/exceptions/{id}` with body `{action:"update", category, reason, makeupDate|null}`. The existing cancel stays `{status:"CANCELLED"}`. Implement whichever shape fits the endpoint's current PUT and document it.
   - Only while PENDING (otherwise 422 "Only a pending exception can be changed.").
   - Same validation as apply; the date can't change.
   - Writes a history row, runs under the employee lock, and evaluates after commit. No email.
   - Attachments use the existing attachment endpoints.
6. **WFO Exceptions page:** the menu title "Apply for Exception" → "WFO Exceptions". The screen and `action_url` `applyException` stay, so the rename lives in `SchemaUpdate` and is idempotent.
   - Left: the apply form; in edit mode the date is read-only and Submit says "Save".
   - Right: "My exceptions", the existing `/my/exceptions` list (paged) with filter chips All / Pending / Decided and row actions Edit + Cancel (PENDING) or View (others; read-only dialog with attachments and history).
   - `?date=` preselects the date; `?id=` loads that exception into edit mode.
7. **My WFO page:**
   - Drop the policy name, the My applications section, and the old period cards, upcoming list and open make-ups list (`missedDays` covers them).
   - Keep the not-started / exempt / client-posting / go-live banners as one line above the dashboard.
   - The tab bar at the top is the WFO top menu, which already carries "My WFO" and "WFO Exceptions".
   - FLEX/BLOCK layouts come with step 4. For them `thisWeek` simply shows no office days.
8. **Fit one screen** at 1440×900 (OrangeHRM header and top menu included): tile heights ≤ 100px, table rows ≤ 44px, 6 missed rows, and no card padding above 20px.
9. **Exception dialog (Requests):**
   - Width ~880px (`:style` max-width or a class on `oxd-dialog`).
   - Two-column details: labels 14px semibold grey `#64728c`, values 14px. Attachments shows "None" when empty.
   - The decision area stays as is.
   - History heading uses new key `wfo.history` ("History"), with the same fix in `WfoHistoryPanel.vue`.
   - A new section "Recent exceptions for this employee" lists the last 8 other exceptions of that employee: date, category, status, make-up date, decided by. Source: `GET /api/v2/wfo/exceptions?empNumber=&limit=9&sortField=exception.date&sortOrder=DESC`, current one removed, cut to 8. Use whatever sort field the API exposes and add one if missing. Empty → "No other exceptions".

## Review Focus

1. **A missed day whose exception was rejected:** `exception` is null (only active ones count), so `canApply` follows the backdate rule (Task 1 test).
2. **Today before 23:30 with no punch yet:** status NOT_YET, `punchIn` null, label "Not in yet". After a punch, the overlay gives ATTENDED and `punchIn` 'HH:mm' (Task 1 test).
3. **Edit by another employee** → 404. **Edit an APPROVED exception** → 422 (Task 2 test).
4. **An upcoming office day that's a full holiday:** it shows as a holiday tile, not an office tile, and still counts among the 8 (Task 1 test).
5. **The exception dialog for an employee with no other exceptions:** the "No other exceptions" text, with no error (Task 5 Jest).

---

### Task 1: `MyWfoService` and the new `/my/summary` blocks

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/MyWfoService.php`
- Modify: `Api/WfoMySummaryAPI.php` (add `thisWeek`, `today`, `upcomingOfficeDays`, `missedDays`; keep existing keys for compatibility), `Api/Model/WfoMySummaryModel.php` (OpenAPI), `config/WfoPluginConfiguration.php`
- Test: `test/Service/MyWfoServiceTest.php`, `test/Api/WfoMySummaryAPITest.php`

**Interfaces:**
- Produces: `MyWfoService::getThisWeek(int $empNumber): array`, `getToday(int $empNumber): array`, `getUpcomingOfficeDays(int $empNumber, int $limit = 8): array`, `getMissedDays(int $empNumber, int $limit = 6): array`, with shapes per rulings 1–4.

- [ ] Tests (fixtures with a Tue/Thu FIXED schedule, today = Thu 2026-12-24 via `WfoClock` mock):
  - `testThisWeekMarksOfficeDaysAndToday`: Mon–Fri, Tue + Thu office days, Thu `isToday`.
  - `testTodayPunchInFromPresence`: a punch at 09:41 → `punchIn` '09:41', status ATTENDED. No punch → null and NOT_YET.
  - `testUpcomingIncludesHolidayOptionalHolidayExceptionAndMakeup`: 8 entries; a full holiday has `holiday.name`; an optional holiday has `optionalHoliday.name`; a pending exception has `exception.status` PENDING; a named make-up date has kind MAKEUP.
  - `testMissedDaysLastSixWithFlags`: 7 qualifying days → 6 returned, descending. A rejected exception → `exception` null. `canApply` is false past the backdate. `canEdit` is true for PENDING.
  - API: no employee → 403. The response carries the four keys.
- [ ] FAIL → implement → `tev.sh "--group Wfo"` PASS. Run php-cs-fix.
- [ ] Commit `feat(wfo): My WFO dashboard data in /my/summary`.

### Task 2: Edit a pending exception

**Files:**
- Modify: `Service/ExceptionService.php` (`update(int $empNumber, int $id, string $category, string $reason, ?string $makeupDate): WfoException`), `Api/WfoMyExceptionAPI.php` (PUT update action), `Service/WfoHistoryService.php` (action `UPDATED`, if actions are enumerated)
- Test: `test/Service/ExceptionServiceTest.php`, `test/Api/WfoMyExceptionAPITest.php`

- [ ] Tests:
  - `testUpdatePendingChangesFieldsAndWritesHistory`.
  - `testUpdateApprovedRefused` (422 "Only a pending exception can be changed.").
  - `testUpdateOtherEmployeesExceptionNotFound` (404).
  - `testUpdateValidatesMakeupDate` (the same message as apply).
  - API: cancel still works with the old body.
- [ ] FAIL → implement → Wfo group PASS. Run php-cs-fix.
- [ ] Commit `feat(wfo): employees can edit a pending exception`.

### Task 3: My WFO page redesign

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/pages/MyWfo.vue` (rewrite of the results area), `pages/__tests__/MyWfo.spec.ts`, lang strings
- Create (optional, if MyWfo.vue grows past ~400 lines): `components/WeekTiles.vue`, `components/UpcomingOfficeDays.vue`, `components/MissedDaysList.vue` with specs

- [ ] Jest:
  - The policy name isn't rendered.
  - This Week renders 5 tiles: the attended tile has the tick icon and class `--attended`, a missed tile the cross and `--missed`, today's tile `--today`. The header reads "1 of 2 office days done".
  - The Today card shows "You're in" + "Punched in at 09:41", or "Not in yet".
  - Upcoming groups into week boxes with the "Week of" label. Holiday, optional holiday, exception and make-up tiles carry their modifier classes. The legend shows.
  - Missed rows: Apply links to `/wfo/applyException?date=…`, Edit to `?id=…`, "Too late to apply" when neither applies. A made-up row has class `--made-up`.
  - No "My applications" section.
- [ ] FAIL → implement → Jest PASS, eslint, `yarn build`.
- [ ] Commits `feat(wfo): My WFO dashboard redesign` and `build: rebuild frontend for the My WFO redesign`.

### Task 4: WFO Exceptions page

**Files:**
- Modify:
  - `pages/ApplyException.vue` (form + list layout, edit mode, query params), `pages/__tests__/ApplyException.spec.ts`;
  - `installer/Migration/Fork/Wfo/SchemaUpdate.php` (`WFO_MENU_ITEMS` title "WFO Exceptions", plus an idempotent rename of the existing menu row), `test/Migration/SchemaUpdateTest.php`;
  - `Controller/ApplyExceptionController.php` (pass `date`, `id` query props).

- [ ] Tests:
  - PHP `testMenuItemRenamedToWfoExceptions`: after `apply()` twice, exactly one menu item titled "WFO Exceptions" with screen `applyException`, and none titled "Apply for Exception".
  - Jest:
    - `?date=` preselects the date;
    - `?id=` loads the exception, the date is disabled, Submit reads "Save", and it PUTs the update body;
    - the list renders with the filter chips (All / Pending / Decided change the `status` query);
    - Cancel PUTs `{status:"CANCELLED"}`;
    - View opens a read-only dialog with history.
- [ ] FAIL → implement → PHP + Jest PASS, eslint, `yarn build`.
- [ ] Commits `feat(wfo): WFO Exceptions page with edit and list` and `build: rebuild frontend for WFO Exceptions`.

### Task 5: Exception dialog fix on Requests

**Files:**
- Modify: `components/ExceptionDetail.vue`, `components/WfoHistoryPanel.vue` (`wfo.history`), lang (`wfo.history` "History", `wfo.recent_exceptions` "Recent exceptions for this employee", `wfo.no_other_exceptions`, `general.none` if missing; values must be unique), `pages/__tests__/Requests.spec.ts`; `Api/WfoExceptionAPI.php` sort field only if `exception.date` sorting is missing (with a test)

- [ ] Jest:
  - The dialog has the wide class.
  - The labels have the label class; Attachments shows "None" when empty.
  - The history heading reads "History" (the spec mock lang returns key text, so assert no `recruitment.` key is used).
  - The recent list calls `/exceptions` with `empNumber` and `limit` 9, excludes the open exception, shows at most 8 rows, and shows "No other exceptions" when empty.
- [ ] FAIL → implement → Jest PASS, eslint, `yarn build`.
- [ ] Commits `fix(wfo): exception dialog layout, history label, recent exceptions` and `build: rebuild frontend for the exception dialog`.

### Task 6: Docs

- [ ] `docs/fork-wfo.md`: the My WFO dashboard data (rulings 1–4), editing a pending exception, the WFO Exceptions page + menu rename (and its rollback row), and the dialog changes. Run `git add -f`. Commit `docs(wfo): My WFO redesign and WFO Exceptions`.
