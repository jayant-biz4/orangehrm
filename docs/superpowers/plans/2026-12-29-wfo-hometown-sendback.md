# WFO Home-Town: Send Back, PM/DM Comments, Manager Emails Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** WFO HR can send a pending home-town request back for more information (full notes thread, applicant edits and resubmits); HR records free-text PM/DM comments; supervisors and the employee's DM get emails on application and final decisions; HR gets mail on resubmit and on employee cancel.

**Architecture:** Extends the existing home-town feature on branch `feat/wfo-hometown`: new status `INFO_REQUESTED`, new column `manager_comments`, new table `ohrm_wfo_hometown_note`; `HometownService` gains `sendBack` and `resubmit`; `WfoMailProcessor` gains a `managers` recipient role resolved by a new `HometownManagerResolver`; Vue `HometownDetail` / `MyHometownRequests` / `HometownApply` extended.

**Tech Stack:** PHP 8.2, Doctrine ORM 2, OrangeHRM REST v2, Vue 3 (oxd), PHPUnit 9, Jest.

**Spec:** `docs/superpowers/specs/2026-12-28-wfo-hometown-design.md`, section "Addendum 2026-12-29" (binding); the rest of that spec still holds.

## Global Constraints

- Everything from `docs/superpowers/plans/2026-12-28-wfo-hometown.md` Global Constraints still applies (GPL header + `Fork patch (WFO)` marker, php-cs-fix then revert Attendance/Time plugin files, never two PHPUnit runs at once, test commands, commit trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`, build committed separately as `build: …`).
- Status constant `STATUS_INFO_REQUESTED = 'INFO_REQUESTED'`; `ACTIVE_STATUSES = [PENDING, INFO_REQUESTED, APPROVED]`. UI label "Needs information".
- HR note on send back: required, max 1000. Applicant reply on resubmit: required, max 1000. `manager_comments`: optional, max 2000.
- Labels exactly: "PM and/or DM consulted" (picker), "Comments from PM and/or DM" (text box).
- `consulted` and `manager_comments` never appear in `/my` responses (WfoMyHometownRequestModel / ListModel).
- Notes thread is visible to everyone who can see the request, applicant included.
- Fixtures use fictional names only (repo is public).
- Lang string values unique across all groups (`LangStringHelper` matches by value).
- Fixture/test DB: after schema changes rebuild with `.superpowers/rel/run.sh "php ../bin/console orangehrm:wfo:schema && cd .. && php devTools/core/console.php i:create-test-db -p root --dump-options=--ssl=0"`.

## Review Focus

1. Resubmit with dates overlapping another active request of the same employee → 422; overlapping only itself → OK — Task 1 test `testResubmitRechecksOverlapExcludingItself`.
2. DM walk with a cycle in Report-to (A→B→A) and with two supervisors at one level, one a Viewer — terminates, returns that level's Viewer(s) only — Task 2 tests `testDmWalkIsCycleSafe`, `testDmIsNearestViewerLevel`.
3. A supervisor who is also WFO HR gets one mail on application, not two; the performer never gets mail — Task 2 test `testManagerAlsoHrGetsOnlyHrMailOnSubmit`.
4. Applicant `/my` response never carries `managerComments`/`consulted` but does carry the notes thread — Task 1 test `testMyResponseHidesManagerCommentsShowsNotes`.
5. HR approve on an `INFO_REQUESTED` request → 403; employee resubmit on `PENDING` → 403 — Task 1 test `testTransitionsGuarded`.

---

### Task 1: Backend — status, comments column, notes thread, send back / resubmit

**Files:**
- Modify: `installer/Migration/Fork/Wfo/SchemaUpdate.php` (add column `manager_comments TEXT NULL` to `ohrm_wfo_hometown_request` idempotently; create `ohrm_wfo_hometown_note`)
- Create: `src/plugins/orangehrmWfoPlugin/entity/WfoHometownNote.php`
- Modify: `entity/WfoHometownRequest.php`, `Dao/WfoHometownDao.php`, `Service/HometownService.php`, `Api/WfoHometownRequestAPI.php`, `Api/WfoMyHometownRequestAPI.php`, `Api/WfoMyHometownAttachmentAPI.php` (allow add/remove while `INFO_REQUESTED`), `Api/Model/WfoHometownRequestModel.php` (+ my model), `Api/Model/WfoHometownRequestListModel.php` if it lists statuses
- Modify: `src/plugins/orangehrmMaintenancePlugin/config/gdpr_access_employee_strategy.yml` (notes of own requests; `managerComments` NOT exported — same as consulted), purge yml only if cascade doesn't cover it
- Test: `test/Service/HometownServiceTest.php`, `test/Api/WfoHometownRequestAPITest.php`, `test/Api/WfoMyHometownRequestAPITest.php`, `test/Dao/WfoHometownDaoTest.php`, fixture `test/fixtures/WfoHometown.yaml`, `test/Migration/SchemaUpdateTest.php`

**Interfaces:**
- Produces: table `ohrm_wfo_hometown_note` (`id`, `request_id` FK → request `ON DELETE CASCADE`, `author_emp_number` FK → employee `SET NULL` nullable, `kind` varchar(16) `HR_NOTE`|`REPLY`, `note` TEXT, `created_at` datetime UTC). Entity `WfoHometownNote` with `KIND_HR_NOTE`, `KIND_REPLY`; `WfoHometownRequest::getNotes()` ordered by `created_at, id`.
- Produces: `WfoHometownRequest::getManagerComments(): ?string` / `setManagerComments(?string)`.
- Produces: `HometownService::sendBack(int $id, string $note, ?array $consulted, ?string $managerComments): WfoHometownRequest` (HR; PENDING → INFO_REQUESTED; writes HR_NOTE; history row; mail hook `queueHometownSentBack`).
- Produces: `HometownService::resubmit(int $id, array $data, string $reply): WfoHometownRequest` (own request only; INFO_REQUESTED → PENDING; `$data` = fromDate, toDate, homeTown, reason with the same validation as `apply`; overlap excludes itself; writes REPLY; history; mail hooks `queueHometownResubmitted`).
- Produces: `decide(...)` and `record(...)` accept `?string $managerComments` (stored when given); `decide` REJECT allowed from PENDING and INFO_REQUESTED, APPROVE only from PENDING; `cancel` allowed from all ACTIVE_STATUSES (employee: INFO_REQUESTED like PENDING).
- Produces: HR PUT `{action: SEND_BACK, note, consulted?, managerComments?}`; APPROVE/REJECT and POST record accept `managerComments?`. My PUT `{action: RESUBMIT, fromDate, toDate, homeTown, reason, reply}`. Status filter accepts `INFO_REQUESTED`.
- Produces: models include `notes: [{id, kind, note, createdAt, author: {empNumber, firstName, lastName, terminationId}}]` (author null when purged) on both HR and my single-resource responses; HR models include `managerComments`; my models don't.
- Mail hooks (Task 2 implements the bodies; Task 1 adds no-op-safe calls to these `WfoMailer` method names, creating stubs that return false): `queueHometownSentBack(WfoHometownRequest, ?int performer, string note)`, `queueHometownResubmitted(WfoHometownRequest, ?int performer, string reply)`, `queueHometownCancelledByEmployee(WfoHometownRequest, ?int performer)`, `queueHometownManagers(WfoHometownRequest, ?int performer, string event)` with event ∈ `SUBMITTED|RECORDED|APPROVED|REJECTED|ENDED|CANCELLED`, called after apply, record, decide, endEarly, cancel (both HR and employee).

- [ ] **Step 1:** Write failing tests: `testSendBackRequiresNoteAndPending`, `testSendBackWritesNoteAndManagerComments`, `testResubmitUpdatesFieldsAndReturnsToPending`, `testResubmitRechecksOverlapExcludingItself`, `testResubmitRequiresReply`, `testTransitionsGuarded` (approve on INFO_REQUESTED 403; resubmit on PENDING 403; HR send back on own request 403; someone else's resubmit → not found), `testEmployeeCanCancelInfoRequested`, `testInfoRequestedBlocksOverlap`, `testMyResponseHidesManagerCommentsShowsNotes`, `testHrResponseShowsManagerCommentsAndNotes`, schema test for new table/column, DAO test notes ordering.
- [ ] **Step 2:** Run `--filter 'Hometown|SchemaUpdateTest'`; expect FAIL.
- [ ] **Step 3:** Implement per Interfaces. Note text trimmed; empty after trim = missing. History snapshot includes `managerComments`.
- [ ] **Step 4:** Rebuild test DB; run full `Wfo` suite; expect PASS (baseline 989).
- [ ] **Step 5:** php-cs-fix; commit `feat(wfo): send home-town requests back for more information`.

### Task 2: Emails — send back, resubmit, employee cancel, managers

**Files:**
- Create: `src/plugins/orangehrmWfoPlugin/Service/HometownManagerResolver.php`
- Modify: `Mail/WfoMailer.php` (fill the Task 1 stubs), `Mail/WfoMailProcessor.php` (recipient role `managers`, link paths, replacements `note`, `reply`, `event`), `installer/Migration/Fork/Wfo/SchemaUpdate.php` `EMAILS`
- Create templates under `Mail/templates/en_US/`: `hometownSentBack*`, `hometownResubmitted*`, `hometownEmployeeCancelled*`, `hometownManager*` (Subject `.txt.twig` + Body `.html.twig`, style of the existing hometown ones)
- Test: `test/Service/HometownManagerResolverTest.php`, `test/Mail/WfoHometownMailTest.php` (pattern of `WfoExceptionMailTest`), `SchemaUpdateTest` email count

**Interfaces:**
- Produces: emails `wfo.hometown.sent_back` (`employee`), `wfo.hometown.resubmitted` (`hr`), `wfo.hometown.employee_cancelled` (`hr`), `wfo.hometown.manager` (`managers`). Existing `submitted`/`decided` unchanged.
- Produces: `HometownManagerResolver::getManagers(Employee $employee): Employee[]` = direct supervisors (`hs_hr_emp_reportto`, `erep_sub_emp_number = employee`) ∪ DM(s); DM = walk up Report-to level by level from the employee's supervisors (level 1 = supervisors, level 2 = their supervisors, …), first level containing any WFO Viewer (`WfoRoleRuleDao::getEmployeesWithRole(WfoRoleRule::ROLE_VIEWER)` resolved WITHOUT the work-email filter — add a parameter or sibling method) gives the DM(s), walk stops there; visited-set cycle guard; level 1 counts (a supervisor who is a Viewer is the DM). Result unique, excludes the employee.
- `managers` recipients: resolver result minus performer, minus terminated, minus no work email; for event `SUBMITTED` also minus WFO HR holders (they get the HR mail).
- Manager mail body: employee name, event (applied / recorded / approved / rejected / ended early / cancelled), home town, dates, link to `/wfo/viewRequests?tab=hometown`. No reason text, no comments.
- Sent-back mail to employee: HR note + link to My WFO; resubmitted mail to HR: reply + link `?tab=hometown`; employee-cancelled mail to HR: link `?tab=hometown`.

- [ ] **Step 1:** Write failing tests: `testDirectSupervisorsReturned`, `testDmIsNearestViewerLevel` (level-2 Viewer chosen over level-3 Viewer), `testSupervisorWhoIsViewerIsDm`, `testDmWalkIsCycleSafe`, `testViewerWithoutEmailStopsWalk`, `testManagerAlsoHrGetsOnlyHrMailOnSubmit`, `testPerformerNeverMailed`, `testSentBackMailCarriesNote`, `testResubmittedMailToHr`, `testEmployeeCancelMailsHrAndManagers`, `testNoManagerMailOnSendBackOrResubmit`.
- [ ] **Step 2:** Run `--filter 'HometownManagerResolverTest|WfoHometownMailTest|SchemaUpdateTest'`; expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Rebuild test DB; full `Wfo` suite PASS.
- [ ] **Step 5:** php-cs-fix; commit `feat(wfo): home-town emails to managers, send back and resubmit`.

### Task 3: Vue — send back, thread, resubmit, PM/DM comments

**Files:**
- Modify: `src/client/src/orangehrmWfoPlugin/components/HometownDetail.vue` (HR: "Send back" action with required note; "Comments from PM and/or DM" textarea next to the picker relabelled "PM and/or DM consulted", sent with APPROVE/REJECT/SEND_BACK; Reject also offered on INFO_REQUESTED; notes thread shown for every viewer; managerComments shown read-only when present), `HometownRecord.vue` (same two fields), `MyHometownRequests.vue` + `HometownApply.vue` (edit mode for an INFO_REQUESTED request: prefilled form + required reply → PUT RESUBMIT; thread shown; Cancel allowed; documents add/remove allowed), `HometownTab.vue` (status filter + chip "Needs information"), `util/hometown.ts` (status label)
- Modify: lang strings `installer/Migration/Fork/Wfo/lang-string/wfo.yaml`; `util/__tests__/helpers/wfoLang.ts`
- Test: Jest specs under `components/__tests__/`: `HometownDetail` (send back requires note; payload carries managerComments; thread rendered; no approve on INFO_REQUESTED), `MyHometownRequests`/`HometownApply` (resubmit requires reply, PUT body shape), `HometownTab` (status label)

**Interfaces:**
- Consumes: Task 1 API bodies and model fields exactly as listed there.

- [ ] **Step 1:** Write Jest specs; run `cd src/client && npx jest src/orangehrmWfoPlugin`; expect FAIL.
- [ ] **Step 2:** Implement.
- [ ] **Step 3:** Jest PASS; `yarn build` OK; rebuild test DB (lang strings) and run full `Wfo` suite PASS.
- [ ] **Step 4:** Commit `feat(wfo): home-town send back and PM/DM comments screens`, then `build: rebuild frontend for home-town send back`.

### Task 4: Docs

**Files:** Modify `docs/fork-wfo.md` Home town section: new status and flow, notes thread, PM/DM comments (hidden from applicant), email table from the spec addendum, manager/DM resolution rule.

- [ ] **Step 1:** Write; commit `docs(wfo): home-town send back and manager emails`.
