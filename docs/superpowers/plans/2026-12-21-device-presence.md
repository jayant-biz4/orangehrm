# Device Presence Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every eSSL device punch counts as office presence for its work day, even when that day already has a Teams or web attendance record. Today the import drops those punches (R7 "skipped"), so WFO would mark people who badged in as missed.

**Evidence (production, 21 Dec 2026):** one re-send of 9–18 Dec: 157 employee-days skipped, 31 created, 8 updated. About 30 regular office-goers punch on Teams/web first, so their device punches are dropped.

**Architecture:**
- A new table `ohrm_attendance_device_presence`, owned by the eSSL device plugin: one row per employee, work date and source, holding the first and last device punch of that work day.
- `DeviceImportService` writes it for every matched punch, whatever R7 decides for the attendance record. That covers created, updated, unchanged and skipped days. It's in the same transaction and under the same lock.
- Attendance records and R1–R7 are unchanged: nobody's punch times move.
- One read path, `AttendanceQueryService`, merges presence from records whose in or out source is a presence source with presence rows of those sources. Every WFO presence reader uses it:
  - evaluation (`WfoInputDao::getPresence`);
  - the live overlay for today;
  - My WFO's `punchIn`;
  - Needs Setup's "Not seen by an office presence source";
  - the go-live and presence-source checks.

**Tech Stack:** PHP 8.2, Doctrine/DBAL 3, PHPUnit.

**Branch:** `feat/wfo-evaluation` (main merged in at `48b5d92be`). It ships with the WFO production release. **Do not deploy to production.** The test server may be used.

## Global Constraints

- Fork rules: GPL header, `Fork patch (...)` markers on upstream files, `php-cs-fix`, one PHP test run at a time. How to run tests: `/Volumes/work/orangehrm/.worktrees/wfo-evaluation/.superpowers/sdd/2026-12-17-wfo-schedules-redesign/context.md`, section "How to run things", including the MenuItem.yaml note.
- Schema changes are idempotent, in the eSSL plugin's schema step (`installer/Migration/Fork/EsslDevice/SchemaUpdate.php`, command `orangehrm:essl-device:schema`), with a test. Also add rollback SQL to `docs/fork-essl-device.md`.
- The plugin keeps reading and writing attendance only through the Attendance plugin's services. The new table is the eSSL plugin's own.
- Times are stored like attendance records: UTC plus the user's local time and offset. The work date follows R1 (`dayStartsAt` 08:00): a punch before the day start belongs to the previous work date.
- Unknown and ambiguous codes still write nothing. Terminated employees are matched, as today. Purged employees aren't, and their rows go with them (`ON DELETE CASCADE`; also add the table to the purge strategy).

## Decisions

1. **Table** `ohrm_attendance_device_presence`:
   - `id`;
   - `emp_number` (FK `hs_hr_employee`, CASCADE);
   - `source_id` (FK `ohrm_attendance_source`);
   - `work_date DATE`;
   - `first_utc`, `last_utc DATETIME`;
   - `first_user_time`, `last_user_time DATETIME`;
   - `timezone_offset VARCHAR(8)`, `timezone_name VARCHAR(64)`;
   - `updated_at DATETIME`.

   Unique (`emp_number`, `source_id`, `work_date`), index (`work_date`).
2. **Upsert:** first = min(existing, new), last = max(existing, new). Re-sending the same punches changes nothing. A single punch gives first = last.
3. **Response:** the import response gains `presenceDays` (rows inserted or widened). Existing fields are unchanged; `skipped`/`skippedDays` keep their meaning for the attendance record.
4. **Presence for WFO** = the union per employee and local work date of:
   - (a) today's record-based presence;
   - (b) presence rows whose source is in `wfo.presence_sources`.

   The earliest presence of the day (My WFO `punchIn`, the overlay) takes the min of both.
5. **Needs Setup "Not seen by an office presence source"** and `getEmpNumbersWithRecordsFromSources`-style checks include presence rows.
6. **Back-fill:** none in code. After deploy, setting the PC's `state.json` to `2026-12-09` re-sends, and the import fills the table. Document this in `docs/fork-essl-device.md`.

## Review Focus

1. **Teams punch-in at 09:20, device punches at 09:35 and 18:40, Teams punch-out at 18:45:** the record stays Teams/Teams; a presence row 09:35–18:40 exists; WFO marks the day ATTENDED.
2. **Device punch at 07:30 with the 08:00 day start:** the presence row is on the previous work date, the same as the record rule.
3. **Re-sending the same batch twice:** no change, and `presenceDays` is 0 on the second send.
4. **An unknown code:** no row.
5. **Live overlay today, device presence only (no record):** My WFO shows "In since HH:mm" and the Daily Report counts the person attended.

---

### Task 1: Device presence table and import write

**Files:**
- Create: entity (`src/plugins/orangehrmEsslDevicePlugin/entity/AttendanceDevicePresence.php`, namespace `OrangeHRM\Entity`; check the plugin's entity path is in the multi-path PSR-4 and Doctrine paths), DAO in the plugin.
- Modify: `installer/Migration/Fork/EsslDevice/SchemaUpdate.php`, `Service/DeviceImportService.php`, `Api/DeviceImportAPI.php` (response `presenceDays`), the GDPR purge strategy config, `docs/fork-essl-device.md`.
- Test: the plugin's tests (`DeviceImportServiceTest`, `DeviceImportAPITest`, `EsslDeviceSchemaUpdateTest`).

- [ ] Tests first:
  - `testPresenceRecordedOnASkippedDay` (Review Focus 1);
  - `testPresenceRecordedOnCreatedAndUpdatedDays`;
  - `testPresenceWorkDateFollowsDayStart` (Review Focus 2);
  - `testPresenceUpsertIsIdempotent` (Review Focus 3);
  - `testNoPresenceForUnknownCodes` (Review Focus 4);
  - `testResponseHasPresenceDays`;
  - schema `apply()` twice, table + FKs + unique index.
- [ ] RED → implement → GREEN for the plugin group and the attendance group. Run php-cs-fix.
- [ ] Commit `feat(essl-device): record device presence for every work day`.

### Task 2: WFO reads device presence

**Files:**
- Modify: `src/plugins/orangehrmAttendancePlugin/Service/AttendanceQueryService.php` (a presence method that merges records and presence rows, or extend the existing ones; mark it `Fork patch`).
- Modify: `src/plugins/orangehrmWfoPlugin/Dao/WfoInputDao.php::getPresence`, the live overlay (`ReportService::overlay` / its query), `MyWfoService` (`punchIn`), `WfoNeedsSetupDao` (not-seen reason), and any other `getRecordsFromSources` / `getEmpNumbersWithRecordsFromSources` callers in WFO. Grep them all.
- Test: WFO engine/input, ReportService, MyWfoService and NeedsSetup tests.

- [ ] Tests first:
  - `testPresenceRowMakesADayAttended` (Teams record + device presence → ATTENDED);
  - `testPresenceRowAloneTodayShowsInSince` (Review Focus 5);
  - `testNeedsSetupNotSeenClearedByPresenceRow`;
  - `testPresenceRowOfANonPresenceSourceIgnored`.
- [ ] RED → implement → full `--group Wfo` + Attendance + EsslDevice groups GREEN. Run php-cs-fix.
- [ ] Commit `feat(wfo): device presence counts as office presence`.
- [ ] Docs: `docs/fork-wfo.md`, the presence paragraph.
