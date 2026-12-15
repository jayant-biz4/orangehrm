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

use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\EmploymentStatus;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Wfo\Dao\WfoAssignmentRuleDao;
use OrangeHRM\Wfo\Evaluation\AssignmentRuleMatcher;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 *
 * Assignment rules: the first rule by sort order that matches an employee gives their policy; when none matches,
 * the default policy setting ("Everyone else") does. Edited by Admin.
 */
class AssignmentRuleService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use PolicyServiceTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'assignment_rule';
    public const JOB_TITLE_MODES = [
        WfoAssignmentRule::JOB_TITLES_ANY,
        WfoAssignmentRule::JOB_TITLES_ONLY,
        WfoAssignmentRule::JOB_TITLES_EXCEPT,
    ];

    /**
     * The id lists of a rule, and the entity each id must exist in
     */
    private const ID_LISTS = [
        'subunitIds' => Subunit::class,
        'jobTitleIds' => JobTitle::class,
        'locationIds' => Location::class,
        'empStatusIds' => EmploymentStatus::class,
    ];

    private ?WfoAssignmentRuleDao $wfoAssignmentRuleDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?AssignmentRuleMatcher $assignmentRuleMatcher = null;

    public function getWfoAssignmentRuleDao(): WfoAssignmentRuleDao
    {
        return $this->wfoAssignmentRuleDao ??= new WfoAssignmentRuleDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    public function getAssignmentRuleMatcher(): AssignmentRuleMatcher
    {
        return $this->assignmentRuleMatcher ??= new AssignmentRuleMatcher();
    }

    /**
     * @return WfoAssignmentRule[] by sort order
     */
    public function getRules(): array
    {
        return $this->getWfoAssignmentRuleDao()->getRules();
    }

    /**
     * How many current employees each rule decides: an employee counts only for the first rule that matches
     * @return array<int, int> by rule id, in rule order
     */
    public function getMatchCounts(): array
    {
        $dao = $this->getWfoAssignmentRuleDao();
        $rules = $dao->getRules();
        $counts = [];
        foreach ($rules as $rule) {
            $counts[$rule->getId()] = 0;
        }
        if ($rules === []) {
            return $counts;
        }
        $subunits = $dao->getSubunitBounds();
        foreach ($dao->getEmployeeFacts() as $facts) {
            $rule = $this->getAssignmentRuleMatcher()->match($rules, $facts, $subunits);
            if ($rule !== null) {
                $counts[$rule->getId()]++;
            }
        }
        return $counts;
    }

    /**
     * What the rules give the employee, else the default policy setting. decided is false when no rule matches and
     * no default is set; a null policy that is decided means Exempt.
     *
     * @return array{decided: bool, policy: ?WfoPolicy, rule: ?WfoAssignmentRule}
     * @throws RecordNotFoundException
     */
    public function getPolicyFor(int $empNumber): array
    {
        $dao = $this->getWfoAssignmentRuleDao();
        $facts = $dao->getEmployeeFacts($empNumber)[$empNumber] ?? throw new RecordNotFoundException();
        $rule = $this->getAssignmentRuleMatcher()->match($dao->getRules(), $facts, $dao->getSubunitBounds());
        if ($rule !== null) {
            return ['decided' => true, 'policy' => $rule->getPolicy(), 'rule' => $rule];
        }
        $default = $this->getPolicyService()->getDefaultPolicy();
        return ['decided' => $default['set'], 'policy' => $default['policy'], 'rule' => null];
    }

    /**
     * Adds the rule last
     * @param array{policyId: ?int, subunitIds: int[], includeChildren: bool, jobTitleMode: string,
     *     jobTitleIds: int[], locationIds: int[], empStatusIds: int[]} $values
     * @throws InvalidParamException
     */
    public function createRule(array $values): WfoAssignmentRule
    {
        $rule = new WfoAssignmentRule();
        $this->apply($rule, $values, $this->getChosenPolicy($values['policyId'], null));
        $rule->setCreatedAt($this->getWfoClock()->nowUtc());
        $rule->setCreatedBy($this->getUserReference());
        $this->inTransaction(function () use ($rule): void {
            $dao = $this->getWfoAssignmentRuleDao();
            $rule->setSortOrder($dao->getMaxSortOrder() + 1);
            $dao->saveRule($rule);
            $this->record($rule->getId(), WfoHistory::ACTION_CREATE, null, $this->getSnapshot($rule));
        });
        return $rule;
    }

    /**
     * Keeps the sort order. An inactive policy the rule already has may stay; a changed policy must be active.
     * @param array $values see createRule()
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function updateRule(int $id, array $values): WfoAssignmentRule
    {
        $rule = $this->getWfoAssignmentRuleDao()->getRuleById($id) ?? throw new RecordNotFoundException();
        $policy = $this->getChosenPolicy($values['policyId'], $rule->getPolicy());
        $old = $this->getSnapshot($rule);
        $this->apply($rule, $values, $policy);
        $rule->setUpdatedAt($this->getWfoClock()->nowUtc());
        $rule->setUpdatedBy($this->getUserReference());
        $this->inTransaction(function () use ($rule, $old): void {
            $this->getWfoAssignmentRuleDao()->saveRule($rule);
            $this->record($rule->getId(), WfoHistory::ACTION_UPDATE, $old, $this->getSnapshot($rule));
        });
        return $rule;
    }

    /**
     * Deletes all or none
     * @param int[] $ids
     * @throws RecordNotFoundException
     */
    public function deleteRules(array $ids): void
    {
        $dao = $this->getWfoAssignmentRuleDao();
        $rules = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $rules[] = $dao->getRuleById($id) ?? throw new RecordNotFoundException();
        }
        if ($rules === []) {
            throw new RecordNotFoundException();
        }
        $this->inTransaction(function () use ($dao, $rules): void {
            foreach ($rules as $rule) {
                $id = $rule->getId();
                $snapshot = $this->getSnapshot($rule);
                $dao->deleteRule($rule);
                $this->record($id, WfoHistory::ACTION_DELETE, $snapshot, null);
            }
        });
    }

    /**
     * Renumbers the rules 1..n in the order given, which must name every rule once
     * @param int[] $ids
     * @return WfoAssignmentRule[] in the new order
     * @throws InvalidParamException
     */
    public function reorder(array $ids): array
    {
        $ids = array_map('intval', $ids);
        $rulesById = [];
        foreach ($this->getRules() as $rule) {
            $rulesById[$rule->getId()] = $rule;
        }
        $sortedIds = $ids;
        sort($sortedIds);
        $ruleIds = array_keys($rulesById);
        sort($ruleIds);
        if ($sortedIds !== $ruleIds) {
            throw $this->invalidParam('ids', 'Send every assignment rule once');
        }

        $rules = array_map(fn (int $id) => $rulesById[$id], $ids);
        $this->inTransaction(function () use ($rules): void {
            $now = $this->getWfoClock()->nowUtc();
            foreach ($rules as $index => $rule) {
                $sortOrder = $index + 1;
                if ($rule->getSortOrder() === $sortOrder) {
                    continue;
                }
                $old = ['sortOrder' => $rule->getSortOrder()];
                $rule->setSortOrder($sortOrder);
                $rule->setUpdatedAt($now);
                $rule->setUpdatedBy($this->getUserReference());
                $this->getWfoAssignmentRuleDao()->saveRule($rule);
                $this->record($rule->getId(), WfoHistory::ACTION_UPDATE, $old, ['sortOrder' => $sortOrder]);
            }
        });
        return $rules;
    }

    /**
     * @param WfoPolicy|null $current the rule's policy now; it may stay even if inactive
     * @throws InvalidParamException
     */
    private function getChosenPolicy(?int $policyId, ?WfoPolicy $current): ?WfoPolicy
    {
        if ($policyId === null) {
            return null;
        }
        if ($current !== null && $current->getId() === $policyId) {
            return $current;
        }
        $policy = $this->getPolicyService()->getWfoPolicyDao()->getPolicyById($policyId);
        if ($policy === null || !$policy->isActive()) {
            throw $this->invalidParam('policyId', 'The policy must exist and be active');
        }
        return $policy;
    }

    /**
     * Validates the values, then sets them. Ids are stored as unique ints: the matcher compares them strictly.
     * @throws InvalidParamException
     */
    private function apply(WfoAssignmentRule $rule, array $values, ?WfoPolicy $policy): void
    {
        $mode = $values['jobTitleMode'];
        if (!in_array($mode, self::JOB_TITLE_MODES, true)) {
            throw $this->invalidParam('jobTitleMode', 'Unknown job title mode');
        }
        $lists = [];
        foreach (self::ID_LISTS as $key => $entityClass) {
            $ids = array_values(array_unique(array_map('intval', $values[$key])));
            if ($key === 'jobTitleIds' && $mode === WfoAssignmentRule::JOB_TITLES_ANY) {
                $ids = [];
            }
            $missing = array_diff($ids, $this->getWfoAssignmentRuleDao()->getExistingIds($entityClass, $ids));
            if ($missing !== []) {
                throw $this->invalidParam($key, 'No such record: ' . implode(', ', $missing));
            }
            $lists[$key] = $ids;
        }
        if ($mode !== WfoAssignmentRule::JOB_TITLES_ANY && $lists['jobTitleIds'] === []) {
            throw $this->invalidParam('jobTitleIds', 'Choose at least one job title');
        }

        $rule->setPolicy($policy);
        $rule->setSubunitIds($lists['subunitIds']);
        $rule->setIncludeChildren($values['includeChildren']);
        $rule->setJobTitleMode($mode);
        $rule->setJobTitleIds($lists['jobTitleIds']);
        $rule->setLocationIds($lists['locationIds']);
        $rule->setEmpStatusIds($lists['empStatusIds']);
    }

    private function getSnapshot(WfoAssignmentRule $rule): array
    {
        return [
            'sortOrder' => $rule->getSortOrder(),
            'policyId' => $rule->getPolicy() === null ? null : $rule->getPolicy()->getId(),
            'subunitIds' => $rule->getSubunitIds(),
            'includeChildren' => $rule->isIncludeChildren(),
            'jobTitleMode' => $rule->getJobTitleMode(),
            'jobTitleIds' => $rule->getJobTitleIds(),
            'locationIds' => $rule->getLocationIds(),
            'empStatusIds' => $rule->getEmpStatusIds(),
        ];
    }

    private function record(int $id, string $action, ?array $old, ?array $new): void
    {
        $this->getWfoHistoryService()->record(self::HISTORY_ENTITY, $id, null, $action, $old, $new);
    }

    private function inTransaction(callable $fn): void
    {
        $this->beginTransaction();
        try {
            $fn();
            $this->commitTransaction();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    private function getUserReference(): ?User
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }

    private function invalidParam(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
    }
}
