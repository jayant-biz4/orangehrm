# Optional Holiday Tiles Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace From/To date inputs with a tile picker of the employee's optional holidays when the leave type is Optional Holiday, on Apply and Assign Leave.

**Architecture:** One new read-only REST endpoint returns the employee's optional holidays in a date range with a per-day status and the Optional Holiday balance. Page controllers pass the configured optional leave type id as a prop. A new Vue component `OptionalHolidayPicker` replaces the date/duration inputs when that type is selected; it sets `fromDate = toDate` and full-day duration so the existing submit path is unchanged.

**Tech Stack:** PHP 8.2, Doctrine, OrangeHRM REST v2 endpoints, Vue 3 + oxd, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-22-optional-holiday-tiles-design.md`

## Global Constraints

- Fork patches: mark touched upstream files with `// Fork patch (optional holiday tiles)` (PHP) or `<!-- Fork patch (optional holiday tiles) -->` (Vue).
- Every new PHP / `.vue` file carries the GPL header copied from an existing file.
- Run `php devTools/core/console.php php-cs-fix` before each commit (inside docker).
- No hard-coded leave type ids in the frontend.
- Statuses exactly: `available`, `past`, `pending`, `scheduled`, `taken` (server); `selected`, `blocked` are client-only.
- Server-side leave rules are not changed.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Never run two PHPUnit runs at once (shared DB container `ohrmtest-mysql`).
- Test commands (from the worktree root):
  - PHPUnit: `docker run --rm --network ohrmtest-int -v "$PWD":/app -w /app ohrm-php82-test php src/vendor/bin/phpunit -c phpunit.xml --testsuite Leave` (use `--filter` while iterating)
  - Jest: `cd src/client && yarn test:unit <path>` (check `package.json` for the exact script name)

## Review Focus

1. Employee with no location: only org-wide holidays appear (no error).
2. Supervisor or ESS asking for another employee they cannot access → 403, never data.
3. Holiday with own leave that is rejected/cancelled → `available` (or `past`), not taken.
4. Half-day leave of another type on the holiday date does not change the tile status (only Optional Holiday type leave counts).
5. Switching leave type away from Optional Holiday and back restores normal date inputs and clears the picked date.

---

### Task 1: Optional holiday picks endpoint

**Files:**
- Modify: `src/plugins/orangehrmLeavePlugin/Dao/LeavePolicyDao.php` (add method)
- Modify: `src/plugins/orangehrmLeavePlugin/Service/OptionalHolidayService.php` (add method)
- Create: `src/plugins/orangehrmLeavePlugin/Api/OptionalHolidayPickAPI.php`
- Modify: `src/plugins/orangehrmLeavePlugin/config/routes.yaml` (route `apiv2_leave_optional_holiday_picks`)
- Create: `installer/Migration/Fork/LeavePolicy/permission/api-picks.yaml`
- Modify: `installer/Migration/Fork/LeavePolicy/SchemaUpdate.php` (`seedPermissions`)
- Test: `src/plugins/orangehrmLeavePlugin/test/Dao/LeavePolicyDaoTest.php`, `src/plugins/orangehrmLeavePlugin/test/Service/OptionalHolidayServiceTest.php` (extend existing if present, else create), `src/plugins/orangehrmLeavePlugin/test/Api/OptionalHolidayPickAPITest.php`, plus the SchemaUpdate test if one exists for LeavePolicy.

**Interfaces:**
- Produces:
  - `LeavePolicyDao::getOptionalLeaveStatusByDate(int $empNumber, int $leaveTypeId, DateTime $from, DateTime $to): array<string, int>` — map `'Y-m-d' => leave status` for leaves of that type with status pending(1)/scheduled(2)/taken(3) and `lengthDays > 0`. If several rows on one date, the highest status wins.
  - `OptionalHolidayService::getOptionalHolidayPicks(int $empNumber, DateTime $from, DateTime $to, DateTime $today): array<array{id:int,date:string,name:string,status:string}>` — effective holidays (org-wide + employee's location, same source as `getOptionalHolidayDatesForEmployee`) ordered by date, status from the DAO map (1→pending, 2→scheduled, 3→taken), else `past` if date < today, else `available`. When the optional type is not configured, every status is computed with no leave map.
  - `GET /api/v2/leave/optional-holiday-picks` as in the spec's API section. `meta.balance` from `LeaveEntitlementService::getLeaveBalance($empNumber, $leaveTypeId, $fromDate, $toDate)->getBalance()`; null when type not configured.
  - Data group `apiv2_leave_optional_holiday_picks` (read only) for Admin, ESS, Supervisor; `SchemaUpdate::seedPermissions` inserts it when that data group does not exist (separate check from the existing one, so prod re-run adds it).

- [ ] **Step 1: Write failing DAO test** `testGetOptionalLeaveStatusByDate`: fixtures with an Optional Holiday leave pending on 2027-07-16, taken on 2027-04-07, cancelled on 2027-08-24, and a casual leave on 2027-09-15 → result `['2027-04-07' => 3, '2027-07-16' => 1]`.
- [ ] **Step 2: Run, see FAIL** (method undefined).
- [ ] **Step 3: Implement the DAO method.**
- [ ] **Step 4: Write failing service tests** `testGetOptionalHolidayPicksStatuses` (today 2027-06-14; holidays 2027-01-14 past, 2027-04-07 taken, 2027-07-16 pending, 2027-10-29 available; another location's holiday excluded) and `testGetOptionalHolidayPicksEmployeeWithoutLocation` (only org-wide returned).
- [ ] **Step 5: Implement the service method; tests pass.**
- [ ] **Step 6: Write failing API tests**: own picks (ESS, no empNumber) returns data + meta; Admin for another employee OK; ESS for another employee → `ForbiddenException`; validation rejects missing `fromDate` and `toDate < fromDate`.
- [ ] **Step 7: Implement API, route, permission yaml, SchemaUpdate change.** Follow `OptionalHolidayAPI` for structure; the endpoint is a `CollectionEndpoint` implementing `getAll` only (create/delete throw `$this->getNotImplementedException()`).
- [ ] **Step 8: Run the Leave suite** — Expected: OK.
- [ ] **Step 9: php-cs-fix, commit** `feat(leave): optional holiday picks API`.

### Task 2: Optional holiday picker on Apply and Assign

**Files:**
- Modify: `src/plugins/orangehrmLeavePlugin/Controller/ApplyLeaveController.php`, `AssignLeaveController.php` (prop `optional-leave-type-id`, int|null, from `LeavePolicyService::getIntSetting(LeavePolicyService::KEY_OPTIONAL_LEAVE_TYPE_ID)`)
- Create: `src/client/src/orangehrmLeavePlugin/components/OptionalHolidayPicker.vue`
- Create: `src/client/src/orangehrmLeavePlugin/components/__tests__/OptionalHolidayPicker.spec.ts`
- Modify: `src/client/src/orangehrmLeavePlugin/pages/LeaveApply.vue`, `LeaveAssign.vue`
- Modify: `installer/Migration/Fork/LeavePolicy/lang-string/leave.yaml` (new strings)

**Interfaces:**
- Consumes: Task 1 endpoint.
- Produces: `<optional-holiday-picker v-model="leave.fromDate" :emp-number="..." :allow-exceed="false|true" />`
  - Props: `modelValue: string|null` (Y-m-d), `empNumber: number|null` (null = self), `allowExceed: boolean` (Assign = true).
  - Holds a `LeavePeriodDropdown` (default current period), fetches picks for the period, renders tiles per spec table, emits `update:modelValue` with the date or null.
  - Re-fetches when `empNumber` or period changes and clears the selection.

- [ ] **Step 1: Write failing Jest spec** with mocked API response (today faked to 2027-06-14): renders one tile per holiday with the status note; clicking an available tile emits the date; clicking it again emits null; pending/taken/past tiles are `disabled`; with `meta.balance = 0` and `allowExceed=false` available tiles show "No balance left", are disabled and the banner is shown; with `allowExceed=true` they stay pickable and no banner; empty data shows the empty message.
- [ ] **Step 2: Run, see FAIL.**
- [ ] **Step 3: Implement the component.** Tiles are `<button type="button">` with `aria-pressed`; colours from the spec mockup: available `#FFFFFF`/border `#B9C0CC`; selected `#FFF1E6`/2px `#E8650A`; taken & scheduled `#DDF1E5`/`#7FC29C`, text `#1B5E3B`; pending `#E3ECFB`/`#8FB0E6`, text `#1F4B87`; past `#ECEEF2`/`#D7DCE5`, text `#5F6673`; blocked white/dashed `#C9CED8`, text `#5F6673`. Grid `repeat(auto-fill, minmax(190px, 1fr))`, gap 14px. Legend above the grid. Text via `$t` keys added to `leave.yaml`.
- [ ] **Step 4: Run Jest spec, PASS.**
- [ ] **Step 5: Wire pages.** In both pages: new prop `optionalLeaveTypeId`; computed `isOptionalHoliday = leave.type?.id === optionalLeaveTypeId`. When true: hide From/To date, Partial Days and Duration rows; show the picker and a "Full Day" note; on pick set `leave.fromDate = leave.toDate = date` and `leave.duration.type = {id: 1, label: 'Full Day', key: 'full_day'}`; submit disabled while no date picked. Watch `leave.type`: when it changes into or out of Optional Holiday, clear `fromDate`, `toDate`, `duration`, `partialOptions`. Assign passes `:emp-number="leave.employee?.id"` and `allow-exceed`; the picker is shown only once an employee is selected.
- [ ] **Step 6: Controllers pass the prop.**
- [ ] **Step 7: Run Jest (all) and `yarn lint` for the client; run Leave PHPUnit suite** — Expected: all pass.
- [ ] **Step 8: Commit** `feat(leave): pick optional holidays from tiles`.

### Task 3: Build, docs

**Files:**
- Modify: `web/dist/**` (rebuilt), `docs/fork-leave-policy.md`

- [ ] **Step 1: Build the client** (`cd src/client && yarn build`), commit `build: rebuild frontend for optional holiday tiles` with `web/dist` changes only.
- [ ] **Step 2: Docs.** In `docs/fork-leave-policy.md` add a section "Optional Holiday picker": endpoint, data group, statuses, page prop, and deploy step: after `git pull`, run `bin/console orangehrm:leave:leave-policy-schema` (adds the new API permission and lang strings) then `bin/console cache:clear` as www-data.
- [ ] **Step 3: Commit** `docs(leave): optional holiday picker`.
