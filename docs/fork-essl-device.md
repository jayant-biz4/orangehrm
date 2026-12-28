# Fork patch: attendance import from the eSSL device

Not part of upstream OrangeHRM. Added on top of 5.9.1 (branch `feat/essl-attendance-sync`); moved into
its own plugin, `src/plugins/orangehrmEsslDevicePlugin`, with attendance sources (branch
`feat/attendance-sources`, see `docs/fork-attendance-sources.md`).

## What and why

Staff punch on the eSSL biometric device whenever they enter or leave the office, including lunch
and errands. eTimeTrackLite, on an office PC,
downloads the punches into its MS Access database. A PowerShell script on that PC
(`tools/essl-sync/`) sends the punches every 15 minutes to OrangeHRM, which turns them into
attendance records. OrangeHRM is in the cloud, so the PC only needs outbound HTTPS.

```
eSSL device -> eTimeTrackLite (.mdb) -> essl-sync.ps1 (Task Scheduler) -> POST /api/v2/attendance/device-import
```

The plugin registers the attendance source `essl` (office presence, work day from the setting
`essl_device.day_start`, `00:00` by default) and the
module `essl_device`. Every punch it writes is recorded with source `essl` and the OAuth client that
sent it. It reads and writes attendance only through the Attendance plugin's services
(`AttendanceQueryService`, `AttendancePunchService`).

### Rules

| # | Rule |
|---|---|
| R1 | One attendance record per employee per **work day**. A work day starts at the setting `essl_device.day_start` (default `00:00`, so a work day is a calendar day; Admin > Configuration > eSSL Device) and ends at the same time the next day. A punch before the day start belongs to the work day before. The request's `dayStartsAt` is optional and ignored: an old PC config that still sends `08:00` is accepted, the server's setting decides. |
| R2 | Punch in is the earliest punch of the work day. Punch out is the latest **exit punch**: a punch whose time of day is at or after the cut-off, setting `essl_device.punch_out_from` (default `18:00`). The device logs carry no In/Out direction yet, and the one reader pair also sees lunch exits, so an earlier punch only proves presence and never closes a record. `DeviceImportService::isExitPunch()` is the one place that decides this. An exit punch less than 5 minutes after the punch in (`MIN_WORK_SECONDS`) is a repeated tap: no punch out. A record left open is closed by the day-end job (see below). |
| R3 | A device record is one whose punch in has source `essl`. The note doesn't count: a device record whose note HR changed is still a device record, and a hand-typed `eSSL device` note doesn't make one. New device records still get the punch-in note `eSSL device` (`DeviceImportService::DEVICE_NOTE`) for people reading the list. Records punched in elsewhere never have their punch in touched. |
| R4 | Each sync merges its punches with the times already on the day's device record, so a sync that covers only part of a day never loses earlier punches, and re-sending the same punches changes nothing. A merge keeps both notes. A punch out already on the device record stays when HR edited it (the punch-out edited mark) or when its source is not `essl`, and otherwise moves only later, to a newer exit punch; one set before the cut-off by the earlier rules is left alone. A punch out made elsewhere (Teams, web) is never replaced, even on a device record: the device record only takes earlier punches into its punch in. |
| R5 | The script sends each punch with the person's eTimeTrackLite **EmployeeCode** (looked up from the device user number through `Employees.EmployeeCodeInDevice`; a device number eTimeTrackLite doesn't know, or gives to two employee codes, is sent as is). That code must equal the employee's **Employee Id** in PIM, exactly. Purged employees are not matched; terminated ones are. A code that matches nobody, or more than one employee, is skipped and reported in the response. |
| R6 | Absent days create nothing. Leave is not touched. |
| R7 | The device never creates a second record for a work day that already has one, and never touches a punch in made on the web, app or bot. Each punch belongs to the latest record punched in at or before it. **Device record:** merged as in R2/R4, so it keeps the punches until the next web record starts (and may start earlier). **Web record:** while it has no punch out, only the latest exit punch (R2) becomes its punch out (source `essl`, punch-out note `eSSL device`), and later syncs move it later, never earlier (the 5 minutes of R2 count from the web punch in); a punch out HR edited is left alone. A Teams or web record that sees only a lunch exit stays `PUNCHED IN`. A punch out from any other source is never touched: those punches are skipped, and the response's `skipped` / `skippedDays` (`"<empCode> <work date>"`) list the day. Punches before a web record that starts the day are ignored. |

### Device presence

Whatever R7 decides for the attendance record, every matched punch is also kept as **presence**: one
row per employee, work date (R1) and source in `ohrm_attendance_device_presence`, holding the day's first
and last device punch (UTC, plus the wall-clock time and offset, as attendance records do). The row is
inserted or widened (first = min, last = max) in the import's transaction, so re-sending the same punches
changes nothing and a single punch gives first = last. Records and R1-R7 are unchanged; WFO reads the rows
(see `docs/fork-wfo.md`) so a day with a Teams or web record still counts as seen in the office. Unknown
and ambiguous codes write nothing; a purged employee's rows go with them (`ON DELETE CASCADE`, and the
GDPR purge strategy).

**Back-fill.** None runs by itself. After deploy, on the PC run
`.\essl-sync.ps1 -BackfillPresenceFrom 2026-12-09` (a `yyyy-MM-dd`): it reads the punches downloaded from that
date to now and sends them with `presenceOnly: true`, so only presence rows are written or widened and no
attendance record is touched. It neither reads nor writes `state-<location>.json`. The request body flag `presenceOnly`
(boolean, default false) works the same on the API: validated and matched as usual, response with `created`,
`updated`, `unchanged` and `skipped` all 0 and `presenceDays` set.

Do not back-fill by moving `state-<location>.json` back: that re-sends the window as a normal import and re-applies R1-R7 to
the records in it. It undoes HR's edits to device records, recreates deleted ones, and fills the punch out of
open web records. Use it only when that is wanted.

### Documented behaviours

- **Editing a device record.** The script re-sends the last 24 hours plus everything since its last
  successful sync. While a day's punches are still being re-sent, R4 widens the record back to them:
  an edit that moves punch in later or punch out earlier is undone on the next sync, and a deleted
  record comes back. Correct device records after the day's punches have left that window (in
  practice, from the next working day). An edit keeps the sources and marks the punch as edited.
- **Changing the note** changes nothing for the import (R3): it is still a device record.
- **Web punch in, no punch out.** The device fills the punch out (R7) only from the cut-off on, so a
  lunch exit leaves the record `PUNCHED IN` and the employee's Punch In/Out page offers Punch Out,
  not a second Punch In. From the cut-off the punch out is the latest exit punch and moves later with
  each sync.
- **Editing a device-filled punch out** on a web record, like editing a device record's punch out, is
  kept: the edit marks the punch out as edited, and neither the import nor the day-end job touches it
  again.
- **Web record added after the device record**, for example a bot punch in after the lunch exit
  was synced (the web page, the app and the bot all allow it once the device record is closed).
  The day then has two records that don't overlap: the device record keeps the punches up to the
  web punch in, the web record gets the later ones as its punch out (R7). Working from home after
  a morning in the office is recorded the same way.
- **Web punch out on a device record.** While a device record is `PUNCHED IN`, the employee's own
  Punch In/Out page offers Punch Out on it. That punch out is kept: device punches never replace it (R4).
- **Forgotten punch out.** A work day with no exit punch stays `PUNCHED IN` until the day-end job closes
  it from the day's last device punch (when that is 5 minutes or more after the punch in). With a single
  punch it stays open. The next day's first punch opens a new work day; it never closes the forgotten
  one. HR fixes people who don't badge out by hand.
- **Forgotten punch in.** A single evening punch is recorded as the punch in. The import cannot tell
  the difference.
- **Day start.** With the default `00:00` a work day is a calendar day and a 07:45 arrival is on its own
  day. With a later start (say `08:00`) a punch before it belongs to the day before; it counts as presence
  there, but is no exit punch (R2 looks at the time of day only).
- **Changing the day start** affects only days imported afterwards. A device record outside the new
  window of its day is not found, so re-sending that day creates a second record. WFO's presence
  dates follow the setting, so change it before the first import of a new period, not in the middle.
- **Shifts longer than 24 hours** cannot be represented.
- **One timezone per request**, given by the script (`Asia/Kolkata`). Offsets are stored the way
  web punching stores them (for example `5.5`), with the timezone name.

## API

`POST /api/v2/attendance/device-import` (`OrangeHRM\EsslDevice\Api\DeviceImportAPI`), `create`
permission of data group `apiv2_attendance_device_import` (Admin role), and:

- **Module on.** Admin > Configuration > Modules > eSSL Device Module. Off (or not installed yet): 403
  `The eSSL device module is disabled`. The PC keeps retrying; nothing is lost while it's off,
  since every sync re-sends the last 24 hours.
- **Allowed client only.** The token must come from a client listed in the setting
  `essl_device.oauth_client_ids`, one client per office location, each with its own secret, all
  linked to the same Admin bot user. Anything else (another client, an Admin browser session): 403
  `Only eSSL device clients may import punches`. No location restriction: any location's client may
  send punches for any employee (people travel between offices). A leaked secret is revoked for one
  location without stopping the others.
- **One import at a time.** Imports take the MySQL lock `essl_device_import` for up to 30 seconds;
  if another import still holds it, 400 `Another import is running, retry` and nothing is written.

The device's clients can't punch through the generic punch endpoints (own or proxy punch in/out):
those answer 403, since an `essl` punch must come from the device.

```json
{"timezone": "Asia/Kolkata",
 "punches": [{"empCode": "1123", "timestamp": "2026-12-07T11:46:00"},
             {"empCode": "1123", "timestamp": "2026-12-07T20:07:00"}]}
```

- `timezone`: a PHP timezone name. `dayStartsAt` (optional, ignored, `HH:MM` when sent): the server's day start setting decides. `timestamp`: exactly `Y-m-d\TH:i:s`, local time in that timezone,
  no offset. `empCode`: string, 1 to 50 characters, no surrounding spaces. 1 to 1000 punches.
- One transaction per request, punches and their sources together. Response `data`:
  `{"punches": 2, "created": 1, "updated": 0, "unchanged": 0, "skipped": 0, "skippedDays": [], "unknownEmpCodes": [], "ambiguousEmpCodes": [], "presenceDays": 1}`.
  `created`, `updated` and `unchanged` count employee-days. `presenceDays` counts the (employee, work date)
  presence rows this request inserted or widened: 0 when the same punches are sent again. `skipped` and
  `skippedDays` keep their meaning for the attendance record.

## Settings page

Admin > Configuration > eSSL Device (Admin role only; the page belongs to the `admin` module, so it opens
while the eSSL module is off). It holds:

- **Work day starts at** (`essl_device.day_start`, `HH:MM`, default `00:00`) and **Device punch outs
  count from** (`essl_device.punch_out_from`, `HH:MM`, default `18:00`). Both are seeded by the schema
  step only when missing, so an Admin's value survives a re-run.
- The allowed sync clients (names, read-only; edit them with `orangehrm:essl-device:clients`).
- The last sync (`essl_device.last_import_at`, UTC, written by every successful import), with a
  warning when it is more than 60 minutes old between 08:15 and 23:30 India time while the module
  is on.
- The module on/off state (switch it in Admin > Configuration > Modules).

API `GET` / `PUT /api/v2/essl-device/settings` (data group `apiv2_essl_device_settings`, Admin only). A
change, once saved, writes a warning line to the log with the acting user and the old and new values.
The cut-off must be later than the day start (422 otherwise).

## Day-end job

`php bin/console orangehrm:essl-device:close-days`, scheduled daily at 23:55 India time through the
plugin's scheduler configuration (the system cron entry for `orangehrm:run-schedule` runs it; nothing
more to set up). Device punches before the cut-off never close a record (R2), so this closes the rest:

- Work dates from today minus 7 days to today, so a missed night is caught up by the next run.
- For each employee-day with device presence: the record the day's last punch belongs to (the latest
  punched in at or before it), when still `PUNCHED IN` and not HR-edited (punch in or punch out edited
  mark), gets its punch out from the presence row's last punch (source `essl`, note `eSSL device`),
  when that is 5 minutes or more after the punch in. Otherwise it stays open: no presence, a single
  punch, or a repeated tap. A Teams or web record that stayed open is closed the same way.
- Records already punched out are never touched; so are punches from other sources.
- It takes the MySQL lock `essl_device_import` (waits up to 60 seconds; if an import holds it, it
  exits with a failure and the next run catches up), does nothing while the module is off, logs the
  counts (warning level, which production keeps) and prints `eSSL day-end: N employee-days looked at, N records closed, N left open`.
- People who never badge out are handled by HR's own process, as before.

## Database migration

`installer/Migration/Fork/EsslDevice/Migration.php` is a further step of the `'5.9.1'` entry in
`AppSetupUtility::MIGRATIONS_MAP`, after Attendance sources. Each part is skipped when already done:

1. Source `essl` (module `essl_device`, office presence).
2. Backfill: a source row for each record with an `eSSL device` note. Punch in `essl` if its note is
   `eSSL device`, else `unknown`. Punch out `essl` if its note is `eSSL device`, or if the punch in's
   note is and the punch out has none (the device never wrote one); else `unknown`. A row that reads
   `unknown` but matches is healed. Limits: purged employees' device records (their notes are
   overwritten) stay `unknown`; a hand-typed `eSSL device` note becomes `essl`.
   Runs only while the module row (step 5) is missing: once sources are recorded, notes are never
   read again, so a re-run can't reclassify later records.
3. API permission: renames `api_name` from `OrangeHRM\Attendance\Api\AttendanceDeviceImportAPI` to the
   new class (permissions are keyed by class name), or adds the data group on a fresh database.
3b. Table `ohrm_attendance_device_presence` (device presence, above): unique (`emp_number`, `source_id`,
   `work_date`), index on `work_date`, foreign keys to `hs_hr_employee` (CASCADE) and
   `ohrm_attendance_source`. Created before the module, so no import runs without it.
4. Setting `essl_device.oauth_client_ids` = the id of the client `essl-sync`, if the setting is
   missing. No such client: `[]` and a warning; no client may import until one is added.
4b. Settings: `essl_device.day_start` = `00:00` and `essl_device.punch_out_from` = `18:00`, each only if
   missing; the settings page (API permission, screen, Admin > Configuration menu item, lang strings),
   each part only if missing.
5. **Last**, module `essl_device`, added **off**, with a first row in the source status log. An
   admin switches it on (Admin > Configuration > Modules) when the PC's sync task is to run. Until it exists the import answers 403, so a sync during the deploy can't
   write an unsourced punch.

Rollback of the presence table (the import then fails until the code is rolled back too):

```sql
DROP TABLE IF EXISTS ohrm_attendance_device_presence;
```

Console: `php bin/console orangehrm:essl-device:schema` runs the same step (old name
`orangehrm:attendance:device-import-schema` still works). It prints the warnings.

Allowed clients: `php bin/console orangehrm:essl-device:clients --list`, `--add <client_id>`,
`--remove <client_id>`.

## Deploy (in this order)

Production is already past 5.9.1, so the upgrader will not create `ohrm_attendance_device_presence`: run
`php bin/console orangehrm:essl-device:schema` (before `orangehrm:wfo:schema`) with the new code, before the
first sync.

Time-based punch outs (settings page, cut-off rule, day-end job) add to the same step:

1. Run `php bin/console orangehrm:essl-device:schema` with the new code (it seeds `essl_device.day_start`
   = `00:00` and `essl_device.punch_out_from` = `18:00` when missing, and adds the settings page: API
   permission, screen, menu item, lang strings). The frontend bundle (`web/dist`) ships rebuilt with the code.
2. The day-end job needs no cron change: it is a scheduled task of the plugin, run by the system cron entry
   for `orangehrm:run-schedule` that already runs WFO's evaluation. `php bin/console orangehrm:essl-device:close-days`
   runs it by hand.
3. The PC script can be updated whenever convenient: an old script and `config.json` (which sends
   `dayStartsAt: "08:00"`) keep working, the server ignores it. The new script stops sending it and ignores
   `del_` employee rows. **The work day start changes from 08:00 to 00:00 with this release**, for
   production too (it never had the setting): a punch between 00:00 and 08:00 is now on its own calendar
   day, not the day before.
4. Open device records left from before the release keep a punch out set by the old rules (a lunch
   exit stays as it is); only a later exit punch moves it. Fix such records by hand if they matter.

Part of the attendance sources release: see `docs/fork-attendance-sources.md` for the runbook (PC
task paused, maintenance window, `orangehrm:attendance:sources-setup`).

Adding an office location later:

1. Register a confidential client for it, for example `essl-sync-mumbai`, linked to the same bot user
   with the **Admin** role (see `docs/fork-client-credentials.md`):
   `php bin/console orangehrm:oauth:client-credentials essl-sync-mumbai <username>`.
2. `php bin/console orangehrm:essl-device:clients --add essl-sync-mumbai`.
3. **Check employee codes.** Every employee's PIM Employee Id must equal their eSSL code. The
   response's `unknownEmpCodes` and the script log show the ones that don't.
4. **Set up the PC**, below, with that client's id and secret.
5. **Smoke test** from the PC: `.\essl-sync.ps1` once by hand, then check the log and the employee's
   attendance records (source `eSSL Device`).

## The PC script (`tools/essl-sync/`)

| File | Purpose |
|---|---|
| `essl-sync.ps1` | Reads punches from the `.mdb` (and from any Semac devices listed under a location's `semac`) and posts them in batches of 500. `-Inspect` prints the tables and sample rows and sends nothing; `-NoSend` runs everything but the posting. |
| `config.example.json` | Copy to `config.json`: OrangeHRM base URL, OAuth client, `.mdb` path, timezone, `overlapHours` (24). The work day start is the server's setting; an old `config.json` that still has `dayStartsAt` keeps working (the script no longer sends it). |
| `install-task.ps1` | Registers the scheduled task: every day, every 15 minutes, 08:00 to 23:15, as SYSTEM, in 32-bit PowerShell. Re-running it updates an existing task. |

- It reads the monthly `DeviceLogs_<month>_<year>` tables covering the window and the month before
  it, plus the plain `DeviceLogs` table (usually empty), columns `UserId` (the employee code, the
  same as the OrangeHRM Employee Id), `LogDate` (when the punch was made) and `DownloadDate` (when
  eTimeTrackLite fetched it from the device). Confirmed on the office PC with `-Inspect`.
- Punches are picked by `DownloadDate`, not `LogDate`: eTimeTrackLite does not always download at
  once (a punch at 21:27 was seen downloaded at 12:52 the next day), and a late download would
  otherwise fall behind the sync window. A punch downloaded more than a month after it was made is
  missed: load it by putting an earlier `lastSyncedAt` in `state-<location>.json`.
- Each run sends punches downloaded from (last successful sync - `overlapHours`) up to now. `state-<location>.json` keeps
  the last successful sync and only moves after OrangeHRM accepts every batch, so a failed run
  (internet down, database locked) is caught up by the next one. Punches made after 23:15 go with
  the next morning's 08:00 run. The last run (23:15) comes before WFO's nightly evaluation at 23:30, and
  weekends run too, so weekend punches show the same day. The first run starts at midnight today; put an earlier
  `lastSyncedAt` in `state-<location>.json` to load older days.
- It opens the database in shared mode, for under a second. It asks for read-only (`Mode=Read|Share Deny None`) and falls back to the default shared mode when the Jet driver rejects that; it only ever runs SELECTs.
  Access allows many connections at once through its `.ldb` lock file. The account must be able to
  create that file in the database folder; SYSTEM can.
- It runs in 32-bit PowerShell because eTimeTrackLite's Access drivers are 32-bit. It tries the ACE
  driver, then Jet.
- Rows of eTimeTrackLite's Employees table whose `EmployeeCode` starts with `del_` (any case) are
  deleted entries it keeps: they are ignored, so they no longer make a device number look shared by
  two employees (which sent that person's punches under the device number, to be skipped as unknown).
- Log: `essl-sync.log` next to the script.

### Locations and secrets

`config.json` is organised by location (see `config.example.json`): an `orangehrm` section (`baseUrl`,
`clientId`, `clientSecretSecret`, `timezone`) and a `locations` list, each with a `name`, an optional
`timezone`, and its sources: `etimetracklite` (`dbPath`, `overlapHours`) and/or `semac` (a list of
devices). Every source runs on its own: one that fails is logged (`FAILED (<location> <source>): ...`) and
the others still run; the script then exits 1. Log lines start with the location and source.

- **Secrets are not in `config.json`.** `.\essl-sync.ps1 -SetSecret <name>` (elevated, as Administrator)
  prompts for the value and stores it in `HKLM\SOFTWARE\OrangeHRM\EsslSync` (64-bit registry view, so
  32-bit and 64-bit PowerShell see the same key), encrypted with DPAPI for this machine and with the key
  readable by SYSTEM and Administrators only. `config.json` names the secret: `clientSecretSecret`,
  `passwordSecret`. A plain `clientSecret` / `password` (older configs) still works, with a warning in the log.
  Off Windows (testing only) a secret is read from `$env:ESSL_SYNC_SECRET_DIR/<name>`.
- **The old flat `config.json` still works**: it is read as one location, `Pune`, with an eTimeTrackLite
  database. The eTimeTrackLite watermark moves from `state.json` to `state-<location>.json`: the first run
  reads the old file, writes the new one and renames the old one to `state.json.migrated`.
- `-NoSend` reads and logs every source and sends nothing (watermarks untouched). `-Inspect` and
  `-ListEmployees` read the first location with an eTimeTrackLite database, or `-Location <name>`.
- `-BackfillPresenceFrom yyyy-MM-dd` back-fills every source (presence only, from that date).

### eSSL devices read directly (`zk`)

A location's `zk` list (`name`, `ip`, `port` 4370, `days` 7) reads each eSSL/ZKTeco device's attendance log
over TCP itself, so punches no longer wait for eTimeTrackLite's downloads. Only read commands are sent:
connect, read sizes, read the attendance log (prepare / read / free buffer), exit; nothing that writes,
clears the log or changes settings. The device asks for its Comm Key even when it is 0: set `commKey` on the
device entry when it is not 0. Older devices answer only over UDP (TCP 4370 closed): set `"protocol": "udp"` on
the device entry. Device user numbers are mapped to employee codes
with the location's eTimeTrackLite Employees table, as before. Each run re-sends the last `days` days.
`"ignoreDeviceIds": [15]` under `etimetracklite` leaves out punches eTimeTrackLite downloaded from those devices
(ids from its Devices table, listed by `-Inspect`; Pune's 15 is the access-control device 192.168.1.202).
`"readPunches": false` under `etimetracklite` stops reading punches from the `.mdb` (its Employees table is
still used) once the direct read is trusted.

Confirmed on 24 Dec on Pune's 192.168.1.202 (40-byte records, Comm Key 0; an access-control device, not read in
production) and against a simulated device
(40- and 16-byte records, whole and chunked reads, with and without a Comm Key). 192.168.1.201 was off the
network at the time; on 28 Dec it was back and read over UDP only (TCP 4370 closed, Comm Key not asked).

`tools/essl-sync/zk-test.ps1 -Ip <device ip> [-Protocol udp] [-CommKey n] [-Days 2] [-Show 20]` tries one device on its own:
it reads the log, prints the count and the latest punches, and sends nothing to OrangeHRM.

### Semac door controllers (Indore)

Semac (Chiyu "BF" series) door controllers are read through their built-in web server (`semac` devices:
`name`, `url`, `user`, `passwordSecret`, optional `ignoreUserIds`). The office PC must reach each device's
address (Indore: `http://192.168.11.224`).

- Each run exports yesterday and today from the device's Access Log page (all users, text export) with two
  GETs and basic auth:
  `if.cgi?redirect=UserLog.htm&failure=fail.htm&type=search_user_log&type=0&sel=1&u_id=&even=0 (x5)`
  `&year=<yy>&mon=<mm>&day=<dd>` (from, then to) `&card=0 (x8)&fun_t=1&e_t=0` answers 302 with a file
  name (`MMDDYY.txt`), then that file is downloaded:
  `No.,User id,User name,Card No,Date,Time,IN/OUT,Door` (`MM/dd/yyyy`, `HH:mm:ss`). Nothing on the
  device is changed; the export file is the device's own.
- `User id` is the OrangeHRM Employee Id (checked 24 Dec: 23 of 25 ids are Indore employees; `1` and
  `2` are not). The device's IN/OUT is ignored: the rules above work out punch in and out. The punches
  count as source `essl`, sent with the same OAuth client.
- No watermark: re-sending is harmless (R4), so every run sends the last `days` days again (per device,
  default 7, today included): a PC or device down for a few days loses nothing.
- Device account: the device has Administrator, Operator and User web logons. The User logon
  (`Biz4Sol-Semac01`) can query and export the Access Log but opens none of the settings pages (checked
  24 Dec); use it.

Upgrading a PC that runs the older script (flat `config.json`, plain `clientSecret`, `state.json`):

1. Lock the folder first: anyone who can edit the script or `config.json` can make SYSTEM send the
   secrets elsewhere. Elevated: `icacls C:\essl-sync /inheritance:r /grant:r "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F"`,
   then `icacls C:\essl-sync` and check only those two remain.
2. Copy the new `essl-sync.ps1` over the old one. It still reads the old `config.json` (as location
   `Pune`), so the scheduled task keeps working from here on.
3. Elevated, in that folder: `.\essl-sync.ps1 -SetSecret orangehrm-client` (the value now in `clientSecret`)
   and `.\essl-sync.ps1 -SetSecret indore-semac` (the Indore device's User logon password).
4. Rewrite `config.json` in the location layout of `config.example.json`, with `clientSecretSecret` and
   `passwordSecret` and no plain secrets. Keep a copy of the old file outside the folder until step 6 passes,
   then delete it.
5. Elevated, in 32-bit PowerShell: `.\essl-sync.ps1 -NoSend`; confirm both `Pune eTimeTrackLite: read ...` and
   `Indore Door: ... rows exported`. Then let the next scheduled run (as SYSTEM) go and check `essl-sync.log`
   for `sent` lines and no `FAILED`.
6. `state.json` becomes `state.json.migrated` after the first successful Pune run; `state-Pune.json` holds the
   watermark from then on.

Setup on the PC:

1. Copy the folder to `C:\essl-sync`, copy `config.example.json` to `config.json` and fill it in.
   `baseUrl` is the address up to and including `/index.php` if your URLs contain it. Store the secrets it
   names, in an elevated PowerShell: `.\essl-sync.ps1 -SetSecret orangehrm-client`, `.\essl-sync.ps1 -SetSecret indore-semac`.
2. In 32-bit PowerShell (`C:\Windows\SysWOW64\WindowsPowerShell\v1.0\powershell.exe`):
   `cd C:\essl-sync; .\essl-sync.ps1 -Inspect`.
3. Restrict the folder: `icacls C:\essl-sync /inheritance:r /grant:r "SYSTEM:(OI)(CI)F" "Administrators:(OI)(CI)F"`
   (the log and the eTimeTrackLite exports hold employee data).
4. As Administrator: `.\install-task.ps1`.

## Notes and hardening (not addressed in code)

- **The PC holds an Admin credential.** The client secret in `config.json` gets tokens that act as
  an Admin user over the whole REST API, not just this endpoint (OAuth scopes are not supported).
  It can't create punches through the generic punch endpoints (403), but it can edit records
  through the record edit API; an edit keeps the sources, so it can't create office presence.
  Keep the ACL from step 3. Consider allowing `/oauth2/token` and the import endpoint only from the
  office IP at the web server.
- **Moving eTimeTrackLite to SQL Server** later changes only `Open-Database` in the script (the
  provider and connection string). The tables are the same.
