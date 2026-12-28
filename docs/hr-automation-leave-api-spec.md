# Spec: hr-automation leave jobs move to the OrangeHRM API

Audience: hr-automation developers. Status: draft, 2026-12-02.
Background and the evidence for each problem: `docs/leave-balance-drift.md`.

## 1. Goal

Leave balances are different on the OrangeHRM screen, in the Teams bot and in OrangeHRM's apply
check. The cause is that hr-automation writes the leave tables directly: it inserts leave without the
link rows OrangeHRM uses to compute balances, and it edits `days_used` by hand.

**Rule from now on: hr-automation never writes an OrangeHRM leave table.** Every credit, deduction,
reversal and approval goes through the OrangeHRM REST API (`/api/v2/...`). OrangeHRM then books the
leave, links it to the right entitlement, keeps `days_used` in step and records who did it. Balances
stay consistent by construction.

Tables hr-automation must stop writing: `ohrm_leave`, `ohrm_leave_request`,
`ohrm_leave_leave_entitlement`, `ohrm_leave_entitlement`, `ohrm_leave_request_comment`. Read-only queries for reports are allowed (see §6).

Detection logic stays in hr-automation (attendance rules, Redmine timesheets, dates, amounts). Only
the *writing* moves.

## 2. Authentication: a separate API client for the leave jobs

OrangeHRM (our fork) supports the OAuth 2.0 **client credentials** grant. Details:
`docs/fork-client-credentials.md`.

The OrangeHRM team sets up, once:

| Item | Value |
|---|---|
| OrangeHRM user | `svc-leave-jobs`, with its own employee record "HR Automation (leave jobs)" that never takes leave |
| Role | Admin (needed: entitlements and leave of all employees) |
| OAuth client | `hr-automation-leave-jobs`, Confidential, linked to `svc-leave-jobs` |

This client is **separate** from any other client hr-automation uses, so it can be revoked or
rotated alone, and the leave history shows "HR Automation (leave jobs)" as the actor.

Getting a token:

```bash
curl -s https://<orangehrm-host>/index.php/oauth2/token \
  -d grant_type=client_credentials -d client_id=$ID -d client_secret=$SECRET
# {"token_type":"Bearer","expires_in":1800,"access_token":"..."}
```

- Send `Authorization: Bearer <token>` on every API call. No refresh token: on expiry or a 401, ask
  for a new token once, then retry the call once.
- Keep `client_id`/`client_secret` in `backend.env` (`ORANGEHRM_LEAVE_CLIENT_ID`,
  `ORANGEHRM_LEAVE_CLIENT_SECRET`). Never log the secret or the token. HTTPS only.
- Rotation: OrangeHRM creates a new client, you switch the env values, OrangeHRM disables the old
  client (`--disable` revokes its tokens at once).

## 3. API map

All paths are under `https://<orangehrm-host>/index.php`. Dates are `YYYY-MM-DD`. Request and
response bodies are JSON; results are in `data`, errors in `error.message` (HTTP 400/422).

| Job need | Call |
|---|---|
| Leave types | `GET /api/v2/leave/leave-types` |
| Leave periods (2 Jan to 1 Jan) | `GET /api/v2/leave/leave-periods` |
| An employee's entitlements of a type | `GET /api/v2/leave/leave-entitlements?empNumber=&leaveTypeId=&fromDate=&toDate=` |
| Add days to an entitlement | `POST /api/v2/leave/leave-entitlements` `{empNumber, leaveTypeId, fromDate, toDate, entitlement}` |
| Set an entitlement's days | `PUT /api/v2/leave/leave-entitlements/{id}` `{fromDate, toDate, entitlement}` |
| Balance before booking | `GET /api/v2/leave/leave-balance/leave-type/{leaveTypeId}?empNumber=&fromDate=&toDate=` |
| Book leave (assign) | `POST /api/v2/leave/employees/leave-requests?model=detailed` (body below) |
| Reverse one booked day | `PUT /api/v2/leave/leaves/{leaveId}` `{"action": "CANCEL"}` |
| Approve a pending request | `PUT /api/v2/leave/employees/leave-requests/{leaveRequestId}` `{"action": "APPROVE"}` |
| List leave requests | `GET /api/v2/leave/employees/leave-requests?fromDate=&toDate=&empNumber=&statuses[]=` |

Booking body:

```json
{
  "empNumber": 123,
  "leaveTypeId": 1,
  "fromDate": "2026-12-01",
  "toDate": "2026-12-01",
  "comment": "attendance_deduction: late punch-in 2026-12-01 (run 2026-12-02)",
  "duration": {"type": "full_day"}
}
```

`duration.type` is `full_day`, `half_day_morning`, `half_day_afternoon` or `specify_time` (with
`fromTime`/`toTime`, `HH:mm`). A quarter day is `specify_time` covering a quarter of the employee's
work shift (2 hours on the standard 8-hour shift). Multi-day requests also take `partialOption` and
`endDuration`; ask the OrangeHRM team before using them.

Behaviour to rely on:

- **Adding an entitlement adds** to the existing one for the same employee, type and period
  (`no_of_days + entitlement`). To *set* a value, find the entitlement and `PUT` it.
- **A `PUT` cannot go below what is already used.** Check `GET .../leave-entitlements/{id}/validation/entitlements?entitlement=`.
- **Booking past dates gives status Taken**, future dates Scheduled. The leave is linked to the
  entitlement(s) of the period that contains each date, so the 1 January problem goes away.
- **Booking may exceed the balance** (the admin "assign" path allows it). Check the balance first and
  split into Personal and LWP yourself, as today.
- **Booking fails** with HTTP 400 on overlapping leave, on a day longer than the work shift, and on the
  leave-policy rules (casual limits, birthday/anniversary dates, optional holidays). Log it and move
  on; don't retry.
- **Cancelling** a booked day sets it to Cancelled (status 0), not Rejected (−1), and gives the balance
  back to the entitlement it was linked to.
- Weekends and holidays inside a range are recorded as such and not counted.

## 4. Changes per job

| Job | Today | Change |
|---|---|---|
| `monthly_leave_entitlement` (Personal, Wellness) | `no_of_days +=` | `POST` entitlement with the month's amount. Ledger key `(job, YYYY-MM, empNumber)`. Advance-leave debt (`custom8`) is reduced only when the ledger row is new. |
| `weekly_leave_entitlement` (birthday, marriage, work anniversary) | `no_of_days +=` | `POST` entitlement. Ledger key `(job, occurrence date, empNumber)`. Credit to the period that **contains the occurrence date** (1 Jan → the previous year's period). Years of service = occurrence year − joined year. Marriage date from `emp_marriage_anniversary`. |
| `casual_leave` (quarterly) | `no_of_days + 2` | `POST` entitlement 2. Ledger key `(job, YYYY-Qn, empNumber)`. |
| `annual_leave_entitlement`: carry-over | `INSERT` | `POST` entitlement in the new period with the remaining balance (from the balance API, not `days_used`). Work anniversary leave only while its milestone year runs (already on branch `fix/optional-leave-anniversary-column`). |
| `annual_leave_entitlement`: Optional 2 days | `no_of_days += 2` | Find the period's entitlement; `PUT` 2 if it exists, else `POST` 2. |
| `annual_leave_entitlement`: LWP 300 | sets `no_of_days`, **resets `days_used = 0`** | Same set-to-300 pattern. Never touch used days. |
| `attendance_deduction` (`process_leaves`) | `INSERT` leave, `days_used +=` | Balance API → book Personal for what the balance covers, LWP for the rest. Ledger key `(job, date, empNumber, rule)`; store the returned leave ids. |
| `timesheet_leave` (`process-redmine-leaves`) | `INSERT` 0.25 day, `days_used +=` | Book `specify_time` quarter days. Ledger key `(job, date, empNumber)`. |
| `birthday_leave_apply` / `anniversary_leave_apply` | `INSERT` leave, `days_used +=` | Book on the day (the date rules accept it). |
| `leave-reversal` | sets status −1, `days_used −=` | `PUT /leaves/{leaveId}` CANCEL for each leave id in the ledger row. |
| `leave_encashment` | lowers `no_of_days` | `PUT` entitlement to `used` (balance API gives it). Ledger key `(job, empNumber, termination date)`. |
| `advance_leave` | reads `days_used` of type 12 | Read the balance API. Only employees with an advance entitlement. |
| `leave_approval_email`: auto-approve | `UPDATE ohrm_leave SET status` | `PUT` APPROVE per request: adds action history and applies OrangeHRM's checks. |
| Reports, emails, Teams bot balance | `no_of_days − days_used` | Balance API, or the read-only query in §6. |

## 5. Run once only: the ledger

The API has no idempotency key, so a retried `POST` books twice. Every job that changes data keeps a
ledger in the hr-automation database:

```sql
CREATE TABLE leave_job_ledger (
  id INTEGER PRIMARY KEY,
  job VARCHAR(64) NOT NULL,
  run_key VARCHAR(64) NOT NULL,        -- e.g. '2026-12', '2026-Q4', occurrence or leave date
  emp_number INT NOT NULL,
  detail VARCHAR(64) NOT NULL DEFAULT '',  -- rule name etc., when one key can hold several actions
  state VARCHAR(16) NOT NULL,          -- pending | done | failed
  ohrm_ids TEXT,                       -- entitlement id or leave ids returned by OrangeHRM
  message TEXT,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE (job, run_key, emp_number, detail)
);
```

Per action:

1. Insert the row as `pending`. If it already exists as `done`, skip.
2. If it exists as `pending` (an earlier run died mid-call), **check OrangeHRM first** (list the
   entitlements or leave requests and look for this credit or booking). Mark it `done` if found;
   otherwise make the call.
3. Make the call; store the returned ids; mark `done`, or `failed` with the error message.

So a cron retry, a manual re-run or two overlapping runs never double-credit or double-deduct.
Add a `--dry-run` to every job that prints the planned calls without making them.

Other rules:

- Leave-type ids and excluded employment statuses go in one config module, not in each query.
- Periods come from the leave-period API (2 Jan to 1 Jan), never `YEAR(...)`.
- Run calls one at a time. Timeout 30 s. Retry only network errors on `GET`. For a failed `POST`/`PUT`,
  use step 2 above, never a blind retry.
- Put the job name and the reason in each booking's `comment`, so HR can see why leave was deducted.

## 6. Reading balances

Preferred: the balance API. For bulk reports, a read-only query is allowed if it uses OrangeHRM's
formula (linked active leave, not `days_used`):

```sql
SELECT e.id, e.emp_number, e.leave_type_id, e.no_of_days,
       COALESCE(SUM(CASE WHEN l.status IN (1, 2, 3) THEN lle.length_days END), 0) AS used,
       e.no_of_days - COALESCE(SUM(CASE WHEN l.status IN (1, 2, 3) THEN lle.length_days END), 0) AS balance
FROM ohrm_leave_entitlement e
LEFT JOIN ohrm_leave_leave_entitlement lle ON lle.entitlement_id = e.id
LEFT JOIN ohrm_leave l ON l.id = lle.leave_id
WHERE e.deleted = 0 AND :date BETWEEN e.from_date AND e.to_date
GROUP BY e.id;
```

Status 1 = pending, 2 = scheduled, 3 = taken (all count as used).

## 7. Rollout

1. **Test environment:** OrangeHRM team provides a copy of production with the API client set up.
   Run each job twice with the same inputs and confirm the second run changes nothing.
2. **Deploy jobs** one group at a time: credits first (simple), then deductions and reversals, then
   approvals and reports. Old SQL paths are removed, not left behind a flag.
3. **One-off repair (OrangeHRM team, after deductions and reversals are on the API):** link existing
   bot-inserted leave to its entitlement, recompute `days_used` from links, delete stale links. HR
   reviews the list before it is applied.
4. **Check (OrangeHRM team, daily for two weeks):** for every current entitlement, `days_used` equals
   linked active leave, and no active leave of an entitled type lacks a link. Both should return 0 rows.

## 8. Acceptance criteria

- No `INSERT`/`UPDATE`/`DELETE` on OrangeHRM leave tables remains in hr-automation (grep in review).
- Every changing job has a ledger, a `--dry-run`, and a test that runs it twice and asserts one API
  write per key.
- 1 January occurrences and leave dates land in the period that contains them (tests on 31 Dec,
  1 Jan, 2 Jan).
- The Teams bot balance equals the OrangeHRM screen balance for a sample of 20 employees.
- After the repair, the check in §7 step 4 returns 0 rows.

## 9. Questions for the OrangeHRM team

Raise these before building, not after:

- Work-shift length per employee, if it isn't 8 hours, for quarter days.
- Any new endpoint you need that §3 doesn't cover. We add it in OrangeHRM rather than you writing SQL.
- Later, moving the credit jobs into OrangeHRM's own scheduler is still possible, but it's not needed
  for this fix.
