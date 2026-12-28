# eSSL Time-Based Punch Out and eSSL Settings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stop device punches from closing attendance records in the middle of the day. The rules:
- The work day is a calendar day (start 00:00).
- A device punch at or after a cut-off (18:00) is a real punch out, applied at once.
- Earlier punches are held.
- A day-end job (23:55) closes records still open from the day's last device punch.
- An eSSL settings page (Admin > Configuration) holds the day start and the cut-off, lists the allowed sync clients, and shows the last sync with a warning when it stops.

**Why:** the eSSL device has one controller with an entry and an exit reader, and its logs carry no direction yet. Until they do, a lunch exit closes a Teams or web record mid-day. The record then reads PUNCHED OUT, the employee punches in again, and a second record appears. The user decided on 21 Dec 2026:
- day = midnight to midnight;
- punch outs only after 18:00;
- early leavers closed by a 23:55 job;
- people who don't badge out are handled by HR's own process.

A later change will use the device's In/Out direction instead of the time cut-off. Keep "is this an exit punch?" in one method so that change only swaps the test.

**Unchanged:**
- Device presence (`ohrm_attendance_device_presence`) and WFO's use of it.
- R3 (device record = punch in from `essl`).
- Never touching a punch in made elsewhere.
- Never overwriting a punch out from another source.
- Unknown and ambiguous codes.
- The presence-only back-fill.

**Branch:** `feat/wfo-evaluation`; ships with the WFO production release. Test server allowed; production not.

## Global Constraints

- Fork rules: GPL header, `Fork patch (...)` markers on upstream files, `php-cs-fix` (revert its rewrites of unrelated upstream files), one PHP test run at a time. How to run tests: `/Volumes/work/orangehrm/.worktrees/wfo-evaluation/.superpowers/sdd/2026-12-17-wfo-schedules-redesign/context.md`, plus the device-presence report's notes on the recreated `tev.sh` / `dk.sh`. Don't `git checkout -- src/vendor/composer` when the committed autoload holds new paths.
- Settings live in `hs_hr_config`, keys prefixed `essl_device.`, seeded idempotently by `installer/Migration/Fork/EsslDevice/SchemaUpdate.php`.
- New lang strings: in the eSSL plugin's lang yaml if it has one (else `installer/Migration/Fork/AttendanceSources/lang-string/attendance.yaml`, group `attendance`). Values must be unique across all installer lang yaml.
- Local times are Asia/Kolkata (the import's request timezone). The cut-off and the day start are local `HH:MM`.

## Decisions

1. **Settings** (Admin only):
   - `essl_device.day_start` `HH:MM`, default `00:00`;
   - `essl_device.punch_out_from` `HH:MM`, default `18:00`.

   `EsslDevicePluginConfiguration::DAY_START` goes. The `essl` source definition's day start reads the setting, so WFO's presence dates and the import agree.
2. **`dayStartsAt` in the request becomes optional and ignored.** The server's setting decides. An old PC config still sending `08:00` keeps working. Document it.
3. **Exit punch** (`DeviceImportService::isExitPunch(DateTime $local): bool`): local time of day `>= punch_out_from`.
4. **Import rules** replacing R2's "last punch is the punch out" and R7's "last punch fills the open record":
   - **Device record:** punch in = earliest punch. Punch out = the latest exit punch, at least 5 min after the punch in; otherwise none, and the record stays PUNCHED IN.
     - A punch out already on the record is kept if HR edited it (`outEditedAt` set).
     - A punch out already there and earlier than a newer exit punch moves later.
     - A punch out earlier than the cut-off, set by the old rules, is left alone.
   - **Open Teams or web record:** filled only with the latest exit punch. An existing `essl` punch out moves only later.
   - **Record with a punch out from another source:** never touched, the same as now (skipped).
   - The presence row is written for every punch, as now.
5. **Day-end job:** a new console command `orangehrm:essl-device:close-days`, scheduled daily at 23:55 through the plugin's scheduler configuration (follow how WFO registers its nightly evaluate).
   - It looks at work dates from today − 7 to today (catch-up after missed runs).
   - For every attendance record still PUNCHED IN, with its punch in on that date and not HR-edited:
     - set punch out = that employee's presence row `last_user_time` for that date, when it is at least 5 min after the punch in (source `essl`, note `eSSL device`);
     - otherwise leave it open.
   - It takes the import lock `essl_device_import`, so it never runs alongside an import.
   - It logs counts and prints a summary.
6. **Settings page** `Admin > Configuration > eSSL Device` (screen + menu item under Configuration, Admin only):
   - day start and punch-out cut-off (time inputs, validated `HH:MM`);
   - a read-only list of the allowed sync clients (names from `essl_device.oauth_client_ids`);
   - last sync time (`essl_device.last_import_at`, UTC, written by every successful import), with a warning when it's older than 60 minutes between 08:15 and 23:30 local;
   - the module on/off state as text.

   API `GET`/`PUT /api/v2/essl-device/settings`. Each change writes a log line. A history table isn't needed.
7. **Script (`tools/essl-sync/essl-sync.ps1`):**
   - stops sending `dayStartsAt`;
   - ignores eTimeTrackLite employee rows whose `EmployeeCode` starts with `del_` (deleted entries kept by eTimeTrackLite), so they no longer clash with the live entry;
   - updates `config.example.json` and the docs.

## Review Focus

1. **Lunch exit:** Teams punch-in 09:30, device 13:05 and 14:02. The record stays PUNCHED IN with no punch out. Device 18:40: punch out 18:40.
2. **Early leaver:** device-only, 09:40 and 16:10. PUNCHED IN until the job; the job sets 16:10.
3. **HR edited** a device record's punch out to 19:00; device 19:30 arrives: not changed. The job ignores HR-edited records.
4. **Old config sends `dayStartsAt: "08:00"`:** accepted; the server's 00:00 is used. A 07:45 punch lands on its own calendar day.
5. **Job missed two nights:** the next run closes all three days.

---

### Task 1: Settings, day start from settings, last import time

**Files:** `installer/Migration/Fork/EsslDevice/SchemaUpdate.php` (seed keys, screen, menu, API permission), `config/EsslDevicePluginConfiguration.php`, a new `Service/EsslDeviceSettingsService.php`, `Api/EsslDeviceSettingsAPI.php`, `config/routes.yaml`, page controller + Vue page `src/client/src/orangehrmEsslDevicePlugin/` (or the closest existing plugin frontend dir; register it in the client build), lang, `Api/DeviceImportAPI.php` (dayStartsAt optional/ignored, write `last_import_at`), tests.

- [ ] Tests: settings defaults; PUT validation (`HH:MM`; 422 otherwise; non-Admin 403); day start from settings drives the work date; `dayStartsAt` absent or different → accepted, ignored; `last_import_at` written; schema idempotent; Jest for the page (load, save, warning shown when stale).
- [ ] RED → GREEN; eSSL + Attendance + Wfo groups; Jest + eslint; php-cs-fix.
- [ ] Commit `feat(essl-device): settings page with day start and punch-out time`.

### Task 2: Exit-punch rule in the import

**Files:** `Service/DeviceImportService.php`, its tests, `docs/fork-essl-device.md` (rules table rewritten for the new behaviour).

- [ ] Tests: Review Focus 1–4 plus:
  - a repeated tap after 18:00 within 5 min of the punch in → no punch out;
  - a record with a Teams punch out → skipped;
  - presence still written for held punches;
  - the existing tests updated where the old rule changes, each update noted in the report.
- [ ] RED → GREEN, the same groups. Commit `feat(essl-device): device punch outs count only after the cut-off`.

### Task 3: Day-end job

**Files:** `Command/EsslDeviceCloseDaysCommand.php`, `Service/` (close-days logic in `DeviceImportService` or a new `DayCloseService`), scheduler registration, tests, docs.

- [ ] Tests:
  - an early leaver gets closed from presence;
  - Review Focus 5;
  - an HR-edited record is left alone;
  - a record already punched out is untouched;
  - no presence → left open;
  - a single punch → left open (5-min rule);
  - a Teams record open with device presence → closed from presence;
  - the lock is taken.
- [ ] RED → GREEN. Commit `feat(essl-device): close open records at the end of the day`.

### Task 4: Script and docs

**Files:** `tools/essl-sync/essl-sync.ps1`, `config.example.json`, `docs/fork-essl-device.md`.

- [ ] Ignore `del_` rows in the employee map; stop sending `dayStartsAt`. pwsh parse check (`/opt/homebrew/bin/pwsh`) and a pwsh test of the map with a `del_` row. Commit `fix(essl-sync): ignore deleted eTimeTrackLite employees; day start from the server`.
- [ ] Rebuild the frontend if Task 1 added Vue (`cd src/client && yarn build`), separate `build:` commit.
