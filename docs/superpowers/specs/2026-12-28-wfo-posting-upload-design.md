# WFO release biz4.15 — client postings upload and Apply Rules follow-ups

Date: 2026-12-28. Status: approved in conversation (user: postings upload "rest looks ok", overwrite "if possible,
after a warning"; replacing rule-made later assignments "yes, add it to the next release"; template download "add a
feature to download templates").

## 1. Client postings upload

**Why.** HR posts many people to client sites at once; one-by-one entry on WFO > Schedules > Client postings is slow.

**Where / who.** Client postings tab: "Upload postings" and "Download template". WfoHr only, as the tab.

**File.** .xlsx (first sheet; saved values, no formulas; same zip-bomb guard as the schedule upload) or .csv (at most
2 MB), at most 2,000 rows. Columns, by header (case-insensitive): `Employee Id`, `Client`, `From`, `To` (required),
`Note` (optional), `Name` (read and ignored). Any other column is refused. Dates: an Excel date cell, `yyyy-mm-dd`,
`dd-mm-yyyy` or `dd/mm/yyyy`.

**Template.** `/wfo/export/client-posting-template.xlsx`: the columns above, text-formatted, date formats noted on the
header cells (no example row: one left in would be uploaded), and a second sheet "Employees" listing current
employees (Employee Id, Name, Sub-unit, Job title) for lookup.

**Row checks** (same rules as adding one posting): unknown or terminated employee; the uploader's own record; client
missing or over 100 characters; missing or invalid dates; To before From; two rows of one employee that overlap; note
over 255 characters. Rows with an error are never saved.

**Overwrite (warning, not error).** A valid row that overlaps existing postings of the same employee is a warning.
The new posting wins for its own dates only; the rest of an existing posting stays:
- existing fully inside the new dates: deleted;
- starts before: ended the day before the new From;
- runs past the new To (or is open-ended): starts the day after the new To;
- new posting inside an existing one: the existing one is split into the part before and the part after.
The check lists, per row, what each overlapped posting becomes.

**Flow.** `POST /api/v2/wfo/client-posting-uploads` (multipart `file`) checks and keeps the parsed rows in the cache
for an hour, for the uploader only, returning `{uploadId, counts {total, valid, warnings, errors}, rows[]}`.
`PUT /api/v2/wfo/client-posting-uploads` `{uploadId, saveValidRows: bool}` re-checks against current data, saves every
valid row (with its overwrites) per employee under the employee lock in a transaction, and returns the counts and any
row that failed on save. With errors present, `saveValidRows: true` is required (422 otherwise). Each change is audited
as usual (history `source: upload`); affected employees are evaluated once at the end.

**Not in scope.** No stored upload list or original file (unlike schedule uploads); no ending or deleting postings by
file other than through overwrite.

## 2. Apply Rules replaces later assignments that rules made

An assignment dated after the chosen date was always skipped ("Has a later assignment"). Now, when every later
assignment of the employee was made by the rules (latest history entry `source` `rule` or `default`, i.e. Apply Rules or
a new hire's automatic policy), Apply Rules replaces them: they are deleted (history DELETE, in the run) and the new
assignment is made. A later assignment set by hand (Employee Policies, Add Employee choice, anything without a rule
source) still skips the employee. The preview lists the replaced assignments per row (`replaces: [{date, policy}]`),
shown as "Replaces <policy> from <date>". The exception "already planned onto the rules' policy from its start" stays
unchanged.

## 3. Small items
- "Everyone else" row on Bulk Assignments shows its match count (current employees no rule matches, when a default is
  set; blank when not set). API: `GET /api/v2/wfo/default-policy` adds `matches`.
- Schedules > Uploads: a hint under the disabled template button: choose a location and a Monday.

## Approaches considered
- Overwrite: trim (chosen) vs delete whole overlapped postings (loses dates the file didn't mention) vs refuse
  (user rejected).
- Rule-made detection: from history (chosen; no schema change, history is authoritative) vs a new `source` column on
  assignments (needs a backfill from history anyway).
