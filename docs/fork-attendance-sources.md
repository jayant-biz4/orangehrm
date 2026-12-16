# Fork patch: attendance sources

Not part of upstream OrangeHRM. Added on top of 5.9.1 (branch `feat/attendance-sources`). Design:
`docs/superpowers/specs/2026-12-14-attendance-sources-design.md`.

## What and why

Every punch records where it came from: the web, the mobile app, an API client, the eSSL device or
the Teams bot. Notes no longer decide anything. Only a source that proves office presence (`essl`)
can count as presence for work-from-office rules.

## Tables (Attendance plugin)

`ohrm_attendance_source`: `source_key` (`web`, `app`, `api`, `unknown`, `essl`, `teams`),
`module_name` (owning plugin's module, null for built-ins), `office_presence` (only `essl`). Label:
lang string `attendance.source_<key>`. Rows are never deleted.

`ohrm_attendance_record_source`: one row per record, `attendance_record_id` (BIGINT, FK ON DELETE
CASCADE), `punch_in_source_id`, `punch_out_source_id` (null while punched in),
`punch_in_client_id` / `punch_out_client_id` (OAuth client that sent the punch, no FK),
`punch_in_edited_at` / `punch_out_edited_at` (UTC, set when someone changes that punch's date or
time; for an own punch out of a punch in left open on an earlier day (the employee enters the time):
punch_out_edited_at is set).

Read rules: no row → both punches `unknown`; a punch out without a source → `unknown`.

`ohrm_attendance_source_status_log`: `source_key`, `enabled`, `changed_at` (UTC), written when a
source's module is switched (Admin > Configuration > Modules) and when a plugin step adds its module.

Setting `attendance.sources_recorded_since` (`Y-m-d`): the day sources started being recorded.

## Where a punch's source comes from

`SourceResolver`, from the request attribute `_oauth_client_id` that `OAuthSubscriber` sets for a
bearer token:

- no client (browser session) → `web`;
- the mobile app's client → `app` (mobile punching is blocked in this fork; kept as a label);
- a client listed in a plugin's setting (`essl_device.oauth_client_ids`,
  `teams_bot.oauth_client_ids`, JSON lists of `ohrm_oauth2_client.id`) → that plugin's source;
- any other client → `api`.

The client never states its source. `_oauth_client_id` is excluded from strict parameter checks.

Upstream paths:

| Path | Source |
|---|---|
| Own and proxy punch in/out | resolved; a disabled source → 403; an office-presence plugin's client → 403 (it must use its plugin) |
| Edit (`AttendanceRecordAPI` PUT) | both kept; `*_edited_at` set when that punch's time changes (not for a note-only edit) |
| Own punch out of a punch in left open on an earlier day | resolved as above; `punch_out_edited_at` set when the entered time is more than 180 s before now |
| Delete | database cascade |

All writes go through `AttendanceService::savePunchRecord(record, SourceChange)`, in the caller's
transaction (the proxy punch out and the edit gained one).

## Back-dated punch out

An employee whose open punch in is from an earlier day enters the punch out's date and time on the
Punch Out page (date defaults to the punch in's date), whether or not "employee can change current
time" is on. Proxy punch outs are unchanged.

- Earlier day: the punch in's user date (its own timezone) is before today in the timezone the punch
  out is sent with (`timezoneOffset` of the request; the page sends the browser's).
- `MyAttendanceRecordAPI` accepts a punch out after the punch in and not later than now + 180 s,
  setting on or off. Any own punch out later than now + 180 s is refused ("Punch Out Time Should Not
  Be in the Future"). A same-day punch in keeps the usual rules.
- Deploy: two lang strings (`attendance.punch_in_still_open`,
  `attendance.punch_out_cannot_be_in_the_future`) come with `Fork/AttendanceSources`. On an instance
  that already ran it: `php bin/console orangehrm:attendance:sources-schema`, then `cache:clear`.

## Plugins

A source plugin implements `AttendanceSourceProviderInterface` in its global
`config/<Name>PluginConfiguration.php` (key, module, day start, client setting). A source is active
when its row exists, a plugin defines it and its module is on. Plugins read and write attendance only
through `AttendanceQueryService` (`getRecordsInWorkDay`, returns `AttendanceRecordView`) and
`AttendancePunchService` (`createRecord`, `replacePunches`, `setPunchOut`, taking `PunchData`).

- `orangehrmEsslDevicePlugin`: source `essl`, module `essl_device`, see `docs/fork-essl-device.md`.
- `orangehrmTeamsBotPlugin`: source `teams` (not office presence), module `teams_bot`, no endpoint.
  Until the bot calls the proxy punch API with a client listed in `teams_bot.oauth_client_ids`,
  hr-automation writes the source rows itself: see
  `docs/superpowers/specs/2026-12-14-teams-bot-attendance-source-handoff.md`.

Display: My Records and Employee Records show Punch In Source and Punch Out Source (`meta.sources`
of the record list API).
The PunchIn Report (Time > Reports) has the same two columns. The Punch Out
form shows Punched In Source (`meta.sources` of `GET /api/v2/attendance/records/latest`).

## Migration

Fork steps under `'5.9.1'` in `AppSetupUtility::MIGRATIONS_MAP`, after `JobTitleSubunits`, in order:

1. `Fork/AttendanceSources`: the three tables, built-in sources, lang strings,
   `attendance.sources_recorded_since` (`orangehrm:attendance:sources-schema`).
2. `Fork/EsslDevice`: source, backfill from notes, API permission rename, client list, module last
   (`orangehrm:essl-device:schema`).
3. `Fork/TeamsBot`: source, empty client list, module off (`orangehrm:teams-bot:schema`).

`php bin/console orangehrm:attendance:sources-setup` runs the three in order and prints warnings.
Every part is skipped when already done.

## Deploy (production, go-live 1 Jan 2027)

1. Right after a sync, **pause the eSSL PC's scheduled task**. Put the web in **maintenance mode**:
   staff punches would fail between the new code and the new tables.
2. Pull. The release adds two plugins, so `src/composer.json` and the committed optimized autoload
   change. Prod's `src/vendor/composer/autoload_classmap.php` and `autoload_static.php` differ from
   git (no-dev regeneration): reset those two, pull and regenerate in **one command with nothing in
   between** (`composer --working-dir=<root>/src dump-autoload -o --no-dev --no-scripts` as
   `www-data`); until regenerated every request fails. Then `chown -R www-data:www-data src web`.
3. Check the eSSL client exists: `SELECT id, client_id FROM ohrm_oauth2_client WHERE client_id = 'essl-sync' OR name = 'essl-sync'`
   (on production it is the client's name; its `client_id` is generated).
4. As `www-data`: `php bin/console orangehrm:attendance:sources-setup`, then `cache:clear`,
   `orm:generate-proxies`. A warning about `essl-sync` means no client may import yet:
   `orangehrm:essl-device:clients --add <client_id>`.
5. Leave maintenance mode. Smoke tests: login page 200; one web punch shows source `Web` on My
   Records. The eSSL Device and Teams Bot modules are added **off**. When the PC's sync is to run:
   switch on eSSL Device Module, re-enable the PC task, trigger it once, expect HTTP 200 and new
   punches showing `eSSL Device` (while off, the import answers 403). Switch on Teams Bot Module
   when the bot calls the API.

## Rollback

Restore the previous code, then:

```sql
UPDATE ohrm_api_permission SET api_name = 'OrangeHRM\\Attendance\\Api\\AttendanceDeviceImportAPI'
 WHERE api_name = 'OrangeHRM\\EsslDevice\\Api\\DeviceImportAPI';
DELETE FROM ohrm_module WHERE name IN ('essl_device', 'teams_bot');
DELETE FROM hs_hr_config WHERE name IN ('essl_device.oauth_client_ids', 'teams_bot.oauth_client_ids',
 'attendance.sources_recorded_since');
-- optional, the old code ignores them:
DROP TABLE ohrm_attendance_record_source;
DROP TABLE ohrm_attendance_source_status_log;
DROP TABLE ohrm_attendance_source;
```

Notes were never changed, so the old note-based import works as before.

## Known limits

- Records punched before the release are `unknown`, except the device's (backfilled from notes).
  Purged employees' device records stay `unknown` (purge overwrites notes); a hand-typed
  `eSSL device` note became `essl`.
- The eSSL client acts as an Admin user: it can't punch through the generic endpoints, but it can
  edit records; an edit keeps the sources, so it can't create office presence.
