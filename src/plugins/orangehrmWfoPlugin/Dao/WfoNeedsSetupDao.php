<?php

/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace OrangeHRM\Wfo\Dao;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmpLocations;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Wfo\Dto\WfoNeedsSetupSearchFilterParams;

class WfoNeedsSetupDao extends BaseDao
{
    public const REASON_NO_POLICY = 'NO_POLICY';
    public const REASON_NO_VALID_SCHEDULE = 'NO_VALID_SCHEDULE';
    public const REASON_INACTIVE_POLICY = 'INACTIVE_POLICY';
    public const REASON_DIFFERS_FROM_JOB_TITLE_DEFAULT = 'DIFFERS_FROM_JOB_TITLE_DEFAULT';
    public const REASON_NO_LOCATION = 'NO_LOCATION';
    public const REASON_NOT_SEEN_ON_DEVICE = 'NOT_SEEN_ON_DEVICE';

    public const REASONS = [
        self::REASON_NO_POLICY,
        self::REASON_NO_VALID_SCHEDULE,
        self::REASON_INACTIVE_POLICY,
        self::REASON_DIFFERS_FROM_JOB_TITLE_DEFAULT,
        self::REASON_NO_LOCATION,
        self::REASON_NOT_SEEN_ON_DEVICE,
    ];

    public const DEVICE_NOTE = 'eSSL device';

    /**
     * Active employees that need setup, sorted by last then first name. Each employee is judged on the date of the
     * assignment that counts for them: the one in force today, or else the next one (on its start date), so a policy
     * assigned ahead of time is checked against the schedule and policy version that will apply then. Every reason
     * is worked out from a fixed number of bulk queries (not per employee). The reason filter applies here; paging
     * is the caller's job, so the caller can count the filtered rows.
     *
     * @return array[] each: empNumber, name, employeeId, reasons (string[]), policyName (null when none or Exempt),
     *     exempt (bool), effectiveFrom (Y-m-d of that assignment, null when none)
     */
    public function getNeedsSetup(WfoNeedsSetupSearchFilterParams $filterParams, DateTimeInterface $today): array
    {
        $todayYmd = $today->format('Y-m-d');
        $assignments = $this->getDatedRowsByKey(WfoAssignment::class, 'employee', ['IDENTITY(row.policy) AS policyId']);
        $schedules = $this->getDatedRowsByKey(WfoSchedule::class, 'employee', ['row.weekdays AS weekdays']);
        $versions = $this->getDatedRowsByKey(
            WfoPolicyVersion::class,
            'policy',
            ['row.scheduleType AS scheduleType', 'row.requiredDays AS requiredDays']
        );
        $policies = $this->getPolicies();
        $jobTitleDefaults = $this->getJobTitleDefaultPolicyIds();
        $posted = array_flip($this->getPostedEmpNumbers($today));
        $located = array_flip($this->getEmpNumbersWithLocation());
        $seenOnDevice = array_flip($this->getEmpNumbersSeenOnDevice());

        $rows = [];
        foreach ($this->getActiveEmployees() as $employee) {
            $empNumber = $employee['empNumber'];
            $list = $assignments[$empNumber] ?? [];
            $assignment = $this->getInForce($list, $todayYmd) ?? ($list[0] ?? null);
            $hasAssignment = $assignment !== null;
            $policyId = $assignment === null || $assignment['policyId'] === null ? null : (int)$assignment['policyId'];
            // Today, or the start of an assignment still to come
            $date = $hasAssignment && $assignment['date'] > $todayYmd ? $assignment['date'] : $todayYmd;
            $reasons = [];

            if (!$hasAssignment && !isset($posted[$empNumber])) {
                $reasons[] = self::REASON_NO_POLICY;
            }
            if ($policyId !== null) {
                $version = $this->getInForce($versions[$policyId] ?? [], $date);
                $schedule = $this->getInForce($schedules[$empNumber] ?? [], $date);
                $scheduledDays = $schedule === null ? null : substr_count(decbin((int)$schedule['weekdays']), '1');
                if (
                    $version !== null && $version['scheduleType'] === WfoPolicyVersion::SCHEDULE_TYPE_FIXED
                    && $scheduledDays !== (int)$version['requiredDays']
                ) {
                    $reasons[] = self::REASON_NO_VALID_SCHEDULE;
                }
                if (!($policies[$policyId]['active'] ?? false)) {
                    $reasons[] = self::REASON_INACTIVE_POLICY;
                }
            }
            $default = $employee['jobTitleId'] === null ? null : ($jobTitleDefaults[$employee['jobTitleId']] ?? null);
            if ($hasAssignment && $default !== null && $policyId !== $default) {
                $reasons[] = self::REASON_DIFFERS_FROM_JOB_TITLE_DEFAULT;
            }
            if (!isset($located[$empNumber])) {
                $reasons[] = self::REASON_NO_LOCATION;
            }
            if ($policyId !== null && !isset($seenOnDevice[$empNumber])) {
                $reasons[] = self::REASON_NOT_SEEN_ON_DEVICE;
            }

            if ($reasons === []) {
                continue;
            }
            if ($filterParams->getReason() !== null && !in_array($filterParams->getReason(), $reasons, true)) {
                continue;
            }
            $rows[] = [
                'empNumber' => $empNumber,
                'name' => trim($employee['firstName'] . ' ' . $employee['lastName']),
                'employeeId' => $employee['employeeId'],
                'reasons' => $reasons,
                'policyName' => $policyId === null ? null : ($policies[$policyId]['name'] ?? null),
                'exempt' => $hasAssignment && $policyId === null,
                'effectiveFrom' => $assignment['date'] ?? null,
            ];
        }
        return $rows;
    }

    /**
     * @param array[] $rows ascending by date
     * @return array|null the last row starting on or before the date
     */
    private function getInForce(array $rows, string $date): ?array
    {
        $found = null;
        foreach ($rows as $row) {
            if ($row['date'] > $date) {
                break;
            }
            $found = $row;
        }
        return $found;
    }

    /**
     * @return array[] each: empNumber, firstName, lastName, employeeId, jobTitleId (nullable)
     */
    private function getActiveEmployees(): array
    {
        $rows = $this->createQueryBuilder(Employee::class, 'employee')
            ->select(
                'employee.empNumber AS empNumber',
                'employee.firstName AS firstName',
                'employee.lastName AS lastName',
                'employee.employeeId AS employeeId',
                'IDENTITY(employee.jobTitle) AS jobTitleId'
            )
            ->andWhere('employee.employeeTerminationRecord IS NULL')
            ->addOrderBy('employee.lastName', 'ASC')
            ->addOrderBy('employee.firstName', 'ASC')
            ->addOrderBy('employee.empNumber', 'ASC')
            ->getQuery()
            ->getScalarResult();
        foreach ($rows as &$row) {
            $row['empNumber'] = (int)$row['empNumber'];
            $row['jobTitleId'] = $row['jobTitleId'] === null ? null : (int)$row['jobTitleId'];
        }
        return $rows;
    }

    /**
     * Every row of a dated table (effective_from), grouped by the key relation and ascending by date. These tables
     * hold a few rows per employee or policy, so all of them are read at once.
     *
     * @param string[] $select extra select expressions on alias "row"
     * @return array<int, array[]> each row: date (Y-m-d) plus the selected fields
     */
    private function getDatedRowsByKey(string $entityClass, string $keyRelation, array $select): array
    {
        $rows = $this->createQueryBuilder($entityClass, 'row')
            ->select("IDENTITY(row.$keyRelation) AS keyId", 'row.effectiveFrom AS effectiveFrom', ...$select)
            ->addOrderBy('row.effectiveFrom', 'ASC')
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $keyId = (int)$row['keyId'];
            $effectiveFrom = $row['effectiveFrom'];
            $row['date'] = $effectiveFrom instanceof DateTimeInterface
                ? $effectiveFrom->format('Y-m-d')
                : substr((string)$effectiveFrom, 0, 10);
            unset($row['keyId'], $row['effectiveFrom']);
            $map[$keyId][] = $row;
        }
        return $map;
    }

    /**
     * @return array<int, array{active: bool, name: string}> keyed by policy id
     */
    private function getPolicies(): array
    {
        $rows = $this->createQueryBuilder(WfoPolicy::class, 'policy')
            ->select('policy.id AS id', 'policy.active AS active', 'policy.name AS name')
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['id']] = ['active' => (bool)$row['active'], 'name' => $row['name']];
        }
        return $map;
    }

    /**
     * @return array<int, int> default policy id keyed by job title id
     */
    private function getJobTitleDefaultPolicyIds(): array
    {
        $rows = $this->createQueryBuilder(WfoJobTitleDefault::class, 'jobTitleDefault')
            ->select('IDENTITY(jobTitleDefault.jobTitle) AS jobTitleId', 'IDENTITY(jobTitleDefault.policy) AS policyId')
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['jobTitleId']] = (int)$row['policyId'];
        }
        return $map;
    }

    /**
     * @return int[] employees with a client posting covering the date
     */
    private function getPostedEmpNumbers(DateTimeInterface $today): array
    {
        $rows = $this->createQueryBuilder(WfoClientPosting::class, 'posting')
            ->select('DISTINCT IDENTITY(posting.employee) AS empNumber')
            ->andWhere('posting.fromDate <= :today')
            ->andWhere('posting.toDate IS NULL OR posting.toDate >= :today')
            ->setParameter('today', $today, Types::DATE_MUTABLE)
            ->getQuery()
            ->getScalarResult();
        return array_map('intval', array_column($rows, 'empNumber'));
    }

    /**
     * @return int[]
     */
    private function getEmpNumbersWithLocation(): array
    {
        $rows = $this->createQueryBuilder(EmpLocations::class, 'empLocation')
            ->select('DISTINCT IDENTITY(empLocation.employee) AS empNumber')
            ->getQuery()
            ->getScalarResult();
        return array_map('intval', array_column($rows, 'empNumber'));
    }

    /**
     * @return int[] employees with any punch (in or out) imported from the eSSL device, ever
     */
    private function getEmpNumbersSeenOnDevice(): array
    {
        $rows = $this->createQueryBuilder(AttendanceRecord::class, 'record')
            ->select('DISTINCT IDENTITY(record.employee) AS empNumber')
            ->andWhere('record.punchInNote = :note OR record.punchOutNote = :note')
            ->setParameter('note', self::DEVICE_NOTE)
            ->getQuery()
            ->getScalarResult();
        return array_map('intval', array_column($rows, 'empNumber'));
    }
}
