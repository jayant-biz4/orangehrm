# Attendance sources: design

Status: **rev 2, 2026-12-14**, after independent review (2 critical, 13 important, 9 minor: all
addressed below). All decisions confirmed by the owner (§10).

Branch `feat/attendance-sources`, cut from `main` (`v5.9.1-biz4.7`), released **before WFO**. The
WFO changes (§8) land on `feat/wfo-setup` after this branch is merged into it.

## 1. Why

Today:

- The eSSL import lives inside the Attendance plugin.
- Device records are recognised by the note `eSSL device`. HR can edit or remove a note, which
  silently changes what the record is.
- WFO reads attendance records itself and looks for that note, so WFO depends on eSSL.
- Web and Teams bot punches can't be told apart (the bot inserts rows directly in the database).

Goals:

1. Every punch has a **source**: web, eSSL device, Teams bot; later others (PM certification, office
   QR code).
2. Each non-built-in source is a **plugin with a module switch**. This branch carves out **eSSL
   Device** and **Teams Bot**.
3. OrangeHRM plugins read and write attendance **only through Attendance (and PIM) service
   functions**, using value objects, never another plugin's entities or tables.
4. **WFO depends on Attendance only.** Its setting lists which sources count as office presence; only
   eSSL can be chosen for now.
5. **The office PC script keeps working unchanged**: same URL, same token, same payload.

Exception to goal 3: hr-automation is outside OrangeHRM and writes the side table directly until it
moves to the REST API (handoff: `2026-12-14-teams-bot-attendance-source-handoff.md`).

Not in scope: PM-certification, QR or location sources; moving hr-automation to the API; WFO's
compliance engine itself; showing sources in reports (only the record views, §4.6).

## 2. Dependencies

```
orangehrmEsslDevicePlugin ─┐
orangehrmTeamsBotPlugin   ─┼──► orangehrmAttendancePlugin ◄── orangehrmWfoPlugin
future source plugins     ─┘            │
                                        └──► orangehrmPimPlugin (employees by Employee Id)
```

No arrow points at a source plugin.

## 3. Data model

### `ohrm_attendance_source` (Attendance)

| Column | Type | Notes |
|---|---|---|
| `id` | int PK auto | |
| `source_key` | varchar(30) unique | `web`, `app`, `api`, `unknown`, `essl`, `teams` |
| `module_name` | varchar(30) null | `ohrm_module.name` of the owning plugin; **null = built-in** |
| `office_presence` | bool | can prove office presence. Only `essl` now |

Label: lang string `attendance.source_<key>`. Rows are added by migrations and never deleted.

Built-ins:
- `web`: a punch made in a browser session.
- `app`: the mobile app. Kept as a label only: the fork blocks mobile punching today
  (`OAuthSubscriber::isMobilePunchRequest`, `MyAttendanceRecordAPI::throwIfMobileBrowser`).
- `api`: any other OAuth client not mapped to a source.
- `unknown`: no row, or a punch whose source wasn't recorded.

### `ohrm_attendance_record_source` (Attendance)

| Column | Type | Notes |
|---|---|---|
| `attendance_record_id` | **BIGINT** PK, FK → `ohrm_attendance_record.id` ON DELETE CASCADE | matches the record id type; InnoDB |
| `punch_in_source_id` | int FK → source | |
| `punch_out_source_id` | int null FK → source | null while punched in |
| `punch_in_edited_at` | datetime null (UTC) | set when someone edits the punch-in date/time |
| `punch_out_edited_at` | datetime null (UTC) | same for punch-out |
| `punch_in_client_id`, `punch_out_client_id` | int null | OAuth client that sent the punch (audit: which office PC); null for browser sessions. No FK, so deleting a client keeps history |

Read rules (total, so there is always a source):
- no row → both punches `unknown`;
- punch-out time set but `punch_out_source_id` null → punch-out `unknown`.

The cascade comes from the database FK, which also covers the upstream DQL bulk delete
(`AttendanceDao::deleteAttendanceRecords`).

Notes stay as they are (`eSSL device` still written for display). Nothing reads notes to decide
anything.

## 4. Attendance plugin (fork patch)

### 4.1 Source registry

`AttendanceSourceRegistry` (DI service) collects `AttendanceSourceDefinition{key, moduleName,
dayStart}` from plugins implementing `AttendanceSourceProviderInterface`. Collected lazily on first
use, so plugin initialisation order doesn't matter.

A source is **active** when its row exists, a definition is registered (built-ins always are), and
for a plugin source its module is enabled.

### 4.2 Service functions (the only way in or out)

All take and return value objects, never entities.

`AttendanceSourceService`:
- `getSources(bool $activeOnly = true, bool $officePresenceOnly = false): AttendanceSourceView[]`
  (`{key, label, officePresence, active, dayStart}`)
- `isActive(string $key): bool`, `assertActive(string $key): void` (throws → endpoint 403)
- `getDayStart(string $key): string` (`HH:MM`; registry value is authoritative)
- `getStatusChanges(string $key): SourceStatusChange[]` (from the log in §4.5)

`AttendancePunchService`:
- `punchIn(PunchData $punch, string $sourceKey): int` → new record id
- `punchOut(int $recordId, PunchData $punch, string $sourceKey): void`
- `fillPunchOut(...)`, `mergeDevicePunches(...)`: the R4/R7 cases the device import needs, each
  writing only the punch it changes. Upsert of the source row (`INSERT … ON DUPLICATE KEY UPDATE`)
  so records without a row (hr-automation) work. Only the punch being written must have an active
  source; existing sources are kept.
- `PunchData{empNumber, userTime, utcTime, timezoneOffset, timezoneName, note}`

`AttendanceQueryService`:
- `getRecordsInWorkDay(int $empNumber, string $dayStartUserTime, string $dayEndUserTime): AttendanceRecordView[]`
- `getRecordsFromSources(string[] $keys, int[] $empNumbers, string $fromUserTime, string $toUserTime): AttendanceRecordView[]`
  (punch-in **or** punch-out from one of the sources)
- `getEmpNumbersWithRecordsFromSources(string[] $keys): int[]` (employees with any record punched in or out
  from one of the sources, ever, whatever the sources' module status; WFO's Needs Setup)
- `AttendanceRecordView{id, empNumber, punchIn/Out user and UTC times, timezone, state, inSource,
  outSource, inEditedAt, outEditedAt, notes}`

Time semantics: ranges compare wall-clock `punch_in_user_time` (what the import does today), as
`Y-m-d H:i:s` strings; an internal UTC ±1 day pre-filter uses the index. A record belongs to work
day `DATE(punch_in_user_time − dayStart)`, where `dayStart` is that of the office-presence source on
the record, else midnight.

### 4.3 One write choke point

All upstream writers call `AttendanceDao::savePunchRecord` directly. It gains
`?string $inSource, ?string $outSource` (null = keep), writes the record and the source row in one
transaction, and is the only place that writes the side table. Upstream paths:

| Path | Source |
|---|---|
| Own punch in/out (`MyAttendanceRecordAPI` POST/PUT) | resolver, new punch only |
| Proxy punch in/out (`EmployeeAttendanceRecordAPI` POST/PUT; PUT gets a transaction it lacks today) | resolver, new punch only |
| Edit (`AttendanceRecordAPI` PUT) | keep both; set `*_edited_at` when that punch's date or time changes |
| Delete (`EmployeeAttendanceRecordAPI` DELETE) | DB cascade |

### 4.4 Source resolver

`OAuthSubscriber` (fork patch) sets request attribute `_oauth_client_id` after token validation.
`SourceResolver`:
- no attribute (browser session) → `web`;
- mobile client (`OAuthService::getMobileClientId()`) → `app`;
- a client a source plugin claims (setting `<plugin>.oauth_client_ids`) → that source;
- any other client → `api`.

The client never sends its source.

### 4.5 Module status log

Attendance subscribes to module status changes and logs `{module, enabled, changedAt}` for source
modules (same pattern as `WfoModuleLog`). WFO uses it for history (§8).

### 4.6 Display

My Records and Employee Records views show the source per punch (label; `unknown` shows "Not
recorded"). No report changes in this branch.

### 4.7 Admin > Modules

`ModulesAPI` and `EditModuleConfiguration.vue` hard-code their module list. Add `esslDevice` and
`teamsBot` (constants, validation `notRequired` + `BOOL_TYPE`, OpenAPI, lang strings), and
generalise the WFO fork patch: **a fork module missing from a PUT keeps its current status**, so a
stale client can't silently switch eSSL off.

## 5. eSSL Device plugin (`orangehrmEsslDevicePlugin`)

- Moves from Attendance: the API, import service, schema command (old name
  `orangehrm:attendance:device-import-schema` kept as an alias), migration, tests, and doc
  (`docs/fork-attendance-device-import.md` → `docs/fork-essl-device.md`). Rules R1–R7 unchanged.
- **Same route** `POST /api/v2/attendance/device-import`, **same data group**
  `apiv2_attendance_device_import`. API permissions are keyed by class name, so the migration
  **updates `ohrm_api_permission.api_name`** from `OrangeHRM\Attendance\Api\AttendanceDeviceImportAPI`
  to the new class (idempotent); `permission/api.yaml` uses the new name for fresh installs.
- First line of the endpoint: `assertActive('essl')` → 403 when the module is off. (Core's
  `ModuleNotAvailableSubscriber` doesn't cover this path: it's under `/attendance`.)
- **Client binding:** setting `essl_device.oauth_client_ids` lists the allowed OAuth clients, one per
  office location (e.g. `essl-sync-pune`, `essl-sync-mumbai`), each with its own secret and linked
  to the same bot user. Any other caller (another token, an Admin browser session) gets 403. A
  leaked secret is revoked for one location without stopping the others. **No location
  restriction:** a location's client may post punches for any employee (people travel between
  offices).
- **Day start:** registry `08:00` is authoritative. The PC still sends `dayStartsAt: "08:00"`; a
  different value is refused with 422 instead of silently disagreeing with WFO.
- "Device record" (R3) = punch-in source `essl`, not the note. A device record whose note HR changed
  is still a device record.
- When the device merges a record whose punch-out came from elsewhere (R4), the punch-out source
  becomes `essl` only if the device's time wins.
- Employees by Employee Id: new `EmployeeService::getEmpNumbersByEmployeeIds(string[]): array<string, int[]>`
  (moved from `AttendanceDao`).
- Module `essl_device`; registers `essl` (office presence, day start `08:00`).

## 6. Teams Bot plugin (`orangehrmTeamsBotPlugin`)

- Registers source `teams` (not office presence) and module `teams_bot`, added switched off by its migration.
- **No endpoint in this branch.** When the bot moves to the API it calls the existing proxy punch
  API with its client-credentials token; `teams_bot.oauth_client_ids` maps that client to `teams`
  (§4.4). That reuses the upstream workflow and overlap rules with no new endpoint.
- Until then, hr-automation writes the side table itself per the handoff doc, so its punches are
  `teams` from the day it ships that change.

## 7. Migration and deploy (production)

Fork steps in the `'5.9.1'` list, in this order: Attendance sources, eSSL Device, Teams Bot (WFO's
step stays last). Each idempotent piece by piece, each with a console command. One wrapper command
`orangehrm:attendance:sources-setup` runs them in order:

1. Create both tables. Add `web`, `app`, `api`, `unknown`, `essl`, `teams` rows.
2. Backfill, one statement, `INSERT … SELECT … WHERE NOT EXISTS`: punch-in `essl` if its note is
   `eSSL device` else `unknown`; punch-out likewise (null if no punch-out). Plus a heal pass: a row
   with `unknown` punch-in and note `eSSL device` becomes `essl`. Known limits: purged employees'
   device records (notes overwritten by purge) become `unknown`; a hand-typed `eSSL device` note
   becomes `essl`. Config key `attendance.sources_recorded_since` = today.
3. Update `ohrm_api_permission.api_name` to the new class.
4. Setting `essl_device.oauth_client_ids` = the existing `essl-sync` client id, looked up by name.
   Per-location clients are added afterwards by an admin (client-credentials console command, then
   added to the setting); the PC at each location gets its own client id and secret.
5. **Last:** insert modules `essl_device` and `teams_bot`, both switched off (an admin switches them on).
   Until this row exists the import answers 403 and the PC retries; it can't misclassify anything.

Runbook:
1. Disable the PC's scheduled task right after a sync. Maintenance mode for the web (staff punches
   would fail between code and tables).
2. Pull. The `composer.json` PSR-4 entries and optimized autoload come committed; regenerate prod's
   no-dev autoload in the same command as the pull (deploy trap); `chown`.
3. `orangehrm:attendance:sources-setup`, `cache:clear`, `orm:generate-proxies` as `www-data`.
4. Smoke tests: login page 200; one web punch shows source `web`; re-enable the PC task, trigger
   once, expect 200 and new rows `essl`.

Rollback: restore the code and the `api_name` (the step's reverse statement); the new tables can stay
or be dropped; notes were never changed.

## 8. WFO changes (follow-up on `feat/wfo-setup`, after merge)

- Setting `wfo.presence_sources` (default `["essl"]`, set by WFO's own step). `WfoSettingsAPI`
  returns `availableSources` from `getSources(false, true)` and refuses anything not office
  presence. No new Attendance endpoint, so no Attendance permissions for WFO roles.
- Presence: a work day is present if a record has a punch-in or punch-out from a configured source,
  read through `getRecordsFromSources` **regardless of current module status** (existing records are
  still evidence).
- **No active presence source:** for days on or after the date the last configured source became
  inactive (module log, §4.5), results are `NOT_EVALUATED` / `NO_PRESENCE_SOURCE` (new enum value)
  and those days are **not finalised** while it lasts. Earlier days evaluate normally. Policies,
  schedules, postings, corrections keep working; Settings and Needs Setup show a banner.
- Needs Setup keeps the value `NOT_SEEN_ON_DEVICE`; label becomes "Not seen by an office presence
  source". Shown only when a configured source is active.
- Edited presence punches (`*_edited_at` set) count for now; WFO can flag them to HR later.
- Doc updates in the same change: requirements FR-4.1, FR-4.6, FR-4.7 (removing a note no longer
  removes presence), tech spec 5.1, T-R19, T-R51 (`DEVICE_DAY_START` constant → registry).

## 9. Tests

- Attendance: active rules (row, definition, module); `assertActive`; resolver (session → web,
  mobile client → app, mapped client → source, other → api); choke point for all four upstream paths
  incl. proxy punch-out transaction; edit sets `edited_at`, keeps source; edit and proxy punch-out
  with eSSL off; record without row gets a web punch-out (upsert); cascade on bulk DQL delete; FK
  created on BIGINT; read rules for missing row / null out source; time-range semantics.
- Modules API: PUT without the new keys keeps their status.
- eSSL: moved import tests; R3 by source with an edited note; module row absent → 403; other client →
  403; `dayStartsAt` ≠ 08:00 → 422; permission found under the new class name.
- Backfill: notes → sources, heal pass, idempotent re-run.
- WFO (follow-up): settings refuse non-office sources; presence with web in + device out; module off
  for part of a period; Needs Setup with eSSL on/off.

## 10. Decisions

| # | Question | Decision |
|---|---|---|
| 1 | Module off | Routes stay; endpoint `assertActive` → 403; Admin > Modules lists the new modules; missing key keeps status |
| 2 | Mobile app | `app` kept as a label only (mobile punching is blocked); other OAuth clients → `api` |
| 3 | Teams endpoint | Not now; later via the existing proxy punch API + client mapping. Interim: hr-automation writes the side table |
| 4 | History | Past non-device punches `unknown`, shown "Not recorded"; `sources_recorded_since` stored |
| 5 | Edits | Capture now (`*_edited_at`), use later |
| 6 | eSSL client binding | Only listed eSSL clients (one per location) may post device punches; no location restriction |
| 7 | Deploy | Short maintenance window, PC task paused; go-live 1 Jan 2027 |
