# Fork patch: webhooks

Not part of upstream OrangeHRM. OrangeHRM calls an HTTP endpoint you configure when something happens.
The first events are leave events. Others can be added (see "Adding an event").

## What an admin configures

Admin > Configuration > **Webhooks** (Admin role only).

| Field | Notes |
|---|---|
| Name | Unique, up to 100 characters |
| URL | `http` or `https`; the host must be in the allowlist. No user name or password in the URL |
| Secret header name | Header that carries the secret, default `X-Webhook-Secret`. Letters, digits and hyphens. Cannot be a standard header or start with `X-OrangeHRM-` |
| Secret | 16 to 255 printable characters. "Generate" makes a random 64-character one. Write-only: it is never shown again. Leave it empty when editing to keep the current one |
| Events | One or more of the events below |
| Enabled | A disabled webhook gets no new events; queued ones fail with "Webhook is disabled" |

"Send Test" (edit page) sends a `webhook.test` event at once and shows the result. The list page has a
delivery log per webhook (last 30 days), with "Resend" for finished deliveries.

## Allowlist

Webhooks can only call hosts in the allowlist. Admins edit it at the top of the Webhooks page (one
entry per line; up to 100). It can also be changed on the server:

```bash
php bin/console orangehrm:webhooks:allowlist                       # list
php bin/console orangehrm:webhooks:allowlist add hooks.example.com 10.20.0.0/16
php bin/console orangehrm:webhooks:allowlist remove 10.20.0.0/16
```

Because admins can edit both the allowlist and the URLs, the allowlist limits mistakes rather than a
stolen admin session: anyone with the Admin role can make OrangeHRM send requests to any host they
add. Keep the Admin role to few people, and avoid broad ranges (such as `0.0.0.0/0` or your whole
internal network).

An entry is a host name (exact match, no wildcards), an IP address, or a CIDR range (IPv4 or IPv6).

- URL with an IP address: allowed when the address is in a listed IP or range.
- URL with a host name: allowed when the name is listed, or when every address it resolves to is in a
  listed IP or range. In the second case the request goes to the checked address, so DNS cannot be
  switched between the check and the request.
- Empty list: nothing is called.

The URL is checked when the webhook is saved and again at every send.

## Events

| Event | When | Leave days in `data.leaveRequest.leaves` |
|---|---|---|
| `leave.applied` | An employee applies | All days of the request |
| `leave.assigned` | An admin or supervisor assigns | All days of the request |
| `leave.approved` | Approved (whole request or some days) | Only the days that changed |
| `leave.rejected` | Rejected | Only the days that changed |
| `leave.cancelled` | Cancelled | Only the days that changed |
| `webhook.test` | "Send Test" | n/a: `data` is `{"message": "Test event from OrangeHRM", "webhook": {"id": 1, "name": "..."}}` |

Events are queued after the leave change is saved. A webhook problem never blocks or undoes a leave
action.

One event is about one leave request. A bulk action (for example approving several requests from the
leave list) sends one event per request. Each enabled webhook subscribed to the event gets its own
delivery with its own event `id`. That `id` never changes for the delivery: automatic retries and a
manual "Resend" send the same `id` and the same body (only `X-OrangeHRM-Timestamp` and the signature
are new).

Sending is not instant. Events are queued with the leave action and sent by
`orangehrm:webhooks:deliver`, which the scheduler runs once a minute, up to 100 deliveries per run.
Expect a delay of up to about a minute, longer after a burst of more than 100 events.

Only the five leave events above send anything. These changes send no event:

- A leave day moving from `SCHEDULED` to `TAKEN` once its date has passed (OrangeHRM updates these in
  bulk, without an event).
- Leave requests or days removed (for example when an employee is purged).
- Changes written to the database directly, not through OrangeHRM (scripts, other systems).
- Comments on a leave request.

A receiver that must stay exactly in step should also re-read the state from the OrangeHRM API from
time to time.

## Request

`POST <url>` with a JSON body:

```json
{
  "id": "8cb574b4-2306-4147-8821-38f108a318d4",
  "type": "leave.assigned",
  "createdAt": "2026-12-03T06:14:59Z",
  "data": {
    "leaveRequest": {
      "id": 1,
      "employee": {"empNumber": 1, "employeeId": "0001", "firstName": "Asha", "lastName": "Rao"},
      "leaveType": {"id": 1, "name": "Casual"},
      "dateApplied": "2026-12-03",
      "fromDate": "2026-12-14",
      "toDate": "2026-12-15",
      "lengthDays": 2,
      "leaves": [
        {"id": 1, "date": "2026-12-14", "lengthDays": 1, "status": "SCHEDULED"},
        {"id": 2, "date": "2026-12-15", "lengthDays": 1, "status": "SCHEDULED"}
      ]
    },
    "actor": {"userId": 1, "userName": "admin", "empNumber": 1}
  }
}
```

No email addresses or leave comments are sent. Times are UTC.

`leaves` has one entry per calendar day of the request, weekends and holidays included. `status` is the
OrangeHRM leave status name:

| `status` | Meaning |
|---|---|
| `PENDING APPROVAL` | Applied, waiting for a decision |
| `SCHEDULED` | Approved (or assigned), not yet taken |
| `TAKEN` | Approved and the day has passed |
| `REJECTED` | Rejected |
| `CANCELLED` | Cancelled |
| `WEEKEND` | Non-working day inside the range; `lengthDays` is 0 |
| `HOLIDAY` | Holiday inside the range; `lengthDays` is 0 |

`fromDate`, `toDate` and `lengthDays` are worked out from the days in this event's `leaves`
(`lengthDays` is their sum, so weekends and holidays add 0). For `leave.applied` and `leave.assigned`
that is the whole request. For `leave.approved`, `leave.rejected` and `leave.cancelled` it is only the
days that changed: approving one day of a three-day request gives that one day, with `fromDate` =
`toDate` = that day. Read the request from the OrangeHRM API if you need its full range or the current
status of the other days.

`actor` is the user who did the action. `actor.empNumber` is `null` when that user is not linked to an
employee (for example the default admin).

`createdAt` is when the event fired (the leave action, UTC, to the second). It is fixed when the event is queued
and stays the same on every retry, so a late delivery still carries the real time of the action: for
`leave.applied` the moment the leave was applied, for approve, reject and cancel the moment of the decision.

`dateApplied` is the day the leave was applied or assigned (server date, UTC). Fork patch: upstream stores the leave's
from date in `ohrm_leave_request.date_applied`; requests saved before this patch still hold the from date. The
from and to dates are not stored on the request; they are the first and last day in `leaves`.

Because `dateApplied` is a UTC date with no time, it can be a day off from the local date: a leave
applied between 00:00 and 05:30 IST has the previous day as `dateApplied`. For anything time-based (for
example "N hours after the leave was applied") use `createdAt`, which is an exact time, and convert it
to your time zone.

Headers:

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `User-Agent` | `OrangeHRM-Webhook/1.0` |
| `X-OrangeHRM-Event` | Event type |
| `X-OrangeHRM-Delivery` | Event id (same as body `id`; the same on every retry and on "Resend") |
| `X-OrangeHRM-Timestamp` | Unix seconds when this attempt was sent |
| `X-OrangeHRM-Signature` | `sha256=` + hex HMAC-SHA256 of `<timestamp>.<raw body>` with the secret |
| *Secret header* | The secret |

Redirects are not followed. Connect timeout 5 s, total 10 s. Any 2xx response is a success.

## Receiver checklist

1. Check the secret header, or better the signature (proves the body was not changed):

   ```python
   import hmac, hashlib, time

   def verify(secret: str, headers, raw_body: bytes) -> bool:
       ts = headers["X-OrangeHRM-Timestamp"]
       if abs(time.time() - int(ts)) > 300:          # reject old requests (replay)
           return False
       expected = "sha256=" + hmac.new(secret.encode(), f"{ts}.".encode() + raw_body,
                                       hashlib.sha256).hexdigest()
       return hmac.compare_digest(expected, headers["X-OrangeHRM-Signature"])
   ```

   The 5-minute window compares the sender's clock with the receiver's, so both servers must keep
   accurate time (NTP). A clock that drifts by more than the window makes every delivery fail the check.

2. Deduplicate on the event `id`: an event can arrive more than once (retry after a timeout). A manual
   "Resend" also uses the same `id`, so a receiver that already processed it will skip it; if a resend
   must be processed again, the receiver has to allow that (for example dedupe only for a limited time).
3. Do not rely on order: retries can deliver an older event after a newer one. Use the leave statuses in
   the payload, or read the current state from the OrangeHRM API.
4. Answer quickly (2xx), do slow work afterwards.
5. Use HTTPS. With `http` the secret is readable on the network.

## Retries

A failed attempt (network error, timeout, non-2xx, host not allowed) is retried after 1, 5, 15, 60, 240
and 720 minutes: 7 attempts over about 17 hours, then the delivery is marked failed. "Resend" starts
over (same event `id` and body). Finished deliveries older than 30 days are deleted.

Sending is done by `orangehrm:webhooks:deliver`, run every minute by the OrangeHRM scheduler
(`orangehrm:run-schedule`, which must be in cron). Up to 100 deliveries per run.

## Secret storage

The secret is encrypted in the database when OrangeHRM encryption is enabled (key file present,
`lib/confs/cryptokeys/key.ohrm`), otherwise stored as is. If encryption is enabled after webhooks
exist, re-enter their secrets.

## Deploying

1. Deploy the code (includes `web/dist`).
2. `php bin/console orangehrm:webhooks:schema` (tables, setting, screens, menu, permissions, texts;
   safe to re-run).
   - Texts: the webhook labels must not repeat any other lang string's value. The installer finds a row
     by its value, so an equal value takes the other row over. Five did (Generate, Failed, Event, Events,
     Send Test), which left `general.generate`, `general.failed`, `claim.event`, `claim.events` and
     `admin.send_test` missing. The webhook labels now have their own values, and this step gives the
     taken rows back to their core ids (`SchemaUpdate::giveBackTakenLangStrings`). `ForkLangStringTest`
     fails if any fork value repeats another lang string's value.
3. `php bin/console orm:generate-proxies` and `php bin/console cache:clear` (new entities: without
   proxies the delivery job fails with "Failed opening required ... __CG__OrangeHRMEntityWebhook.php").
4. Add the receiver's host to the allowlist (Webhooks page or `orangehrm:webhooks:allowlist add <host>`).
5. Check `orangehrm:run-schedule` is in cron (every minute).

No new Composer packages (Guzzle is already present).

## Adding an event

1. Add a constant and label to `OrangeHRM\Admin\Webhook\WebhookEvents::SUBSCRIBABLE`.
2. In the plugin that owns the action, subscribe to its OrangeHRM event (or dispatch one) and call
   `$this->getWebhookService()->queue(WebhookEvents::X, $data)` (`WebhookServiceTrait`). Keep `$data`
   thin (ids, dates, names), and wrap it in try/catch like `LeaveWebhookSubscriber`.
3. Document the payload here.

## Code

- `src/plugins/orangehrmAdminPlugin/Webhook/` - `WebhookEvents`, `HostAllowlist`, `WebhookSender`
- `src/plugins/orangehrmAdminPlugin/Service/WebhookService.php` - queue, deliver, retry, purge, secret
- `src/plugins/orangehrmAdminPlugin/Dao/WebhookDao.php`, `entity/Webhook*.php`
- `src/plugins/orangehrmAdminPlugin/Api/Webhook*API.php` - `/api/v2/admin/webhooks`, `.../{id}/test`,
  `.../{webhookId}/deliveries`, `/api/v2/admin/webhook-deliveries/{id}` (PUT resend),
  `/api/v2/admin/webhook-settings` (GET; PUT `{"allowedHosts": [...]}`)
- `src/plugins/orangehrmAdminPlugin/Command/` - deliver, allowlist, schema
- `src/plugins/orangehrmLeavePlugin/Subscriber/LeaveWebhookSubscriber.php`
- `src/client/src/orangehrmAdminPlugin/pages/webhook/`
- `installer/Migration/Fork/Webhooks/` (5.9.1 entry in `AppSetupUtility`)
