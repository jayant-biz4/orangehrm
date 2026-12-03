# Fork patch: leave audit

Not part of upstream OrangeHRM. Records who created and changed each leave day, and every status change.

## What is recorded

### Columns on `ohrm_leave` (one row per leave day)

| Column | Filled by | Value |
|---|---|---|
| `created_at` | Database | When the row was inserted |
| `updated_at` | Database | When the row last changed |
| `created_by` | OrangeHRM | `ohrm_user.id` of the user who created it |
| `updated_by` | OrangeHRM | `ohrm_user.id` of the user who last changed it |

All four are filled for every row: rows that miss a value are filled by the backfill (below). The
columns stay nullable so that inserts by other systems (direct SQL) do not fail; the hourly backfill
fills them afterwards.

Times are in the database server's time zone (same as the other OrangeHRM timestamps).

### Table `ohrm_leave_status_history`

One row per status change of a leave day: `leave_id`, `leave_request_id`, `old_status` (`NULL` when the
leave was created), `new_status`, `changed_by` (`ohrm_user.id`; the system user for automatic changes), `changed_at`.

Status values: `-1` rejected, `0` cancelled, `1` pending approval, `2` scheduled (approved), `3` taken,
`4` weekend, `5` holiday.

Example: who approved or cancelled a leave request

```sql
SELECT h.leave_id, l.date, h.old_status, h.new_status, u.user_name, h.changed_at
FROM ohrm_leave_status_history h
JOIN ohrm_leave l ON l.id = h.leave_id
LEFT JOIN ohrm_user u ON u.id = h.changed_by
WHERE h.leave_request_id = 123
ORDER BY h.id;
```

## Who counts as the user

- Web: the logged-in user.
- REST API with an OAuth token: the token's user (for the client credentials grant, the service user the
  client is linked to).
- Console commands, cron and anything else without a user: the **system user**, the active Admin-role
  user with the lowest id (normally the admin created at install).
- Approved leave whose date has passed becomes "taken" automatically: recorded as the system user. The
  approver is still in the earlier history row.

Because the system user is a real admin account, "changed by admin" in the data can mean either that
admin or an automatic change. The history shows which: automatic "taken" rows are `2 -> 3`.

## Backfill

`orangehrm:leave:audit-backfill` fills only empty columns (values already set are kept). It runs at the
end of the schema step and hourly (minute 17) from the OrangeHRM scheduler.

| Column | Taken from, in order |
|---|---|
| `created_at` | Earliest comment on the leave day or its request (`ohrm_leave_comment`, `ohrm_leave_request_comment`) - its time; else the request's `date_applied` at 00:00 |
| `created_by` | That comment's author (`created_by_id`, else the user account of `created_by_emp_number`); else the user account of the leave's employee; else the system user |
| `updated_at` / `updated_by` | The created values |

Note: upstream stores the leave's **from date** in `date_applied`, so for old leaves without comments
`created_at` is the first day of the leave, not when it was applied (it can even be in the future).
The earliest comment is usually the applicant's, but if the applicant left none it can be the
approver's. Old leaves get no history rows.

## Gaps

- **Writes that bypass OrangeHRM** (direct SQL, e.g. the current hr-automation jobs): the database sets
  the times at once; `created_by` / `updated_by` are empty for up to an hour, then the backfill sets them
  (comment author, else the employee's user, else the system user). No history row is written. Moving
  those jobs to the OrangeHRM API (see the hr-automation spec) closes this.
- **Leaves that existed before this patch**: filled by the backfill (approximate, see above); no history.
- **Leave requests** (`ohrm_leave_request`) and comments are not changed; the leave days carry the audit.
- No screen or API shows the history yet; query the table.

## Deploying

1. Deploy the code.
2. `php bin/console orangehrm:leave:audit-schema` (safe to re-run). It adds four nullable columns to
   `ohrm_leave`, creates the history table and runs the backfill (one UPDATE per leave row, in batches
   of 500). On MySQL 8 adding the columns is near-instant; setting the
   defaults may rebuild `ohrm_leave`, which takes seconds for tens of thousands of rows. Run it outside
   busy hours.
3. `php bin/console orm:generate-proxies` and **`php bin/console cache:clear`**. Without `cache:clear`
   OrangeHRM keeps the old cached mapping of `Leave` and `created_by` / `updated_by` stay empty until the
   hourly backfill (the history is still written).
4. Check `orangehrm:run-schedule` is in cron (every minute).

## Code

- `installer/Migration/Fork/LeaveAudit/` (5.9.1 entry in `AppSetupUtility`)
- `src/plugins/orangehrmLeavePlugin/Subscriber/LeaveAuditListener.php` - Doctrine `onFlush` /
  `postFlush` listener, registered in `LeavePluginConfiguration::initialize()`. It ignores the changes
  Doctrine reports for equal values (decimal columns loaded as `"8.00"` and set back as `8.0`), so
  merely loading a leave does not change `updated_by`.
- `src/plugins/orangehrmLeavePlugin/entity/Leave.php` - `createdBy` / `updatedBy`
- `src/plugins/orangehrmLeavePlugin/Dao/LeaveRequestDao.php` - `markApprovedLeaveAsTaken()` locks the
  rows, marks them taken and writes history in one transaction
- `installer/Migration/Fork/LeaveAudit/Backfill.php` - backfill and the system user lookup
- `src/plugins/orangehrmLeavePlugin/Command/LeaveAuditSchemaCommand.php`, `LeaveAuditBackfillCommand.php`
- `src/plugins/orangehrmLeavePlugin/test/Subscriber/LeaveAuditListenerTest.php`, `LeaveAuditBackfillTest.php`
