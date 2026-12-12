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
     * Active employees that need setup on the date, sorted by last then first name. Every reason is worked out from a
     * fixed number of bulk queries (not per employee). The reason filter applies here; paging is the caller's job, so
     * the caller can count the filtered rows.
     *
     * @return array[] each: empNumber, name, employeeId, reasons (string[])
     */
    public function getNeedsSetup(WfoNeedsSetupSearchFilterParams $filterParams, DateTimeInterface $today): array
    {
        $assignments = $this->getAssignmentPolicyIds($today);
        $schedules = $this->getScheduleWeekdayCounts($today);
        $versions = $this->getVersionsByPolicy($today);
        $activePolicies = $this->getPolicyActiveFlags();
        $jobTitleDefaults = $this->getJobTitleDefaultPolicyIds();
        $posted = array_flip($this->getPostedEmpNumbers($today));
        $located = array_flip($this->getEmpNumbersWithLocation());
        $seenOnDevice = array_flip($this->getEmpNumbersSeenOnDevice());

        $rows = [];
        foreach ($this->getActiveEmployees() as $employee) {
            $empNumber = $employee['empNumber'];
            $hasAssignment = array_key_exists($empNumber, $assignments);
            $policyId = $assignments[$empNumber] ?? null;
            $reasons = [];

            if (!$hasAssignment && !isset($posted[$empNumber])) {
                $reasons[] = self::REASON_NO_POLICY;
            }
            if ($policyId !== null) {
                $version = $versions[$policyId] ?? null;
                if (
                    $version !== null && $version['scheduleType'] === WfoPolicyVersion::SCHEDULE_TYPE_FIXED
                    && ($schedules[$empNumber] ?? null) !== $version['requiredDays']
                ) {
                    $reasons[] = self::REASON_NO_VALID_SCHEDULE;
                }
                if (!($activePolicies[$policyId] ?? false)) {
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
            ];
        }
        return $rows;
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
     * @return array<int, int|null> policy id (null = Exempt) of the assignment in force, keyed by emp number
     */
    private function getAssignmentPolicyIds(DateTimeInterface $today): array
    {
        $rows = $this->createQueryBuilder(WfoAssignment::class, 'assignment')
            ->select('IDENTITY(assignment.employee) AS empNumber', 'IDENTITY(assignment.policy) AS policyId')
            ->andWhere(
                'assignment.effectiveFrom = (SELECT MAX(latest.effectiveFrom) FROM ' . WfoAssignment::class
                . ' latest WHERE latest.employee = assignment.employee AND latest.effectiveFrom <= :today)'
            )
            ->setParameter('today', $today, Types::DATE_MUTABLE)
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['empNumber']] = $row['policyId'] === null ? null : (int)$row['policyId'];
        }
        return $map;
    }

    /**
     * @return array<int, int> number of scheduled weekdays of the schedule in force, keyed by emp number
     */
    private function getScheduleWeekdayCounts(DateTimeInterface $today): array
    {
        $rows = $this->createQueryBuilder(WfoSchedule::class, 'schedule')
            ->select('IDENTITY(schedule.employee) AS empNumber', 'schedule.weekdays AS weekdays')
            ->andWhere(
                'schedule.effectiveFrom = (SELECT MAX(latest.effectiveFrom) FROM ' . WfoSchedule::class
                . ' latest WHERE latest.employee = schedule.employee AND latest.effectiveFrom <= :today)'
            )
            ->setParameter('today', $today, Types::DATE_MUTABLE)
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['empNumber']] = substr_count(decbin((int)$row['weekdays']), '1');
        }
        return $map;
    }

    /**
     * @return array<int, array{scheduleType: string, requiredDays: int}> version in force, keyed by policy id
     */
    private function getVersionsByPolicy(DateTimeInterface $today): array
    {
        $rows = $this->createQueryBuilder(WfoPolicyVersion::class, 'version')
            ->select(
                'IDENTITY(version.policy) AS policyId',
                'version.scheduleType AS scheduleType',
                'version.requiredDays AS requiredDays'
            )
            ->andWhere(
                'version.effectiveFrom = (SELECT MAX(latest.effectiveFrom) FROM ' . WfoPolicyVersion::class
                . ' latest WHERE latest.policy = version.policy AND latest.effectiveFrom <= :today)'
            )
            ->setParameter('today', $today, Types::DATE_MUTABLE)
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['policyId']] = [
                'scheduleType' => $row['scheduleType'],
                'requiredDays' => (int)$row['requiredDays'],
            ];
        }
        return $map;
    }

    /**
     * @return array<int, bool> keyed by policy id
     */
    private function getPolicyActiveFlags(): array
    {
        $rows = $this->createQueryBuilder(WfoPolicy::class, 'policy')
            ->select('policy.id AS id', 'policy.active AS active')
            ->getQuery()
            ->getScalarResult();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['id']] = (bool)$row['active'];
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
