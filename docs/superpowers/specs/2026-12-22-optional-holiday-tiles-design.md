# Optional Holiday tiles on Apply / Assign Leave

Date: 2026-12-22. Status: approved by product owner (mockup: https://claude.ai/artifact/XNekYN3SpHk6N8E2aRyXUS).

## Problem

Optional Holiday leave may only be taken on a declared optional holiday (rule O2, enforced by
`LeavePolicyService::validateOptionalLeave`). The Apply and Assign Leave forms still show free From/To
date pickers and duration options, so employees guess dates and get refused.

## Behaviour

When the selected leave type is the Optional Holiday type (config `leave.policy.optional_leave_type_id`):

1. From Date, To Date, Partial Days and Duration inputs are hidden. A text line says
   "Full Day (optional holidays are full day only)".
2. A **Leave Period** dropdown (existing `LeavePeriodDropdown`) appears, defaulting to the current period.
3. A grid of **tiles** shows every optional holiday that applies to the employee in that period
   (org-wide + the employee's location; other locations are not shown). Grid: `repeat(auto-fill,
   minmax(190px, 1fr))`, sized for up to 15 tiles. Ordered by date.
4. Each tile shows weekday, date (`d MMM`), holiday name and a status note. Statuses:
   | status | look | note | pickable |
   |---|---|---|---|
   | available | white, grey border | Available | yes |
   | selected (client only) | light orange fill, orange 2px border, check icon | Selected | yes (click again to clear) |
   | pending | blue | Pending Approval | no |
   | scheduled | green | Scheduled | no |
   | taken | green | Taken | no |
   | past (date < today, no own leave) | grey | Past | no |
   | blocked (Apply only: available but balance ≤ 0) | white, dashed border | No balance left | no |
   A holiday whose own leave was rejected or cancelled is `available`/`past` again.
   Colours must also differ in lightness (colour-blind safe); text contrast ≥ 4.5:1.
5. Legend above the grid. Selecting a tile sets `fromDate = toDate = holiday date` and duration full day;
   the normal submit path (`serializeBody`, overlap check, `POST`) is unchanged.
6. **Apply**: when balance for the period ≤ 0 and at least one holiday exists, a warning banner:
   "You have used all your optional holidays for this leave period. To pick a different day, cancel a
   pending one from My Leave." Future available tiles become `blocked`. Submit disabled with no selection.
7. **Assign**: same tiles for the chosen employee; no `blocked` state and no banner (admins may exceed
   balance through the existing insufficient-balance confirmation). No free-date escape: the server
   refuses non-holiday dates anyway.
8. No holidays in the period: empty box "No optional holidays declared for this leave period yet."
9. All other leave types: form unchanged.

## API

`GET /api/v2/leave/optional-holiday-picks?empNumber=&fromDate=&toDate=`
- `empNumber` optional, defaults to the logged-in employee. Another employee requires
  `UserRoleManager::isEntityAccessible(Employee::class, empNumber)`; otherwise 403 (`ForbiddenException`).
- `fromDate`, `toDate` required (Y-m-d), `toDate >= fromDate`.
- Response `data`: `[{id, date: "Y-m-d", name, status}]` with status in
  `available|past|pending|scheduled|taken`, ordered by date.
- Response `meta`: `{balance: float|null, leaveTypeId: int|null, empNumber}`; balance is the employee's
  Optional Holiday balance for `[fromDate, toDate]`; both null when the optional type is not configured.
- Data group `apiv2_leave_optional_holiday_picks`: read for Admin, ESS, Supervisor.

## Page props

`ApplyLeaveController` and `AssignLeaveController` pass `optional-leave-type-id` (int|null) from config.
The frontend never hard-codes leave type ids. Future special types (birthday, anniversary) follow the same
pattern: a prop naming the type id, and a component that replaces the date inputs.

## Out of scope

Birthday/anniversary pickers; changing server-side rules; holiday admin screens.
