# Fork patch: leave audit

Not part of upstream OrangeHRM. Records who created and changed each leave day, and every status change.

## What is recorded

### Columns on `ohrm_leave` (one row per leave day)

| Column | Filled by | Value |
|---|---|---|
| `created_at` | Database | When the row was inserted |
| `updated_at` | Database | When the row last changed |
| `created_by` | OrangeHRM | `ohrm_user.id` of the user who created it |
| `updated_by` | OrangeHRM | `ohrm_user.id` of the user who last changed it; `NULL` when the system changed it |

Times are in the database server's time zone (same as the other OrangeHRM timestamps).

### Table `ohrm_leave_status_history`

One row per status change of a leave day: `leave_id`, `leave_request_id`, `old_status` (`NULL` when the
leave was created), `new_status`, `changed_by` (`ohrm_user.id`, `NULL` for the system), `changed_at`.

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
- Console commands and cron: `NULL`.
- Approved leave whose date has passed becomes "taken" automatically: recorded with `NULL` (system), and
  `updated_by` is set to `NULL`. The approver is still in the history.

## Gaps

- **Writes that bypass OrangeHRM** (direct SQL, e.g. the current hr-automation jobs): `created_at` /
  `updated_at` are still filled by the database, but `created_by` / `updated_by` are not set and no
  history row is written. Moving those jobs to the OrangeHRM API (see the hr-automation spec) closes
  this.
- **Leaves that existed before this patch**: all four columns are `NULL` and they have no history.
  `ohrm_leave_request.date_applied` cannot be used to fill `created_at`: despite its name, upstream
  stores the leave's from date there.
- **Leave requests** (`ohrm_leave_request`) and comments are not changed; the leave days carry the audit.
- No screen or API shows the history yet; query the table.

## Deploying

1. Deploy the code.
2. `php bin/console orangehrm:leave:audit-schema` (safe to re-run). It adds four nullable columns to
   `ohrm_leave` and creates the history table. On MySQL 8 adding the columns is near-instant; setting the
   defaults may rebuild `ohrm_leave`, which takes seconds for tens of thousands of rows. Run it outside
   busy hours.
3. `php bin/console orm:generate-proxies` and **`php bin/console cache:clear`**. Without `cache:clear`
   OrangeHRM keeps the old cached mapping of `Leave` and `created_by` / `updated_by` stay empty (the
   history is still written).

## Code

- `installer/Migration/Fork/LeaveAudit/` (5.9.1 entry in `AppSetupUtility`)
- `src/plugins/orangehrmLeavePlugin/Subscriber/LeaveAuditListener.php` - Doctrine `onFlush` /
  `postFlush` listener, registered in `LeavePluginConfiguration::initialize()`. It ignores the changes
  Doctrine reports for equal values (decimal columns loaded as `"8.00"` and set back as `8.0`), so
  merely loading a leave does not change `updated_by`.
- `src/plugins/orangehrmLeavePlugin/entity/Leave.php` - `createdBy` / `updatedBy`
- `src/plugins/orangehrmLeavePlugin/Dao/LeaveRequestDao.php` - `markApprovedLeaveAsTaken()` locks the
  rows, marks them taken and writes history in one transaction
- `src/plugins/orangehrmLeavePlugin/Command/LeaveAuditSchemaCommand.php`
- `src/plugins/orangehrmLeavePlugin/test/Subscriber/LeaveAuditListenerTest.php`
