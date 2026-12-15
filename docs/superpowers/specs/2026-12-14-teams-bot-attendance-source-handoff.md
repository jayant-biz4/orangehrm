# Teams bot: tag your attendance punches with their source (interim)

For: the hr-automation team (Teams bot).
From: the OrangeHRM fork team. Status: **final**. The tables and the `teams` source are on
production since 15 Dec 2026 (release v5.9.1-biz4.8) and on the test server.

## What's changing in OrangeHRM

OrangeHRM will record **where each punch came from**: web, mobile app, eSSL biometric device, Teams
bot, and later others. The source is stored per punch (punch-in and punch-out separately) in a small
side table next to `ohrm_attendance_record`. Reports and the work-from-office (WFO) module use it, for
example to show "punched in from Teams" instead of guessing.

OrangeHRM's own code sets the source for web, app and device punches. **The bot writes attendance
records directly in the database, so OrangeHRM can't see those punches.** Without your change,
they show as source `unknown`.

Moving the bot to the OrangeHRM REST API is the long-term plan. Until then, please add the two
statements below to the bot's existing punch code. Nothing else about how you write attendance
records changes.

## The tables (created by OrangeHRM; you only write to the second one)

`ohrm_attendance_source`: the list of sources. **Read only for you.**

| Column | Notes |
|---|---|
| `id` | int |
| `source_key` | `web`, `app`, `unknown`, `essl`, `teams`, … Yours is **`teams`** |

`ohrm_attendance_record_source`: one row per attendance record.

| Column | Notes |
|---|---|
| `attendance_record_id` | PK, = `ohrm_attendance_record.id`. Deleted automatically with the record |
| `punch_in_source_id` | `ohrm_attendance_source.id` of the punch-in's source |
| `punch_out_source_id` | same for the punch-out; NULL while punched in |
| `punch_in_edited_at`, `punch_out_edited_at` | UTC datetime, NULL unless someone corrected that punch's time |

## What the bot must do

Run each statement **in the same database transaction** as the bot's own insert or update of
`ohrm_attendance_record`, after it, so either both are saved or neither is. `:record_id` is the
`ohrm_attendance_record.id` the bot just inserted or updated.

### 1. When the bot punches someone in (inserts a record)

```sql
INSERT INTO ohrm_attendance_record_source
    (attendance_record_id, punch_in_source_id, punch_out_source_id)
SELECT :record_id, s.id, NULL
FROM ohrm_attendance_source s
WHERE s.source_key = 'teams'
ON DUPLICATE KEY UPDATE attendance_record_id = attendance_record_id;
```

The `ON DUPLICATE KEY` part makes a retry harmless; it never changes an existing row.

### 2. When the bot punches someone out (updates a record's punch-out)

The record may have been punched in somewhere else (web, app, device) and may or may not already
have a source row. This sets only the punch-out source and keeps the punch-in source:

```sql
INSERT INTO ohrm_attendance_record_source
    (attendance_record_id, punch_in_source_id, punch_out_source_id)
SELECT :record_id, u.id, t.id
FROM ohrm_attendance_source t
JOIN ohrm_attendance_source u ON u.source_key = 'unknown'
WHERE t.source_key = 'teams'
ON DUPLICATE KEY UPDATE punch_out_source_id =
    (SELECT s.id FROM ohrm_attendance_source s WHERE s.source_key = 'teams');
```

(If no row existed, the punch-in source is set to `unknown`, because we can't know it.)

### Rules

- **Only for punches the bot makes.** Never change `punch_in_source_id` of an existing row, and
  never write rows for records the bot didn't punch.
- **Edits.** If the bot ever corrects the date or time of an existing punch, keep the source and
  mark the edit (use `punch_out_edited_at` for a punch-out correction):

  ```sql
  INSERT INTO ohrm_attendance_record_source
      (attendance_record_id, punch_in_source_id, punch_in_edited_at)
  SELECT :record_id, u.id, UTC_TIMESTAMP()
  FROM ohrm_attendance_source u WHERE u.source_key = 'unknown'
  ON DUPLICATE KEY UPDATE punch_in_edited_at = UTC_TIMESTAMP();
  ```
- **Deletes.** If the bot deletes an attendance record, its source row goes with it automatically.
  Nothing to do.
- **Don't write to `ohrm_attendance_source`** and don't hard-code its ids: they differ between
  servers. Always look up by `source_key` as above.
- Everything else (columns of `ohrm_attendance_record`, notes, state, timezones) stays exactly as
  the bot writes it today.

## Rollout

1. **OrangeHRM release first.** Done: both tables and the `teams` source exist on production and
   on the test server.
2. **Ship your change behind a setting** (e.g. `ORANGEHRM_WRITE_PUNCH_SOURCE=false` by default) and
   turn it on only after step 1. Before step 1 the table doesn't exist and the statements would fail,
   rolling back the punch.
3. **Startup check** (recommended): when the setting is on, check once that
   `SELECT id FROM ohrm_attendance_source WHERE source_key = 'teams'` returns a row. If not, log a
   warning and skip the source statements, rather than failing punches. (The statements above insert
   nothing when the `teams` row is missing; they only fail when the table itself is missing.)
4. **Past punches** stay `unknown`. No backfill is needed from your side.
5. **The "Teams Bot Module" switch** (Admin > Configuration > Modules) is off and doesn't affect
   these statements: it only controls punches made through the OrangeHRM API. Leave it as it is.

## How to test (on the OrangeHRM test server, before production)

1. Punch in from Teams. Expect one row for the new record: punch-in source = `teams`, punch-out NULL.
2. Punch out from Teams. Expect the same row with punch-out source = `teams`.
3. Punch in on the OrangeHRM website, then punch out from Teams. Expect punch-in `web` (set by
   OrangeHRM), punch-out `teams`.
4. Repeat step 1's statement for the same record (simulated retry). Expect no change and no error.
5. Delete a bot-created record. Expect its source row gone.

Check query:

```sql
SELECT r.id, r.state, r.punch_in_user_time, r.punch_out_user_time,
       si.source_key AS punch_in_source, so.source_key AS punch_out_source
FROM ohrm_attendance_record r
LEFT JOIN ohrm_attendance_record_source rs ON rs.attendance_record_id = r.id
LEFT JOIN ohrm_attendance_source si ON si.id = rs.punch_in_source_id
LEFT JOIN ohrm_attendance_source so ON so.id = rs.punch_out_source_id
WHERE r.employee_id = :emp_number
ORDER BY r.id DESC
LIMIT 10;
```

## Later

When the bot moves to the OrangeHRM REST API, OrangeHRM sets the source itself and these statements
are removed. At that point the OrangeHRM admin adds the bot's OAuth client to the Teams bot client
list and switches the Teams Bot Module on. Questions: contact the OrangeHRM fork team.
