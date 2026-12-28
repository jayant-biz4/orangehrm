# WFO Planner role — design (short)

Date: 2026-12-28. Branch `feat/wfo-planner-role` (worktree `.worktrees/wfo-rules-editor`, from main at 0fea1ead0,
the WFO release live on prod).

## Why

Bulk assignment rules and schedule uploads are HR-only today. The owner wants named people to manage them
without being WFO HR (which also decides exceptions and edits setup) and without relying on the Admin role:
there are many Admins and it is hard to control. Admins can still give themselves the new role; the owner
handles that outside the system.

## What

A third WFO role rule kind, **Planner** (rule role `PLANNER`, user role `WfoPlanner`, display "WFO Planner"),
matched like HR and Viewer rules (sub-unit, job title or named user), resolved per request.

A Planner can:
- **WFO › Bulk Assignments** in full: assignment rules (add, edit, reorder, delete), the "Everyone else" default
  policy, Apply Rules (preview and run) and the list of past runs.
- **WFO › Schedules**, read-only, and **Schedule Upload**: template download, upload, the upload result, and
  the current-schedule export.
- Read the lookups those pages need (sub-units, job titles, locations, policy names, employees).

A Planner cannot: decide or raise exceptions, edit individual schedules or client postings, edit employee
policies, see reports, Needs Setup, HR Team, WFO Policies or WFO Settings. Apply Rules still skips the
Planner's own employee record (as for HR). Every change and run is recorded under the user (history, as now).

Planner rules are added and removed by **Admin only** (like Viewer rules), on Admin › Configuration › WFO
Settings next to the HR and Viewer rules.

**Tighter API:** Admin loses its grants on `apiv2_wfo_assignment_rules` and `apiv2_wfo_default_policy`; only
WfoHr and WfoPlanner keep them. The schema step revokes them explicitly (the seeding only ever adds flags).
HR keeps everything it has.

Users see WFO (menu, pages, APIs) when they are Planner (added to the visibility rule). Menus show only the
items whose screens they can read; menus are cached per session (next login).

## Approaches

- **A. A new rule-based role, mirroring HR and Viewer** (chosen): fits the existing resolver, permissions,
  visibility gate and rule management; no per-user setup.
- B. Open the pages to Admin: rejected by the owner (too many Admins).
- C. A hand-made OrangeHRM user role assigned per user: OrangeHRM has no UI for custom roles and it would bypass
  the WFO role rules.

## Deploy

Code + `orangehrm:wfo:schema` (adds the role, permissions, revokes Admin's two grants; safe to re-run) +
`cache:clear`. No downtime. Test server first.

## Left to the builder

Exact read-only data groups the two pages call (find by loading them as a Planner; grant read only), lang
string values (unique across groups), test names.
