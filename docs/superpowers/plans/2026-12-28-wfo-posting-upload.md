# WFO biz4.15 Implementation Plan — postings upload, Apply Rules replaces rule-made assignments

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Client postings by file (check, warn on overwrite, save), Apply Rules replacing later rule-made assignments,
an "Everyone else" match count and a template hint.

**Spec:** `docs/superpowers/specs/2026-12-28-wfo-posting-upload-design.md`

## Global Constraints
- WfoHr only for postings upload/template (data group `apiv2_wfo_client_postings` read/create as the tab; new
  `apiv2_wfo_client_posting_uploads` WfoHr rcu). Own record refused.
- Max 2,000 rows; .csv at most 2 MB; .xlsx zip-bomb guard as `ScheduleUploadReader`.
- Dates: Excel date cell, `yyyy-mm-dd`, `dd-mm-yyyy`, `dd/mm/yyyy`. To required, not before From.
- Overwrite = trim (delete / end / start later / split); every change audited (`source: upload`).
- Rule-made later assignment = latest history entry for it has `source` `rule` or `default`.
- Lang values unique across all groups. PHPUnit in Docker, never two runs at once.

## Review Focus
1. Existing open-ended posting overlapped by a dated row: split keeps an open-ended tail.
2. Two file rows of one employee overlapping each other: both errors; adjacent (To + 1 = From) is fine.
3. Data changed between check and save (another HR edit): save re-checks; no double overwrite.
4. Apply Rules with a later hand-set assignment after a rule-made one: skipped, nothing deleted.
5. Replacing a rule-made later assignment on the shifted start date itself.

### Task 1: Everyone-else count + template hint
- `AssignmentRuleService::getDefaultMatchCount(): ?int` (null when no default); `WfoDefaultPolicyAPI` GET adds `matches`.
- `AssignmentRuleList.vue` shows it on the Everyone else row; `UploadsTab.vue` hint when the template is disabled.
- Tests: service count (rules cover some, default set/not set), API field, Jest list cell, Jest hint.
- Commit `feat(wfo): Everyone else match count and template hint`.

### Task 2: Apply Rules replaces rule-made later assignments
- `WfoAssignmentRuleDao::getAssignmentSources(int[] $assignmentIds): array<int, ?string>` (latest history `new_value.source`).
- `getCurrentAssignments()` rows carry `id`. `preview()`: later assignments all rule-made → row changes with
  `replaces: [{date, policy}]`; any hand-set → skipped as before.
- `AssignmentService`: `deleteAssignment` (history DELETE, run id) used by `runBulk` for a choice's `replaceIds`, inside
  the employee lock before the new assignment.
- Tests: replace path (preview + apply, history), hand-set later still skipped, mixed (rule-made then hand-set) skipped,
  replace on the shifted start date.
- Frontend: Apply Rules "Starts" cell adds "Replaces <policy> from <date>". Jest.
- Commit `feat(wfo): Apply Rules replaces later assignments the rules made`.
- **Stage review (independent).**

### Task 3: Postings upload backend
- `Service/PostingUploadReader.php` (reuse `ScheduleUploadReader::readXlsx/readCsv`; headers; dates).
- `Service/PostingUploadService.php`: `check(fileName, content): array` (cache, uploader key), `save(uploadId, bool)`.
  Overlap plan `planOverwrites(existing[], from, to): array{action, posting, newFrom?, newTo?}[]`.
- `ClientPostingService`: methods used by save under lock (update from/to, split copy, delete) with history.
- `Api/WfoClientPostingUploadAPI.php` (POST/PUT), routes, permissions (api.yaml, SchemaUpdate grants test).
- `Controller/File/ClientPostingTemplateController.php` + route `/wfo/export/client-posting-template.xlsx`.
- Tests: reader (headers, dates, limits), planOverwrites (5 shapes incl. open-ended), check (each error, warning),
  save (overwrites applied, history, evaluation once, re-check), API + permission gate, template controller.
- Commit `feat(wfo): client postings upload (API)`.
- **Stage review (independent).**

### Task 4: Postings upload frontend
- `ClientPostingsTab.vue`: "Upload postings", "Download template"; `ClientPostingUpload.vue` dialog: file, check,
  rows table (status, messages, overwrite list), Save N of M with warning line.
- Lang strings. Jest. Build. Commit source and build separately.

### Task 5: Docs, full suites, final independent review
- `docs/fork-wfo.md` sections. Full Wfo PHPUnit + WFO Jest. php-cs-fix. Final review; fix; ledger.
