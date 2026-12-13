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

namespace OrangeHRM\Wfo\Service;

use OrangeHRM\Wfo\Dto\WfoAssignmentSearchFilterParams;
use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Wfo\Dao\WfoBulkAssignmentDao;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Dao\WfoLookupDao;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO)
 * Policy assignments (a null policy means Exempt). WfoHr only (data group apiv2_wfo_assignments); nobody may
 * change their own assignment. A change is made by adding a row with a later effective date; a row on the same
 * date replaces that row.
 */
class AssignmentService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use PolicyServiceTrait;
    use WfoClockTrait;
    use WfoSettingsServiceTrait;

    public const HISTORY_ENTITY = 'assignment';
    public const SELF_CHANGE_MESSAGE = 'You can not change your own WFO records';
    public const BULK_FILTERS = ['subunitIds', 'jobTitleIds', 'empStatusIds', 'locationIds'];

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoLookupDao $wfoLookupDao = null;
    private ?WfoBulkAssignmentDao $wfoBulkAssignmentDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoLookupDao(): WfoLookupDao
    {
        return $this->wfoLookupDao ??= new WfoLookupDao();
    }

    public function getWfoBulkAssignmentDao(): WfoBulkAssignmentDao
    {
        return $this->wfoBulkAssignmentDao ??= new WfoBulkAssignmentDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    public function getWfoEmployeeLock(): WfoEmployeeLock
    {
        return $this->wfoEmployeeLock ??= new WfoEmployeeLock();
    }

    /**
     * @return WfoAssignment[] newest first
     */
    public function getAssignments(int $empNumber): array
    {
        return $this->getWfoEmployeeSetupDao()->getAssignments($empNumber);
    }

    /**
     * @return WfoAssignment[] see WfoEmployeeSetupDao::getAssignmentList
     */
    public function getAssignmentList(WfoAssignmentSearchFilterParams $filterParams): array
    {
        return $this->getWfoEmployeeSetupDao()->getAssignmentList($filterParams);
    }

    public function getAssignmentListCount(WfoAssignmentSearchFilterParams $filterParams): int
    {
        return $this->getWfoEmployeeSetupDao()->getAssignmentListCount($filterParams);
    }

    /**
     * The date must be a period start of the policy's version in force on it. Exempt (null) must start on a period
     * start of the policy it replaces. An employee's first assignment may also start on their joined date or the
     * go-live date.
     * @throws ForbiddenException|InvalidParamException
     */
    public function assign(
        int $empNumber,
        ?int $policyId,
        DateTimeInterface $effectiveFrom,
        ?int $bulkAssignmentId = null
    ): WfoAssignment {
        if ($this->getAuthUser()->getEmpNumber() === $empNumber) {
            throw new ForbiddenException(self::SELF_CHANGE_MESSAGE);
        }
        $dao = $this->getWfoEmployeeSetupDao();
        $employee = $dao->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $date = new DateTime($effectiveFrom->format('Y-m-d'));
        $policy = $policyId === null ? null : $this->getActivePolicy($policyId);

        return $this->getWfoEmployeeLock()->run($empNumber, function () use (
            $dao,
            $employee,
            $policy,
            $date,
            $bulkAssignmentId
        ) {
            $this->assertValidEffectiveFrom($employee, $policy, $date);
            $assignment = $dao->getAssignmentFrom($employee->getEmpNumber(), $date);
            $old = null;
            $action = WfoHistory::ACTION_CREATE;
            if ($assignment === null) {
                $assignment = new WfoAssignment();
                $assignment->setEmployee($employee);
                $assignment->setEffectiveFrom($date);
                $assignment->setCreatedAt($this->getWfoClock()->nowUtc());
                $assignment->setCreatedBy($this->getUserReference());
            } else {
                $old = $this->getSnapshot($assignment);
                $action = WfoHistory::ACTION_UPDATE;
                $assignment->setUpdatedAt($this->getWfoClock()->nowUtc());
                $assignment->setUpdatedBy($this->getUserReference());
            }
            $assignment->setPolicy($policy);
            $dao->saveAssignment($assignment);
            $this->getWfoHistoryService()->record(
                self::HISTORY_ENTITY,
                $assignment->getId(),
                $employee->getEmpNumber(),
                $action,
                $old,
                $this->getSnapshot($assignment),
                $bulkAssignmentId
            );
            return $assignment;
        });
    }

    /**
     * Assigns every current employee matching the filters, one by one. The caller's own record, employees the
     * assignment is invalid for and employees whose setup is locked by another request are skipped and reported.
     * @param array<string, int> $filters keys from BULK_FILTERS
     * @return array{
     *     bulkAssignment: WfoBulkAssignment,
     *     assigned: WfoAssignment[],
     *     skipped: array{empNumber: int, name: string, reason: string}[]
     * }
     * @throws InvalidParamException when the policy isn't active
     */
    public function assignBulk(array $filters, ?int $policyId, DateTimeInterface $effectiveFrom): array
    {
        $policy = $policyId === null ? null : $this->getActivePolicy($policyId);
        // The same matching as the WFO employee lookup, so its count is what gets assigned
        $empNumbers = $this->getWfoLookupDao()->getCurrentEmpNumbersMatching($filters);

        $run = new WfoBulkAssignment();
        $run->setPolicy($policy);
        $run->setEffectiveFrom(new DateTime($effectiveFrom->format('Y-m-d')));
        $run->setFilters($this->getNamedFilters($filters));
        $run->setCreatedBy($this->getUserReference());
        $run->setCreatedAt($this->getWfoClock()->nowUtc());
        $this->getWfoBulkAssignmentDao()->saveBulkAssignment($run);

        $assigned = [];
        $skipped = [];
        foreach ($empNumbers as $empNumber) {
            try {
                $assigned[] = $this->assign($empNumber, $policyId, $effectiveFrom, $run->getId());
            } catch (ForbiddenException | WfoEmployeeLockedException $e) {
                $skipped[] = [
                    'empNumber' => $empNumber,
                    'name' => $this->getEmployeeName($empNumber),
                    'reason' => $e->getMessage(),
                ];
            } catch (InvalidParamException $e) {
                $errors = array_map(fn (InvalidArgumentException $error) => $error->getMessage(), $e->getErrorBag());
                $skipped[] = [
                    'empNumber' => $empNumber,
                    'name' => $this->getEmployeeName($empNumber),
                    'reason' => implode(' ', $errors),
                ];
            }
        }

        $run->setAssignedCount(count($assigned));
        $run->setSkippedCount(count($skipped));
        $this->getWfoBulkAssignmentDao()->saveBulkAssignment($run, $skipped);
        return ['bulkAssignment' => $run, 'assigned' => $assigned, 'skipped' => $skipped];
    }

    /**
     * The filters with the names their ids had when the run was made, so the run reads the same after a rename
     * @param array<string, int[]> $filters keys from BULK_FILTERS
     * @return array<string, array{id: int, name: string}[]>
     */
    private function getNamedFilters(array $filters): array
    {
        $lookups = [
            'subunitIds' => fn () => $this->getWfoLookupDao()->getSubunits(),
            'jobTitleIds' => fn () => $this->getWfoLookupDao()->getJobTitles(),
            'empStatusIds' => fn () => $this->getWfoLookupDao()->getEmploymentStatuses(),
            'locationIds' => fn () => $this->getWfoLookupDao()->getLocations(),
        ];
        $named = [];
        foreach ($filters as $key => $ids) {
            if (!isset($lookups[$key]) || $ids === []) {
                continue;
            }
            $names = array_column($lookups[$key](), 'name', 'id');
            $named[$key] = array_map(fn (int $id) => ['id' => $id, 'name' => $names[$id] ?? ''], array_values($ids));
        }
        return $named;
    }

    private function getActivePolicy(int $policyId): WfoPolicy
    {
        $policy = $this->getPolicyService()->getWfoPolicyDao()->getPolicyById($policyId);
        if ($policy === null || !$policy->isActive()) {
            throw $this->invalidParam('policyId', 'The policy must exist and be active');
        }
        return $policy;
    }

    private function assertValidEffectiveFrom(Employee $employee, ?WfoPolicy $policy, DateTime $date): void
    {
        $policyDao = $this->getPolicyService()->getWfoPolicyDao();
        $previous = $this->getWfoEmployeeSetupDao()
            ->getAssignmentOn($employee->getEmpNumber(), (clone $date)->modify('-1 day'));

        if ($policy === null) {
            // Exempt has no period of its own: it must not split the period of the policy it replaces
            $leaving = $previous === null || $previous->getPolicy() === null
                ? null
                : $policyDao->getPolicyVersionOn($previous->getPolicy()->getId(), $date);
            if ($leaving !== null && !WfoPeriod::isPeriodStart($leaving->getPeriod(), $date)) {
                throw $this->invalidParam(
                    'effectiveFrom',
                    'Exempt must start on the first day of a period of the current policy'
                );
            }
            return;
        }

        $version = $policyDao->getPolicyVersionOn($policy->getId(), $date);
        if ($version === null) {
            throw $this->invalidParam('effectiveFrom', 'The policy has no version in force on this date');
        }
        if (WfoPeriod::isPeriodStart($version->getPeriod(), $date)) {
            return;
        }
        if ($previous === null && $this->isJoinedOrGoLiveDate($employee, $date)) {
            return;
        }
        throw $this->invalidParam('effectiveFrom', 'The effective date must be the first day of a period');
    }

    private function isJoinedOrGoLiveDate(Employee $employee, DateTime $date): bool
    {
        $day = $date->format('Y-m-d');
        $joined = $employee->getJoinedDate();
        $goLive = $this->getWfoSettingsService()->getGoLiveDate();
        return ($joined !== null && $joined->format('Y-m-d') === $day)
            || ($goLive !== null && $goLive->format('Y-m-d') === $day);
    }

    private function getSnapshot(WfoAssignment $assignment): array
    {
        return [
            'policyId' => $assignment->getPolicy() === null ? null : $assignment->getPolicy()->getId(),
            'effectiveFrom' => $assignment->getEffectiveFrom()->format('Y-m-d'),
        ];
    }

    private function getUserReference(): ?User
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }

    private function getEmployeeName(int $empNumber): string
    {
        $employee = $this->getWfoEmployeeSetupDao()->getEmployee($empNumber);
        return $employee === null ? '' : $employee->getDecorator()->getFirstAndLastNames();
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
    }
}
