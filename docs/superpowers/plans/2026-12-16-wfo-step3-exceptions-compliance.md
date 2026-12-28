# WFO Step 3: Exceptions, Compliance Report, CSV, Emails, History Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Employees apply for exceptions on expected office days, with an optional attachment. WFO HR decides them, and the decisions feed the evaluation. HR and viewers get a compliance report with drill-down and CSV exports. Emails go out on submit, decision and make-up deadline. Every record shows its change history.

**Architecture:**
- **Exceptions:** stored in `ohrm_wfo_exception`. `ExceptionService` owns the rules and the status machine. Every write runs under `WfoEmployeeLock` and evaluates after commit (step 2a's `EvaluateAfterWriteTrait`).
- **Engine:** gets exceptions through `EmployeeInputs`.
- **Attachments:** `ohrm_wfo_attachment`, like claim attachments, served by a file controller that logs each access.
- **Compliance report:** reads the stored day and period results.
- **CSV:** a shared `CsvWriter`.
- **Emails:** use OrangeHRM's email queue with a `WfoMailProcessor`.

**Tech Stack:** PHP 8.2, Doctrine/DBAL, Vue 3 + oxd, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-12-wfo-technical-spec.md`:
- §4.3: `ohrm_wfo_exception`, `ohrm_wfo_attachment`, `ohrm_wfo_attachment_access`
- §4.4: `ohrm_wfo_reminder`, `ohrm_wfo_history`
- §5.2: steps 4, 6 and 7, the exception parts
- §5.4: self-decision rule
- §6: `/my/exceptions`, `/exceptions`, attachments, `/reports/compliance`, `/history`, file routes, CSV rules
- §7: pages
- §10: email

Requirements: FR-7.1–7.11, FR-9.1–9.6, FR-10.1–10.3 and 10.5, FR-11.1, scenarios S3, S4, S5, S16, S16a, S20 and S23.

**Branch:** `feat/wfo-evaluation`, continuing after step 2b Tasks 1, 3 and 5. The test server runs this branch. Step 2b Tasks 2, 4 and 6 (daily CSV, daily report page, 2b docs) are resumed after this plan. Task 4 here builds `CsvWriter` and the daily CSV route, so 2b Task 2 becomes a no-op.

## Global Constraints

- GPL header, `Fork patch (WFO)`, `php-cs-fix`, and Asia/Kolkata dates through `WfoClock` apply, as in earlier steps. Run one test suite at a time against the shared test DB.
- Lang values must be unique across all installer lang yaml files, because `LangStringHelper` matches by value across groups.
- `/my/*`:
  - looks records up by `(id, authUser.empNumber)` and returns 404 on a mismatch (T-R26);
  - returns 403 for users with no employee (T-R48);
  - refuses Exempt employees with 403 for applying.
- Self-decision is refused with 403 (T-R25). HR can't decide, raise on behalf of, or cancel an approved exception on their own record.
- Files go one per request, as base64 JSON (`RequestParams::getAttachmentOrNull`, `Rules::BASE_64_ATTACHMENT`), like `ClaimAttachmentAPI`. Max size is `wfo.attachment_max_mb` (setting). Allowed types are PDF, PNG and JPEG, decided by finfo and not by the client's MIME type. At most 5 files per exception.
- The file route `/wfo/attachments/{id}`:
  - is readable by the owner, WfoHr and WfoViewer;
  - sends `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff` and `Content-Security-Policy: sandbox`;
  - always sends PDFs as `attachment`, and PNG/JPEG `inline` only on view;
  - writes one `ohrm_wfo_attachment_access` row in the same transaction.
- CSV (T-R28): UTF-8 BOM, every cell quoted, and a cell starting with `=` `+` `-` `@`, TAB or CR is prefixed with `'`.
- Mail does nothing when email isn't configured.

## Decisions (rulings, binding)

1. **Statuses:** `PENDING`, `APPROVED_MAKEUP`, `APPROVED_WAIVED`, `REJECTED`, `CANCELLED`. One active (`PENDING` or `APPROVED_*`) exception per employee and date.
   - The employee can cancel only while it is `PENDING`.
   - HR can cancel `APPROVED_*`, which needs a reason (FR-7.8).
   - Rejecting needs a comment. Approving takes an optional comment.
2. **Applying (FR-7.1–7.3, 7.11):**
   - The date must be an expected day: scheduled under a FIXED version. BLOCK days come in step 4.
   - The date must be no more than `wfo.exception_backdate_days` days in the past. Any future date is allowed.
   - Reason text is required, up to 1,000 characters. Category is `PERSONAL`, `ILLNESS`, `OFFICIAL` or `OTHER`.
   - An optional make-up date:
     - must be a work day after the date, or before it if `allow_makeup_before` is on;
     - must not be an expected day, a full holiday or a full-day leave day;
     - must fall inside the miss's make-up window;
     - must not be named by another active exception (S23).
3. **HR:**
   - Approves as make-up or waived, and may change the make-up date under the same validation (FR-7.6).
   - Rejects, or cancels an approved exception.
   - Raises an exception on behalf of an employee, with the same validation and `raised_by_hr = 1` (FR-7.7). A raised exception starts as `PENDING`, and HR may approve it in the same request.
4. **Engine (§5.2):**
   - `APPROVED_WAIVED` → `EXCUSED`/`WAIVED`. It comes after full-day leave in the excuse order, and home town is still to come.
   - `APPROVED_MAKEUP` → the day stays a miss with `flag_no_approval = false`. Its named date is reserved: a presence on that date goes to this miss first (S16).
   - `allow_makeup_before` applies only to misses with an approved exception.
   - A cancelled approved exception turns the day back into a plain miss with the flag set. The window still runs from the missed day (S20).
   - If a named date becomes a holiday or leave day, the miss falls back to any make-up day in its window (FR-7.9).
   - `PENDING` exceptions change nothing.
   - `makeup_named` marks the named date's EXTRA row.
5. **Emails (FR-10.1–10.3, 10.5):**
   - `wfo.exception.submitted` goes to WFO HR: the HR rules expanded to employees with a work email, de-duplicated, excluding the person who acted.
   - `wfo.exception.decided` goes to the employee on approve, reject or cancel.
   - `wfo.makeup.reminder` goes to the employee once per miss (`ohrm_wfo_reminder` unique), when a final `MISSED_OPEN` miss has 3 or fewer days left before `window_end`. It is sent by the nightly command, which also flushes the email queue itself (FR-10.5).
   - Home-town, block-plan and roles emails come in later steps.
6. **Compliance report (FR-9.1–9.6):**
   - One row per employee for a date range, built from stored day rows (FIXED): policy, required (expected − excused), attended (`ATTENDED` + `ATTENDED_MANUAL`), excused, made up, open (`MISSED_OPEN` + `NOT_YET` excluded), violations, missed without approval (`flag_no_approval` on misses), and compliance % = min(100, (attended + made up) ÷ required), or "–" when required is 0.
   - Filters: location, sub-unit (with children), job title (snapshots as on the day), policy, employee, include past employees, and only with violations. Employment status is dropped: the user removed it from rules, and the report follows.
   - Drill-down gives the employee's day rows for the range with corrections and exceptions.
   - Ruling 6 (step 2b) does not apply here; the live overlay is not used, because stored results only.
7. **History panel (FR-11.1):** `GET /history?entity&entityId` returns history rows, newest first, with the user's name.
   - WfoHr and WfoViewer see any entity.
   - ESS sees its own exception rows only.
   - The panel is shown on the Requests page exception detail and on the employee WFO tab.
8. **Pages (§7):**
   - WFO › Apply for Exception (ESS, not Exempt).
   - My WFO gains a "My applications" list with cancel.
   - WFO › Requests: exceptions tab only in this step; tabs for home town and block plans come later. It has a detail drawer with attachments and history.
   - WFO › Compliance Report, with CSV buttons.
   - Menu entries are seeded through SchemaUpdate.

## Review Focus

1. **An employee applies for someone else's exception id** through `/my/exceptions/{id}` cancel or attachments → 404 (Task 3 test).
2. **A make-up date named by two exceptions** → the second is refused (S23); Task 1 test.
3. **Approving a make-up exception, then the employee is present on the named date while an older unapproved miss exists** → the named date goes to the approved miss (S16); Task 2 test.
4. **An uploaded file that claims `image/png` but is a PHP or HTML file** → refused by finfo; Task 3 test.
5. **CSV with a name starting `=cmd`** → exported as `'=cmd`; Task 4 test.

---

### Task 1: Exceptions — tables, entity, ExceptionService

**Files:**
- `installer/Migration/Fork/Wfo/SchemaUpdate.php`: tables `ohrm_wfo_exception`, `ohrm_wfo_attachment`, `ohrm_wfo_attachment_access`, `ohrm_wfo_reminder`, idempotent.
- Entities `WfoException`, `WfoAttachment`, `WfoAttachmentAccess`, `WfoReminder`.
- `Service/ExceptionService.php`, `Dao/WfoExceptionDao.php`.
- GDPR purge and access entries for the new tables.
- Rollback rows in `docs/fork-wfo.md`.
- Tests.

**Interfaces — Produces:**
- `ExceptionService::apply(int $empNumber, array $data, bool $byHr): WfoException`
- `decide(int $id, string $decision /* APPROVED_MAKEUP|APPROVED_WAIVED|REJECTED */, ?string $comment, ?DateTimeInterface $makeupDate): WfoException`
- `cancel(int $id, ?string $reason, bool $byHr): WfoException`
- `getMakeupWindowEnd(int $empNumber, DateTimeInterface $date): ?DateTimeInterface`: from the stored day row, or a fresh engine evaluation for future dates.

History is entity `exception`. Each write evaluates after commit.

- [ ] Tests covering:
  - every validation in ruling 2 (each refusal with its message);
  - one active per date;
  - status transitions, and refusal of invalid ones;
  - self-decision 403;
  - Exempt refused;
  - Review Focus 2;
  - history written.
- [ ] RED → implement → GREEN (Wfo suite). Commit `feat(wfo): exceptions and their rules`.

### Task 2: Engine uses exceptions

**Files:** `Evaluation/EmployeeInputs.php` (`exceptions` input `date => {status, makeupDate}`), `Dao/WfoInputDao.php` + `WfoInputLoader.php` (bulk load), `Evaluation/WfoEngine.php`, `MakeUpMatcher.php`, and the engine tests.

- [ ] Tests (builder, January 2027 scenarios):
  - S3: an exception approved as make-up with Fri 8 named, present Fri 8 → `MADE_UP`, no flag.
  - S4: approved make-up, never made up → `VIOLATION` when final.
  - S5: waived → `EXCUSED`/`WAIVED`.
  - S16: Review Focus 3.
  - S20: cancelled approval → plain miss with the flag, window unchanged.
  - FR-7.9: the named date becomes a holiday → the miss falls back.
  - `allow_makeup_before` on, with an approved exception naming an earlier date → matched. With the setting off, or with no approval → not matched.
  - The invariant test still passes.
- [ ] RED → implement → GREEN. Commit `feat(wfo): evaluation follows exception decisions`.

### Task 3: Exception and attachment APIs, file route

**Files:** `Api/WfoMyExceptionAPI.php`, `Api/WfoExceptionAPI.php`, `Api/WfoExceptionAttachmentAPI.php` (`/my/exceptions/{id}/attachments` and an HR variant for on-behalf), `Controller/File/WfoAttachmentController.php`, the models, `routes.yaml`, data groups in `permission/api.yaml` (`apiv2_wfo_my_exceptions` ESS; `apiv2_wfo_exceptions` WfoHr CRUD, WfoViewer read; attachment groups), and tests.

- [ ] Tests:
  - owner 404 (Review Focus 1);
  - user without an employee → 403;
  - viewer GET-only;
  - finfo type check (Review Focus 4);
  - size limit;
  - the 6th file refused;
  - delete allowed only while pending;
  - file route headers, and the access row written;
  - ESS can't read another employee's file (404).
- [ ] RED → implement → GREEN. Commit `feat(wfo): exception and attachment APIs`.

### Task 4: Compliance report, drill-down, CsvWriter and CSV exports

**Files:** `Service/ComplianceReportService.php`, `Dao/WfoComplianceDao.php`, `Api/WfoComplianceReportAPI.php`, `Api/WfoComplianceDaysAPI.php`, `Service/CsvWriter.php`, `Controller/File/WfoCsvExportController.php` (`/wfo/export/daily.csv`, `/wfo/export/compliance.csv`, `/wfo/export/compliance-days.csv`; daily reuses step 2b's `ReportService::getDailyRows`), `routes.yaml`, data groups (WfoHr, WfoViewer read), and tests.

- [ ] Tests:
  - counting rules per ruling 6, with fixtures for each status;
  - "–" when required is 0;
  - filters by snapshot;
  - only-with-violations;
  - past employees included or excluded;
  - drill-down rows with corrections and exceptions;
  - CSV BOM, quoting and Review Focus 5;
  - ESS gets 403 on the report and on the CSV routes.
- [ ] RED → implement → GREEN. Commit `feat(wfo): compliance report and CSV exports`.

### Task 5: Emails and make-up reminders

**Files:** `Mail/WfoMailProcessor.php`, `installer/Migration/Fork/Wfo/mail/en_US/*` (subject and body per email), SchemaUpdate seeding (`ohrm_email`, `ohrm_email_template`, `ohrm_email_processor`), `Service/WfoReminderService.php`, `Command/WfoEvaluateCommand.php` (reminders after evaluation, then send the queue), ExceptionService hooks, and tests.

- [ ] Tests:
  - submitted → HR recipients (expansion, dedupe, acting user excluded, no work email skipped);
  - decided → the employee;
  - reminder sent once, at ≤ 3 days left, final misses only, not when made up;
  - no mail configured → nothing queued, no error;
  - the nightly command sends the queue.
- [ ] RED → implement → GREEN. Commit `feat(wfo): exception emails and make-up reminders`.

### Task 6: History API

**Files:** `Api/WfoHistoryAPI.php`, model, route, data group (WfoHr and WfoViewer read; ESS read limited in the service to its own exception rows), and tests.

- [ ] Tests:
  - HR reads any entity;
  - ESS reads its own exception history, and gets 404 for another's;
  - the user name is resolved;
  - newest first.
- [ ] RED → implement → GREEN. Commit `feat(wfo): history API`.

### Task 7: Employee pages — Apply for Exception, My applications

**Files:** `pages/ApplyException.vue`, `Controller/ApplyExceptionController.php`, `MyWfo.vue` (My applications list with status, attachments, cancel while pending), `index.ts`, routes, screen, menu item "Apply for Exception" under WFO (ESS), lang strings, and Jest specs.

- [ ] Jest:
  - the date picker offers expected days;
  - make-up date validation messages from the API are shown;
  - the category and reason (1,000-character) fields;
  - attachments upload one by one after the exception is created;
  - cancel only on pending;
  - an Exempt employee sees the "not available" text.
- [ ] RED → implement → eslint → `yarn build`. Commits `feat(wfo): apply for exception and my applications` + build.

### Task 8: HR pages — Requests (exceptions tab) and Compliance Report

**Files:** `pages/Requests.vue` (exceptions tab; list with filters type/status/date/location, pending first; detail drawer with attachments link, history panel, decide/cancel/raise on behalf), `pages/ComplianceReport.vue` (filters, table, drill-down drawer, CSV buttons), the controllers, `index.ts`, routes, screens, menu items, lang strings, and Jest specs.

- [ ] Jest:
  - pending listed first;
  - decide with make-up date change;
  - reject requires a comment;
  - viewers see no action buttons;
  - compliance % shows "–" when required is 0;
  - CSV links carry the filters;
  - drill-down loads the days.
- [ ] RED → implement → eslint → `yarn build`. Commits `feat(wfo): requests and compliance report pages` + build.

### Task 9: Docs

- [ ] `docs/fork-wfo.md` gets: exceptions, attachments, compliance report, CSV, emails and reminders, history, new tables, data groups, screens, menu, rollback, and the deploy notes (`post_max_size` ≥ 8M, nginx `client_max_body_size` ≥ 8m, email configured). Commit `docs(wfo): step 3`.
