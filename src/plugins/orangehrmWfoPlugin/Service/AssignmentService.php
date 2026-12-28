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
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Dao\WfoAssignmentRuleDao;
use OrangeHRM\Wfo\Dao\WfoBulkAssignmentDao;
use OrangeHRM\Wfo\Dao\WfoEmployeeSetupDao;
use OrangeHRM\Wfo\Exception\WfoEmployeeLockedException;
use OrangeHRM\Wfo\Traits\Service\AssignmentRuleServiceTrait;
use OrangeHRM\Wfo\Traits\Service\EvaluateAfterWriteTrait;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO)
 * Policy assignments (a null policy means Exempt). WfoHr only (data group apiv2_wfo_assignments); nobody may
 * change their own assignment. A change is made by adding a row with a later effective date; a row on the same
 * date replaces that row. Each write evaluates the employee after it commits.
 */
class AssignmentService
{
    use AssignmentRuleServiceTrait;
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use EvaluateAfterWriteTrait;
    use PolicyServiceTrait;
    use WfoClockTrait;
    use WfoRoleResolverTrait;
    use WfoSettingsServiceTrait;

    public const HISTORY_ENTITY = 'assignment';
    public const SELF_CHANGE_MESSAGE = 'You can not change your own WFO records';
    // History "source" of an assignment not made on the WFO pages
    public const SOURCE_DEFAULT = 'default';
    public const SOURCE_CHOSEN_ON_CREATE = 'add_employee';
    public const SOURCE_RULE = 'rule';
    public const INACTIVE_POLICY_MESSAGE = 'The policy must exist and be active';
    public const PERIOD_START_MESSAGE = 'The effective date must be the first day of a period';
    public const EXEMPT_SPLIT_MESSAGE = 'Exempt must start on the first day of a period of the current policy';
    public const NO_VERSION_MESSAGE = 'The policy has no version in force on this date';
    // The filters of a run that applied the assignment rules
    public const ASSIGNMENT_RULES_FILTERS = ['assignmentRules' => true];

    private ?WfoEmployeeSetupDao $wfoEmployeeSetupDao = null;
    private ?WfoBulkAssignmentDao $wfoBulkAssignmentDao = null;
    private ?WfoAssignmentRuleDao $wfoAssignmentRuleDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;

    public function getWfoEmployeeSetupDao(): WfoEmployeeSetupDao
    {
        return $this->wfoEmployeeSetupDao ??= new WfoEmployeeSetupDao();
    }

    public function getWfoBulkAssignmentDao(): WfoBulkAssignmentDao
    {
        return $this->wfoBulkAssignmentDao ??= new WfoBulkAssignmentDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    public function getWfoAssignmentRuleDao(): WfoAssignmentRuleDao
    {
        return $this->wfoAssignmentRuleDao ??= new WfoAssignmentRuleDao();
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
        $assignment = $this->assignWithoutEvaluating($empNumber, $policyId, $effectiveFrom, $bulkAssignmentId);
        $this->evaluateAfterWrite([$empNumber]);
        return $assignment;
    }

    /**
     * assign() for a caller that evaluates afterwards (bulk assignment: once, at the end)
     * @param array $origin added to the history's new value (see saveAssignment())
     * @throws ForbiddenException|InvalidParamException
     */
    private function assignWithoutEvaluating(
        int $empNumber,
        ?int $policyId,
        DateTimeInterface $effectiveFrom,
        ?int $bulkAssignmentId,
        array $origin = [],
        array $replaceIds = [],
        bool $assign = true
    ): ?WfoAssignment {
        if ($this->getAuthUser()->getEmpNumber() === $empNumber) {
            throw new ForbiddenException(self::SELF_CHANGE_MESSAGE);
        }
        $employee = $this->getWfoEmployeeSetupDao()->getEmployee($empNumber);
        if ($employee === null) {
            throw $this->invalidParam('empNumber', 'No such employee');
        }
        $date = new DateTime($effectiveFrom->format('Y-m-d'));
        $policy = $policyId === null ? null : $this->getActivePolicy($policyId);

        return $this->getWfoEmployeeLock()->run($empNumber, function () use (
            $employee,
            $policy,
            $date,
            $bulkAssignmentId,
            $origin,
            $replaceIds,
            $assign
        ) {
            // Later assignments the rules made give way first, so the new one is checked against what stays
            foreach ($replaceIds as $replaceId) {
                $this->deleteRuleMadeAssignment($employee, $replaceId, $bulkAssignmentId);
            }
            if (!$assign) {
                return null;
            }
            $this->assertValidEffectiveFrom($employee, $policy, $date);
            return $this->saveAssignment($employee, $policy, $date, $bulkAssignmentId, $origin);
        });
    }

    /**
     * Gives a newly created employee their first assignment: the policy WfoHr chose on Add Employee, else what the
     * assignment rules give, else the default policy. Nothing happens while the module is off, when the employee
     * already has an assignment, or when there is nothing to give. Starts on the joined date (else today), or the
     * go-live date if later, or the policy's first version if that is later still.
     *
     * @param bool $chosen $policyId was picked by WfoHr (null = Exempt); otherwise the rules and the default apply
     * @return WfoAssignment|null the assignment made
     */
    public function assignNewEmployee(int $empNumber, bool $chosen = false, ?int $policyId = null): ?WfoAssignment
    {
        if (!$this->getWfoEmployeeSetupDao()->isWfoModuleEnabled()) {
            return null;
        }
        $employee = $this->getWfoEmployeeSetupDao()->getEmployee($empNumber);
        if ($employee === null || $this->getWfoEmployeeSetupDao()->getAssignments($empNumber) !== []) {
            return null;
        }

        if ($chosen) {
            $origin = ['source' => self::SOURCE_CHOSEN_ON_CREATE];
            $policy = $policyId === null ? null : $this->getActivePolicy($policyId);
        } else {
            $decision = $this->getAssignmentRuleService()->getPolicyFor($empNumber);
            if (!$decision['decided']) {
                return null;
            }
            $policy = $decision['policy'];
            $origin = $this->getRuleOrigin($decision['rule'] === null ? null : $decision['rule']->getId());
        }

        $date = $this->getNewEmployeeStartDate($employee, $policy);
        $assignment = $this->getWfoEmployeeLock()->run($empNumber, function () use ($employee, $policy, $date, $origin) {
            if ($this->getWfoEmployeeSetupDao()->getAssignments($employee->getEmpNumber()) !== []) {
                return null;
            }
            return $this->saveAssignment($employee, $policy, $date, null, $origin);
        });
        if ($assignment !== null) {
            $this->evaluateAfterWrite([$empNumber]);
        }
        return $assignment;
    }

    /**
     * Whether the logged-in user picks the policy on Add Employee: WfoHr while the module is on. Anyone else adding
     * an employee gives them the default.
     */
    public function canChooseOnAddEmployee(): bool
    {
        if (!$this->getContainer()->has(Services::AUTH_USER)) {
            return false;
        }
        $userId = $this->getAuthUser()->getUserId();
        return $userId !== null
            && $this->getWfoEmployeeSetupDao()->isWfoModuleEnabled()
            && $this->getWfoRoleResolver()->isHr($userId);
    }

    /**
     * The choices for Add Employee, or null when the user doesn't choose
     * @return array{policies: array<array{id: int, label: string}>, exemptDefault: bool, defaultPolicyId: int|null}|null
     */
    public function getAddEmployeeChoices(): ?array
    {
        if (!$this->canChooseOnAddEmployee()) {
            return null;
        }
        $policies = array_map(
            fn (WfoPolicy $policy) => ['id' => $policy->getId(), 'label' => $policy->getName()],
            $this->getPolicyService()->getWfoPolicyDao()->getPolicies(true)
        );
        $default = $this->getPolicyService()->getDefaultPolicy();
        return [
            'policies' => $policies,
            'exemptDefault' => $default['set'] && $default['policy'] === null,
            'defaultPolicyId' => $default['policy'] === null ? null : $default['policy']->getId(),
        ];
    }

    /**
     * Keeps the policy picked on Add Employee for the employee about to be saved. Ignored for users who don't
     * choose (they get the default).
     * @param int|null $policyId null = Exempt
     * @throws InvalidParamException the policy is not active
     */
    public function chooseForNewEmployee(?int $policyId): void
    {
        if (!$this->canChooseOnAddEmployee()) {
            return;
        }
        if ($policyId !== null) {
            $this->getActivePolicy($policyId, 'wfoPolicyId');
        }
        $container = $this->getContainer();
        if (!$container->has(Services::WFO_NEW_EMPLOYEES)) {
            $container->register(Services::WFO_NEW_EMPLOYEES, WfoNewEmployees::class);
        }
        $container->get(Services::WFO_NEW_EMPLOYEES)->choose($policyId);
    }

    private function getNewEmployeeStartDate(Employee $employee, ?WfoPolicy $policy): DateTime
    {
        $joined = $employee->getJoinedDate();
        $date = $joined === null ? $this->getWfoClock()->today()->format('Y-m-d') : $joined->format('Y-m-d');
        $goLive = $this->getWfoSettingsService()->getGoLiveDate();
        if ($goLive !== null && $goLive->format('Y-m-d') > $date) {
            $date = $goLive->format('Y-m-d');
        }
        if ($policy !== null) {
            $versions = $this->getPolicyService()->getWfoPolicyDao()->getPolicyVersions($policy->getId());
            $first = end($versions);
            if ($first !== false && $first->getEffectiveFrom()->format('Y-m-d') > $date) {
                $date = $first->getEffectiveFrom()->format('Y-m-d');
            }
        }
        return new DateTime($date);
    }

    /**
     * Adds the assignment, or replaces the one starting on the same date, and records it
     * @param array $origin how it was made, when not by hand: ['source' => SOURCE_*] plus the rule's 'ruleId'
     */
    private function saveAssignment(
        Employee $employee,
        ?WfoPolicy $policy,
        DateTime $date,
        ?int $bulkAssignmentId,
        array $origin
    ): WfoAssignment {
        $dao = $this->getWfoEmployeeSetupDao();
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
        $new = array_merge($this->getSnapshot($assignment), $origin);
        $this->getWfoHistoryService()->record(
            self::HISTORY_ENTITY,
            $assignment->getId(),
            $employee->getEmpNumber(),
            $action,
            $old,
            $new,
            $bulkAssignmentId
        );
        return $assignment;
    }

    /**
     * Gives each employee the policy the assignment rules chose for them, as one bulk run (filters
     * ASSIGNMENT_RULES_FILTERS). The caller's own record, employees the assignment is invalid for and employees whose
     * setup is locked by another request are skipped and reported. The assigned employees are evaluated once, at
     * the end.
     * @param array<int, array{policyId: ?int, ruleId: ?int, effectiveFrom?: DateTimeInterface,
     *     replaceIds?: int[], assign?: bool}> $choices by employee number; a null ruleId means the default
     *     policy; effectiveFrom (default: the run's date) is when that employee's assignment starts; replaceIds are
     *     later assignments the rules made, deleted first (re-checked under the lock: one changed by hand since
     *     skips the employee); assign false: only those are deleted, and nothing is assigned or counted
     * @param array{empNumber: int, name: string, reason: string}[] $skipped employees the caller skipped
     * @return array{
     *     bulkAssignment: WfoBulkAssignment,
     *     assigned: WfoAssignment[],
     *     skipped: array{empNumber: int, name: string, reason: string}[]
     * }
     */
    public function assignByRules(array $choices, DateTimeInterface $effectiveFrom, array $skipped): array
    {
        $choices = array_map(
            fn (array $choice) => [
                'policyId' => $choice['policyId'],
                'origin' => $this->getRuleOrigin($choice['ruleId']),
                'effectiveFrom' => $choice['effectiveFrom'] ?? null,
                'replaceIds' => $choice['replaceIds'] ?? [],
                'assign' => $choice['assign'] ?? true,
            ],
            $choices
        );
        return $this->runBulk(self::ASSIGNMENT_RULES_FILTERS, $choices, $effectiveFrom, $skipped);
    }

    /**
     * Checks assignments starting on the date by the rules of assign(), for many employees at once: each policy's
     * version and the go-live date are read once, not per employee.
     *
     * @return callable(?int $policyId, ?int $previousPolicyId, bool $first, ?string $joinedDate): ?string
     *     why the assignment can't start on the date, or null when it can. $policyId null = Exempt;
     *     $previousPolicyId: the policy in force the day before (null for Exempt or none); $first: no assignment is
     *     in force the day before; $joinedDate: Y-m-d
     */
    public function getEffectiveFromCheck(DateTimeInterface $effectiveFrom): callable
    {
        $date = new DateTime($effectiveFrom->format('Y-m-d'));
        $day = $date->format('Y-m-d');
        $goLive = $this->getWfoSettingsService()->getGoLiveDate();
        $goLiveDay = $goLive === null ? null : $goLive->format('Y-m-d');
        $periods = [];
        $periodOn = function (int $policyId) use ($date, &$periods): ?string {
            if (!array_key_exists($policyId, $periods)) {
                $version = $this->getPolicyService()->getWfoPolicyDao()->getPolicyVersionOn($policyId, $date);
                $periods[$policyId] = $version === null ? null : $version->getPeriod();
            }
            return $periods[$policyId];
        };

        return function (?int $policyId, ?int $previousPolicyId, bool $first, ?string $joinedDate) use (
            $date,
            $day,
            $goLiveDay,
            $periodOn
        ): ?string {
            if ($policyId === null) {
                // Exempt has no period of its own: it must not split the period of the policy it replaces
                $leaving = $previousPolicyId === null ? null : $periodOn($previousPolicyId);
                return $leaving !== null && !WfoPeriod::isPeriodStart($leaving, $date)
                    ? self::EXEMPT_SPLIT_MESSAGE
                    : null;
            }
            $period = $periodOn($policyId);
            if ($period === null) {
                return self::NO_VERSION_MESSAGE;
            }
            if (WfoPeriod::isPeriodStart($period, $date)) {
                return null;
            }
            // An employee's first assignment may also start on their joined date or the go-live date
            if ($first && ($day === $joinedDate || $day === $goLiveDay)) {
                return null;
            }
            return self::PERIOD_START_MESSAGE;
        };
    }

    /**
     * Deletes a later assignment of the employee that the assignment rules made, audited (in the run, when given).
     * Checked again under the lock: one that is gone, someone else's, or changed by hand since the preview stops
     * the employee (the caller skips them and nothing of theirs is saved).
     * @throws ForbiddenException
     */
    private function deleteRuleMadeAssignment(Employee $employee, int $assignmentId, ?int $bulkAssignmentId): void
    {
        $dao = $this->getWfoEmployeeSetupDao();
        $assignment = $dao->getAssignmentById($assignmentId);
        $source = $assignment === null ? null : ($this->getWfoAssignmentRuleDao()->getAssignmentSources([$assignmentId])[$assignmentId] ?? null);
        if ($assignment === null || $assignment->getEmployee()->getEmpNumber() !== $employee->getEmpNumber()
            || !in_array($source, [self::SOURCE_RULE, self::SOURCE_DEFAULT], true)) {
            throw new ForbiddenException(sprintf(
                AssignmentRuleService::LATER_ASSIGNMENT_MESSAGE,
                $assignment === null ? '?' : $assignment->getEffectiveFrom()->format('Y-m-d')
            ));
        }
        $snapshot = $this->getSnapshot($assignment);
        $dao->deleteAssignment($assignment);
        $this->getWfoHistoryService()->record(
            self::HISTORY_ENTITY,
            $assignmentId,
            $employee->getEmpNumber(),
            WfoHistory::ACTION_DELETE,
            $snapshot,
            null,
            $bulkAssignmentId
        );
    }

    /**
     * @param int|null $ruleId the rule that chose the policy; null for the default policy
     */
    private function getRuleOrigin(?int $ruleId): array
    {
        return $ruleId === null
            ? ['source' => self::SOURCE_DEFAULT]
            : ['source' => self::SOURCE_RULE, 'ruleId' => $ruleId];
    }

    /**
     * Records a run and assigns each employee their policy (see assignByRules()). Runs of the bulk assign form, which
     * the rules replaced, also had a policy and filters; they stay viewable.
     * @param array<int, array{policyId: ?int, origin: array}> $choices by employee number
     * @param array{empNumber: int, name: string, reason: string}[] $skipped employees skipped already
     */
    private function runBulk(
        array $filters,
        array $choices,
        DateTimeInterface $effectiveFrom,
        array $skipped
    ): array {
        $run = new WfoBulkAssignment();
        $run->setEffectiveFrom(new DateTime($effectiveFrom->format('Y-m-d')));
        $run->setFilters($filters);
        $run->setCreatedBy($this->getUserReference());
        $run->setCreatedAt($this->getWfoClock()->nowUtc());
        $this->getWfoBulkAssignmentDao()->saveBulkAssignment($run);

        $assigned = [];
        $changed = [];
        foreach ($choices as $empNumber => $choice) {
            try {
                $assignment = $this->assignWithoutEvaluating(
                    $empNumber,
                    $choice['policyId'],
                    // Apply Rules may start an employee later: on their policy's first version
                    $choice['effectiveFrom'] ?? $effectiveFrom,
                    $run->getId(),
                    $choice['origin'],
                    $choice['replaceIds'] ?? [],
                    $choice['assign'] ?? true
                );
                if ($assignment !== null) {
                    $assigned[] = $assignment;
                }
                $changed[] = $empNumber;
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
        $this->evaluateAfterWrite($changed);
        return ['bulkAssignment' => $run, 'assigned' => $assigned, 'skipped' => $skipped];
    }

    private function getActivePolicy(int $policyId, string $paramName = 'policyId'): WfoPolicy
    {
        $policy = $this->getPolicyService()->getWfoPolicyDao()->getPolicyById($policyId);
        if ($policy === null || !$policy->isActive()) {
            throw $this->invalidParam($paramName, self::INACTIVE_POLICY_MESSAGE);
        }
        return $policy;
    }

    private function assertValidEffectiveFrom(Employee $employee, ?WfoPolicy $policy, DateTime $date): void
    {
        $previous = $this->getWfoEmployeeSetupDao()
            ->getAssignmentOn($employee->getEmpNumber(), (clone $date)->modify('-1 day'));
        $error = $this->getEffectiveFromCheck($date)(
            $policy?->getId(),
            $previous?->getPolicy()?->getId(),
            $previous === null,
            $employee->getJoinedDate()?->format('Y-m-d')
        );
        if ($error !== null) {
            throw $this->invalidParam('effectiveFrom', $error);
        }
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
        // None in a console command (e.g. an LDAP sync)
        if (!$this->getContainer()->has(Services::AUTH_USER)) {
            return null;
        }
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
