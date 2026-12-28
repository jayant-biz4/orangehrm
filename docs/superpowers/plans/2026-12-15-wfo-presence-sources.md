# WFO Presence Sources Implementation Plan (rev 2)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** WFO reads office presence from configured attendance sources (default `essl`) instead of the `eSSL device` note, and says so when no configured source is active.

**Architecture:** A WFO config key `wfo.presence_sources` (JSON list of source keys) is seeded by the WFO step and edited on WFO Settings, limited to office-presence sources. Needs Setup's "not seen" reason reads employees through a new Attendance query method keyed on sources, regardless of module status; the API computes that set and hands it to the DAO. The compliance evaluation (tech spec §5) is not built yet; its presence rules are written into the tech spec for that step.

**Tech Stack:** PHP 8.2 / Doctrine DBAL, OrangeHRM REST v2, Vue 3 + oxd, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-14-attendance-sources-design.md` §8 (on `main`, merged into `feat/wfo-setup` at `4e9a93881`).

## Global Constraints

- Setting `wfo.presence_sources`, default `["essl"]`, set by WFO's own step (`installer/Migration/Fork/Wfo`), stored in `hs_hr_config` like the other `wfo.*` config keys (current-only, not dated).
- Settings API returns `availableSources` from `AttendanceSourceService::getSources(false, true)` and refuses any key that is not an office-presence source. No new Attendance endpoint, no Attendance permissions for WFO roles.
- Presence reads use the configured sources **regardless of current module status** (existing records stay evidence). Edited punches count.
- Reason value `NOT_SEEN_ON_DEVICE` stays; its label becomes "Not seen by an office presence source"; the reason is given only when a configured source is active.
- No active configured source → Settings and Needs Setup show a banner.
- WFO code uses Attendance services/DTOs only (no `AttendanceRecord` entity / `AttendanceDao` queries for presence). DAOs do not call services.
- Fork patch comments, GPL headers, php-cs-fix clean, commits `<type>(<scope>): …` with the Co-Authored-By line.

## Review Focus

1. `presenceSources` absent from a PUT body: the stored list stays unchanged.
2. A configured source whose row was deleted or whose plugin code is gone: GET still works; it is configured but inactive (`presenceSourceActive=false`).
3. Empty list, non-string items, or non-presence keys (`web`, `unknown`) on PUT: 422.
4. Duplicate keys / different order on PUT: stored once, sorted (no false history change).
5. Employees whose only records are `unknown` (no row, or an explicit `unknown` row): not counted as seen.

---

### Task 0: Merge test fixes

The merge of `main` (`4e9a93881`) brought fixtures that clash with WFO's (both seed `ohrm_module` id 11; Attendance tests delete modules referenced by `ohrm_api_permission`). Fix each failing test from the merged-suite run so Admin, Attendance, EsslDevice, TeamsBot and Wfo are green. Commit `test: fix fixture clashes after merging attendance sources`.

### Task 1: Attendance query — employees with records from sources

**Files:**
- Modify: `src/plugins/orangehrmAttendancePlugin/Dao/AttendanceRecordSourceDao.php`
- Modify: `src/plugins/orangehrmAttendancePlugin/Service/AttendanceQueryService.php`
- Test: `src/plugins/orangehrmAttendancePlugin/test/Dao/AttendanceRecordSourceDaoTest.php` (+ its fixture)

**Interfaces:**
- Produces: `AttendanceQueryService::getEmpNumbersWithRecordsFromSources(string[] $sourceKeys): int[]` — distinct employees with a record whose punch-in **or** punch-out source is one of the keys; ignores module status; `[]` for an empty list or unknown keys. (Spec §4.2 lists an `$empNumbers` filter; WFO needs all employees, so it is dropped and §4.2 is updated. `getRecordsFromSources` stays for the evaluation step.)
- DAO: `AttendanceRecordSourceDao::getEmpNumbersWithSources(string[] $keys): int[]` — map keys to ids first, then `SELECT DISTINCT r.employee_id FROM ohrm_attendance_record_source rs JOIN ohrm_attendance_record r ON r.id = rs.attendance_record_id WHERE rs.punch_in_source_id IN (:ids) OR rs.punch_out_source_id IN (:ids)`.

- [ ] Test `testEmpNumbersWithSources`: emp 1 in `essl`; emp 2 in `web` out `essl`; emp 3 `web` only; emp 4 no source row; emp 5 explicit `unknown` row; emp 6 `essl` with `punch_in_edited_at` set. `(['essl'])` → `[1, 2, 6]`; `(['teams'])` → `[]`; `([])` → `[]`; `(['nothing'])` → `[]`; with the `essl_device` module off still `[1, 2, 6]`.
- [ ] Run → FAIL. Implement. Run → PASS. Commit `feat(attendance): list employees with records from given sources`.

### Task 2: WFO setting `wfo.presence_sources`

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (`DEFAULT_CONFIG` gains `'wfo.presence_sources' => '["essl"]'`)
- Modify: `src/plugins/orangehrmWfoPlugin/Service/WfoSettingsService.php`
- Modify: `src/plugins/orangehrmWfoPlugin/Api/WfoSettingsAPI.php`, `Api/Model/WfoSettingsModel.php` (OpenAPI too)
- Test: `test/Api/WfoSettingsAPITest.php` + `WfoSettingsAPITestCases.yaml` (GetOne/Update expected output gain the fields), `WfoSettingsServiceTest` (new key in `getSettings`), fixture `WfoSettings.yaml` seeds `wfo.presence_sources`

**Interfaces:**
- `WfoSettingsService::CONFIG_PRESENCE_SOURCES = 'wfo.presence_sources'`, added to `CONFIG_KEYS` (history records only this key, as stored JSON).
- `WfoSettingsService::getAttendanceSourceService(): AttendanceSourceService` (lazy `new`, settable for tests).
- `WfoSettingsService::getPresenceSources(): string[]` (decoded; invalid/missing → `[]`).
- `WfoSettingsService::hasActivePresenceSource(): bool` — any configured key with `isActive()`.
- `WfoSettingsService::normalisePresenceSources(string[]): string` — unique, sorted, `json_encode(array_values(...))`.
- API GET adds `presenceSources: string[]`, `availableSources: [{key, active}]` (office-presence sources, active or not), `presenceSourceActive: bool`. The last two are computed in `getOne()` and passed to `WfoSettingsModel` as extra constructor args — not part of `getSettings()`, so not in history.
- API PUT: `presenceSources` not required; when present a non-empty array whose items are all strings and all keys of `availableSources`; stored normalised. Absent → unchanged.
- Tests make `essl` active by: source rows via `AttendanceSources\SchemaUpdate::insertSource`, an enabled `essl_device` module row (delete-then-insert by name), and a registry definition registered on the service's `AttendanceSourceService` (as `AttendanceSourceServiceTest` does).

- [ ] Tests: GET returns the three fields with essl active and with the module off; GET with a configured key whose source row is deleted → still 200, `presenceSourceActive=false`; GET with a configured key that has no registry definition → `presenceSourceActive=false`; PUT `["essl"]` stores `["essl"]`; PUT `["web"]`, `["unknown"]`, `[]`, `[1]` → 422; PUT without the key keeps the stored value; PUT `["essl","essl"]` stores `["essl"]`; WFO step seeds `["essl"]` and keeps an existing value.
- [ ] Run → FAIL. Implement. Run → PASS. Commit `feat(wfo): choose the office presence sources`.

### Task 3: Needs Setup reads presence from sources

**Files:**
- Modify: `src/plugins/orangehrmWfoPlugin/Dao/WfoNeedsSetupDao.php` (drop `DEVICE_NOTE`, the note query and the `AttendanceRecord` import; `getNeedsSetup()` gains `?int[] $seenEmpNumbers` — null means no active presence source, so the reason is not given)
- Modify: `src/plugins/orangehrmWfoPlugin/Api/WfoNeedsSetupAPI.php` (computes `$seenEmpNumbers` from `WfoSettingsService` + `AttendanceQueryService`; meta gains `presenceSourceActive`; OpenAPI)
- Modify: `installer/Migration/Fork/Wfo/lang-string/wfo.yaml` (`reason_not_seen_on_device` → "Not seen by an office presence source")
- Test: `test/Dao/WfoNeedsSetupDaoTest.php` (every call gets the new argument), `test/Api/WfoNeedsSetupAPITest.php` (+ meta) and fixtures

- [ ] Tests: DAO — `NOT_SEEN_ON_DEVICE` iff the employee has a policy and is not in `$seenEmpNumbers`; null → never. API — fixture records gain source rows instead of the note; an employee with the note but no `essl` source is not seen; `essl` in or out is seen; module off but configured source inactive → no reason and `presenceSourceActive=false`.
- [ ] Run → FAIL. Implement. Run → PASS. Commit `feat(wfo): see presence through the configured attendance sources`.

### Task 4: Settings and Needs Setup pages

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/pages/Settings.vue` (a checkbox per available source, label from `sourceLabelKey()` in `orangehrmAttendancePlugin/util/attendanceSource.ts` plus `wfo.source_off` when inactive; sends `presenceSources`; banner when `presenceSourceActive` is false)
- Modify: `src/client/src/orangehrmWfoPlugin/pages/NeedsSetup.vue` (banner from `meta.presenceSourceActive`)
- Modify: lang strings `wfo.presence_sources`, `wfo.source_off`, `wfo.no_presence_source_banner` in `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`
- Test: `pages/__tests__/Settings.spec.ts` (new)

- [ ] Jest: a checkbox per available source, checked per `presenceSources`; banner iff `presenceSourceActive` false; save payload carries `presenceSources`.
- [ ] Run → FAIL. Implement. Run → PASS. eslint, `yarn build`. Commits `feat(wfo): presence sources on the settings page`, `build: rebuild frontend for WFO presence sources`.

### Task 5: Docs

- Requirements (`2026-12-12-wfo-requirements.md`): glossary "Office day", FR-4.1 (presence = punch in or out from a configured presence source, default eSSL; edited punches count), FR-4.6 (non-presence sources labelled), FR-4.7 (notes no longer matter).
- Tech spec (`2026-12-12-wfo-technical-spec.md`): §2 table row (day start from the source registry: T-R51); §3 reason enum tables gain `NO_PRESENCE_SOURCE`; §5.1 Presence row (configured sources, regardless of module status; `web_punch_only` = records but none from a presence source; T-R19 unchanged); the no-active-source rule (days on/after the last configured source became inactive, per the status log → `NOT_EVALUATED` / `NO_PRESENCE_SOURCE`, not finalised); `wfo.presence_sources` is current-only (re-evaluation of non-final days uses today's list; history keeps the changes).
- Attendance sources spec §4.2: `getEmpNumbersWithRecordsFromSources` signature.
- `docs/fork-wfo.md`: setting and Needs Setup change.
- Commit `docs(wfo): presence from attendance sources`.
