# Fork patch: attendance import from the eSSL device

Not part of upstream OrangeHRM. Added on top of 5.9.1 (branch `feat/essl-attendance-sync`).

## What and why

Staff punch on the eSSL biometric device whenever they enter or leave the office, including lunch
and errands. eTimeTrackLite, on an office PC,
downloads the punches into its MS Access database. A PowerShell script on that PC
(`tools/essl-sync/`) sends the punches every 15 minutes to OrangeHRM, which turns them into
attendance records. OrangeHRM is in the cloud, so the PC only needs outbound HTTPS.

```
eSSL device -> eTimeTrackLite (.mdb) -> essl-sync.ps1 (Task Scheduler) -> POST /api/v2/attendance/device-import
```

There is no schema change. Device records are marked by their punch-in note.

### Rules

| # | Rule |
|---|---|
| R1 | One attendance record per employee per **work day**. A work day starts at `dayStartsAt` (sent by the script, `08:00`) and ends at the same time the next morning. A punch before `dayStartsAt` belongs to the work day before: leaving at 04:00 closes the previous evening. |
| R2 | Punch in is the earliest punch of the work day, punch out is the latest. Punches in between (lunch, errands) are ignored. If the latest is less than 5 minutes after the earliest (`MIN_WORK_SECONDS`), it is a repeated tap: the record stays `PUNCHED IN` with no punch out. |
| R3 | A device record has the punch-in note `eSSL device` (`AttendanceDeviceImportService::DEVICE_NOTE`). The import changes only those records. Records punched on the web (or added by hand) are never touched. |
| R4 | Each sync merges its punches with the times already on the day's device record, so a sync that covers only part of a day never loses earlier punches, and re-sending the same punches changes nothing. |
| R5 | The device's employee code must equal the employee's **Employee Id** in PIM, exactly. Purged employees are not matched; terminated ones are. A code that matches nobody, or more than one employee, is skipped and reported in the response. |
| R6 | Absent days create nothing. Leave is not touched. |
| R7 | The device never creates a second record for a work day that already has one, and never touches a punch in made on the web, app or bot. Each punch belongs to the latest record punched in at or before it. **Device record:** merged as in R2/R4, so it keeps the punches until the next web record starts (and may start earlier). **Web record:** while it has no punch out, the last punch becomes its punch out, marked with the punch-out note `eSSL device`, and later syncs move it later as the day goes on (the 5 minutes of R2 count from the web punch in). A punch out made on the web is never touched: those punches are skipped, and the response's `skipped` / `skippedDays` (`"<empCode> <work date>"`) list the day. Punches before a web record that starts the day are ignored. |

### Documented behaviours

- **Editing a device record.** The script re-sends the last 24 hours plus everything since its last
  successful sync. While a day's punches are still being re-sent, R4 widens the record back to them:
  an edit that moves punch in later or punch out earlier is undone on the next sync, and a deleted
  record comes back. Correct device records after the day's punches have left that window (in
  practice, from the next working day), and keep the note.
- **Changing or removing the note** makes it a web record to the import: the day is skipped from
  then on (R7), and HR's times stay.
- **Web punch in, no punch out.** The device fills the punch out (R7). Because syncs run all day, the
  punch out first shows the latest punch so far (say, going out for lunch) and moves later with each
  sync. Meanwhile the record reads `PUNCHED OUT`, so the employee's Punch In/Out page offers Punch In
  again: punching in on the web then creates a second record, and the day is skipped from then on.
- **Editing a device-filled punch out** on a web record behaves like editing a device record: while
  the day's punches are still re-sent, an earlier punch out is moved back to the last device punch.
  Clear the punch-out note to keep HR's time.
- **Web record added after the device record**, for example a bot punch in after the lunch exit
  was synced (the web page, the app and the bot all allow it once the device record is closed).
  The day then has two records that don't overlap: the device record keeps the punches up to the
  web punch in, the web record gets the later ones as its punch out (R7). Working from home after
  a morning in the office is recorded the same way.
- **Web punch out on a device record.** While a device record is `PUNCHED IN`, the employee's own
  Punch In/Out page offers Punch Out on it. That punch-out time is then kept like a device punch
  (R4) if it is later than the device punches.
- **Forgotten punch out.** A work day with one punch stays `PUNCHED IN`. The next morning's first
  punch is after `dayStartsAt`, so it opens a new work day; it never closes the forgotten one. HR
  fixes the forgotten day by hand.
- **Forgotten punch in.** A single evening punch is recorded as the punch in. The import cannot tell
  the difference.
- **Arriving before `dayStartsAt`** (for example 07:30 with an 08:00 start) puts that punch in the
  work day before: it becomes the previous day's punch out, or opens a record dated the previous
  day if there is none. **Leaving after `dayStartsAt`** (working through the night until 08:30)
  opens the next work day. Pick `dayStartsAt` in the hours when nobody arrives or leaves. The
  7 December export had arrivals from 09:18 and departures until 21:13.
- **Changing `dayStartsAt`** affects only days imported afterwards. A device record outside the new
  window of its day is not found, so re-sending that day creates a second record.
- **Shifts longer than 24 hours** cannot be represented.
- **One timezone per request**, given by the script (`Asia/Kolkata`). Offsets are stored the way
  web punching stores them (for example `5.5`), with the timezone name.

## API

`POST /api/v2/attendance/device-import` (`AttendanceDeviceImportAPI`), Admin role only, `create`
permission of data group `apiv2_attendance_device_import`.

```json
{"timezone": "Asia/Kolkata", "dayStartsAt": "08:00",
 "punches": [{"empCode": "1123", "timestamp": "2026-12-07T11:46:00"},
             {"empCode": "1123", "timestamp": "2026-12-07T20:07:00"}]}
```

- `timezone`: a PHP timezone name. `dayStartsAt`: `HH:MM`, 24-hour, two digits. `timestamp`: exactly `Y-m-d\TH:i:s`, local time in that timezone,
  no offset. `empCode`: string, 1 to 50 characters, no surrounding spaces. 1 to 1000 punches.
- One transaction per request. Response `data`:
  `{"punches": 2, "created": 1, "updated": 0, "unchanged": 0, "skipped": 0, "skippedDays": [], "unknownEmpCodes": [], "ambiguousEmpCodes": []}`.
  `created`, `updated` and `unchanged` count employee-days.

## Database migration

`installer/Migration/Fork/AttendanceDeviceImport/Migration.php` is a further step of the `'5.9.1'`
entry in `AppSetupUtility::MIGRATIONS_MAP`. It only seeds the API permission (`permission/api.yaml`),
and skips it if the data group already exists. The console command
`orangehrm:attendance:device-import-schema` runs the same `SchemaUpdate`.

## Deploy (in this order)

1. **Deploy the code.** No schema change and no maintenance mode needed. Until step 2 the new
   endpoint answers 403. Nothing else is affected.
2. **Seed the permission.** Upgrading from 5.9 or earlier: the upgrader does it. Instance already at
   5.9.1: `php bin/console orangehrm:attendance:device-import-schema`. Then
   `php bin/console cache:clear`.
3. **OAuth client** (see `docs/fork-client-credentials.md`): register a confidential client, for
   example `essl-sync`, and link it to a dedicated user with the **Admin** role:
   `php bin/console orangehrm:oauth:client-credentials essl-sync <username>`.
4. **Check employee codes.** Every employee's PIM Employee Id must equal their eSSL code. The
   response's `unknownEmpCodes` and the script log show the ones that don't.
5. **Set up the PC**, below.
6. **Smoke test** from the PC: `.\essl-sync.ps1` once by hand, then check the log and the employee's
   attendance records.

## The PC script (`tools/essl-sync/`)

| File | Purpose |
|---|---|
| `essl-sync.ps1` | Reads punches from the `.mdb` and posts them in batches of 500. `-Inspect` prints the tables and sample rows and sends nothing. |
| `config.example.json` | Copy to `config.json`: OrangeHRM base URL, OAuth client, `.mdb` path, timezone, `dayStartsAt` (`08:00`), `overlapHours` (24). |
| `install-task.ps1` | Registers the scheduled task: Monday to Friday, every 15 minutes, 08:00 to 22:00, as SYSTEM, in 32-bit PowerShell. |

- It reads the monthly `DeviceLogs_<month>_<year>` tables covering the window and the month before
  it, plus the plain `DeviceLogs` table (usually empty), columns `UserId` (the employee code, the
  same as the OrangeHRM Employee Id), `LogDate` (when the punch was made) and `DownloadDate` (when
  eTimeTrackLite fetched it from the device). Confirmed on the office PC with `-Inspect`.
- Punches are picked by `DownloadDate`, not `LogDate`: eTimeTrackLite does not always download at
  once (a punch at 21:27 was seen downloaded at 12:52 the next day), and a late download would
  otherwise fall behind the sync window. A punch downloaded more than a month after it was made is
  missed: load it by putting an earlier `lastSyncedAt` in `state.json`.
- Each run sends punches downloaded from (last successful sync - `overlapHours`) up to now. `state.json` keeps
  the last successful sync and only moves after OrangeHRM accepts every batch, so a failed run
  (internet down, database locked) is caught up by the next one. Punches made after 22:00 go with
  the next morning's 08:00 run, and weekend punches with Monday's, so a late departure shows up
  the next morning. The first run starts at midnight today; put an earlier
  `lastSyncedAt` in `state.json` to load older days.
- It opens the database in shared mode, for under a second. It asks for read-only (`Mode=Read|Share Deny None`) and falls back to the default shared mode when the Jet driver rejects that; it only ever runs SELECTs.
  Access allows many connections at once through its `.ldb` lock file. The account must be able to
  create that file in the database folder; SYSTEM can.
- It runs in 32-bit PowerShell because eTimeTrackLite's Access drivers are 32-bit. It tries the ACE
  driver, then Jet.
- Log: `essl-sync.log` next to the script.

Setup on the PC:

1. Copy the folder to `C:\essl-sync`, copy `config.example.json` to `config.json` and fill it in.
   `baseUrl` is the address up to and including `/index.php` if your URLs contain it.
2. In 32-bit PowerShell (`C:\Windows\SysWOW64\WindowsPowerShell\v1.0\powershell.exe`):
   `cd C:\essl-sync; .\essl-sync.ps1 -Inspect`.
3. Restrict the secret: `icacls C:\essl-sync\config.json /inheritance:r /grant:r "SYSTEM:R" "Administrators:F"`.
4. As Administrator: `.\install-task.ps1`.

## Notes and hardening (not addressed in code)

- **The PC holds an Admin credential.** The client secret in `config.json` gets tokens that act as
  an Admin user over the whole REST API, not just this endpoint (OAuth scopes are not supported).
  Keep the ACL from step 3. Consider allowing `/oauth2/token` and the import endpoint only from the
  office IP at the web server.
- **Moving eTimeTrackLite to SQL Server** later changes only `Open-Database` in the script (the
  provider and connection string). The tables are the same.
