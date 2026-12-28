# WFO assignment rule by named employees — design

Date: 2026-12-28. Status: approved in conversation (user: "yes, go ahead, plan and build").

## Why

Some employees work from their home towns for legacy reasons and need the Remote block policy. They are a
scattered list of people: no sub-unit, job title or location picks them out. HR can assign them one by one
(WFO > Employee Policies), but then Needs Setup flags each as "Differs from assignment rules" and the next
Apply Rules run switches them back. Client-site people are out of scope: they use Client postings.

## Goals

- A rule can name employees instead of matching on organisation criteria.
- Named rules work everywhere rules work today: ordering (first match wins), new hires, Apply Rules
  preview and run, Needs Setup "Differs from assignment rules", match counts.
- The rule author can't name themselves.

## Non-goals / anti-goals

- No mixing: a named rule has no sub-unit, job title or location criteria (user: "don't want to mix up two
  criteria").
- No "deputed" flag, no per-assignment lock, no change to client postings or the schedule-days check.
- No automatic ordering of named rules: the existing order decides.

## Approaches considered

- **A. Rule by named employees** (chosen): one list on the rule; visible, ordered, every rule consumer keeps
  working.
- B. Lock a manual assignment so Apply Rules skips it: smaller, but the exceptions hide in employee records.
- C. A per-employee flag plus a flag criterion: mixes two criteria; rejected by the user.

## Design

- **Data.** `ohrm_wfo_assignment_rule.emp_numbers` JSON, nullable, added by `orangehrm:wfo:schema`
  (idempotent). NULL = organisation rule (all existing rules). A list = named rule.
- **API** (`/api/v2/wfo/assignment-rules` POST/PUT): optional `empNumbers` (int array or null, default null).
  - Non-null: must hold 1–500 employees; `subunitIds`, `jobTitleIds`, `locationIds` must be empty and
    `jobTitleMode` `ANY` (else 422 on that key). Stored: unique ints, `includeChildren` true.
  - Every number must be an existing employee (422 `empNumbers` "No such record: …"). A number not already on
    the rule must be a current (not terminated) employee (422). The caller's own employee number is refused
    (422 "You can't name yourself in a rule").
  - Responses add `empNumbers` (null or list) and `employees`: `[{empNumber, name, isPastEmployee}]` in list
    order, `[]` for organisation rules.
  - History snapshots add `empNumbers`.
- **Matching.** `AssignmentRuleMatcher`: a named rule matches exactly when the employee's number is listed;
  employee facts carry `empNumber`. Only current employees are matched in bulk paths (as today), so a
  terminated listed employee no longer matches.
- **UI** (rule dialog on Bulk Assignments): a "Match by" switch — Organisation (today's fields) / Named
  employees (a multi-employee autocomplete over the WFO employee lookup, required). Editing a named rule opens
  on Named employees with chips; a past employee's chip reads "Name (Past Employee)". The rules list shows a
  named rule's names across the sub-unit/job-title/location columns: up to 5 names then "+N more".
- **Who edits:** unchanged (WfoHr, WfoPlanner).

## Left to the builder

Component structure, lang keys (avoid values already used in other groups), test layout.
