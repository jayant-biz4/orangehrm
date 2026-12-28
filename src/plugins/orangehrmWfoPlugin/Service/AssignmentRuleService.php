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

use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Wfo\Dao\WfoAssignmentRuleDao;
use OrangeHRM\Wfo\Evaluation\AssignmentRuleMatcher;
use OrangeHRM\Wfo\Traits\Service\AssignmentServiceTrait;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 *
 * Assignment rules: the first rule by sort order that matches an employee gives their policy; when none matches,
 * the default policy setting ("Everyone else") does. Edited by Admin and WfoHr; previewed and applied to current
 * employees by WfoHr.
 */
class AssignmentRuleService
{
    use AssignmentServiceTrait;
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use PolicyServiceTrait;
    use WfoClockTrait;

    public const HISTORY_ENTITY = 'assignment_rule';
    public const LATER_ASSIGNMENT_MESSAGE = 'Has a later assignment, from %s';
    public const MAX_NAMED_EMPLOYEES = 500;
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
     * How many current employees no rule matches, so the default policy ("Everyone else") decides for them;
     * null while no default is set
     */
    public function getDefaultMatchCount(): ?int
    {
        if (!$this->getPolicyService()->getDefaultPolicy()['set']) {
            return null;
        }
        $dao = $this->getWfoAssignmentRuleDao();
        $rules = $dao->getRules();
        $subunits = $dao->getSubunitBounds();
        $count = 0;
        foreach ($dao->getEmployeeFacts() as $facts) {
            if ($this->getAssignmentRuleMatcher()->match($rules, $facts, $subunits) === null) {
                $count++;
            }
        }
        return $count;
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
     * What the rules give every current employee, else the default policy setting, in bulk (rules, sub-units and
     * employee facts are loaded once). An employee the rules decide nothing for is left out; a null policy id
     * is Exempt.
     *
     * @return array<int, int|null> policy id by employee number
     */
    public function getExpectedPolicyIds(): array
    {
        return array_map(
            fn (array $outcome) => $outcome['policy'] === null ? null : $outcome['policy']->getId(),
            $this->getExpectedOutcomes()
        );
    }

    /**
     * As getExpectedPolicyIds(), with the deciding rule: null when the default policy setting decides
     *
     * @return array<int, array{policy: ?WfoPolicy, rule: ?WfoAssignmentRule}> by employee number
     */
    public function getExpectedOutcomes(): array
    {
        $dao = $this->getWfoAssignmentRuleDao();
        $rules = $dao->getRules();
        $subunits = $dao->getSubunitBounds();
        $default = $this->getPolicyService()->getDefaultPolicy();
        $expected = [];
        foreach ($dao->getEmployeeFacts() as $empNumber => $facts) {
            $rule = $this->getAssignmentRuleMatcher()->match($rules, $facts, $subunits);
            if ($rule === null && !$default['set']) {
                continue;
            }
            $expected[$empNumber] = [
                'policy' => $rule === null ? $default['policy'] : $rule->getPolicy(),
                'rule' => $rule,
            ];
        }
        return $expected;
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
     * What applying the rules from the date would change. Each current employee's assignment in force on the date is
     * compared with what the rules give; the employees who would change are listed (by name), and those who stay
     * as they are under `unchanged`. An employee is left as they are when the rules give nothing. The caller's own record, an employee with an assignment after
     * the date, a rule's inactive policy and an employee whose new assignment can't start on the date (the rules of
     * AssignmentService::assign()) are skipped, with the reason. Bulk loaded: no query per employee.
     * When the date is before the first version of the policy the rules give, the employee starts on that version
     * instead (effectiveFrom per row). An assignment dated after the chosen date is never overwritten: the employee
     * is skipped, unless it is already that policy from its start (unchanged).
     *
     * @return array{
     *     counts: array{total: int, changing: int, unchanged: int, skipped: int},
     *     employees: array{empNumber: int, employeeId: ?string, name: string, subunit: ?string, jobTitle: ?string,
     *         currentPolicy: ?array, newPolicy: array, rule: ?array, effectiveFrom: string}[],
     *     unchanged: array{empNumber: int, employeeId: ?string, name: string, subunit: ?string, jobTitle: ?string,
     *         currentPolicy: ?array, newPolicy: ?array, rule: ?array, effectiveFrom: string}[],
     *     skipped: array{empNumber: int, name: string, reason: string}[]
     * } a policy is {id, name}, with a null id and name for Exempt; currentPolicy is null when there is no
     *     assignment; rule is {id, sortOrder}, null for the default policy ("Everyone else");
     *     unchanged lists the employees counted as unchanged, newPolicy is null where the rules decide nothing
     */
    public function preview(DateTimeInterface $from): array
    {
        $date = $from->format('Y-m-d');
        $dao = $this->getWfoAssignmentRuleDao();
        $rules = $dao->getRules();
        $subunits = $dao->getSubunitBounds();
        $facts = $dao->getEmployeeFacts();
        $assignments = $dao->getCurrentAssignments();
        $default = $this->getPolicyService()->getDefaultPolicy();
        $ownEmpNumber = $this->getAuthUser()->getEmpNumber();
        // One check per start date: an employee starts on the policy's first version when that is later
        $checks = [];
        $firstVersions = [];
        $firstVersionOf = function (int $policyId) use (&$firstVersions): ?string {
            if (!array_key_exists($policyId, $firstVersions)) {
                $versions = $this->getPolicyService()->getWfoPolicyDao()->getPolicyVersions($policyId);
                $first = end($versions);
                $firstVersions[$policyId] = $first === false ? null : $first->getEffectiveFrom()->format('Y-m-d');
            }
            return $firstVersions[$policyId];
        };

        // How the assignments after the date were made: those the rules made may be replaced
        $laterIds = [];
        foreach ($assignments as $rows) {
            foreach ($rows as $assignment) {
                if ($assignment['date'] > $date) {
                    $laterIds[] = $assignment['id'];
                }
            }
        }
        $sources = $dao->getAssignmentSources($laterIds);
        $madeByRules = fn (array $assignment) => in_array(
            $sources[$assignment['id']] ?? null,
            [AssignmentService::SOURCE_RULE, AssignmentService::SOURCE_DEFAULT],
            true
        );

        $employees = [];
        $skipped = [];
        $unchanged = [];
        $replaceIdsByEmp = [];
        $details = $dao->getCurrentEmployeeDetails();
        foreach ($details as $empNumber => $employee) {
            $rule = $this->getAssignmentRuleMatcher()->match($rules, $facts[$empNumber], $subunits);
            $row = [
                'empNumber' => $empNumber,
                'employeeId' => $employee['employeeId'],
                'name' => $employee['name'],
                'subunit' => $employee['subunit'],
                'jobTitle' => $employee['jobTitle'],
            ];
            if ($rule === null && !$default['set']) {
                $current = null;
                foreach ($assignments[$empNumber] ?? [] as $assignment) {
                    if ($assignment['date'] <= $date) {
                        $current = $assignment;
                    }
                }
                // The rules decide nothing: no new policy
                $unchanged[] = $row + [
                    'currentPolicy' => $current === null
                        ? null
                        : ['id' => $current['policyId'], 'name' => $current['policyName']],
                    'newPolicy' => null,
                    'rule' => null,
                    'effectiveFrom' => $date,
                    'replaces' => [],
                ];
                continue;
            }
            $policy = $rule === null ? $default['policy'] : $rule->getPolicy();
            $policyId = $policy === null ? null : $policy->getId();
            $start = $date;
            $firstVersion = $policyId === null ? null : $firstVersionOf($policyId);
            if ($firstVersion !== null && $firstVersion > $start) {
                $start = $firstVersion;
            }
            // current: in force on the chosen date ("Now"); later: the first one after it. Assignments after the date
            // that the rules made are replaced; one set by hand is never overwritten, even when the start moves past
            // it. previous: the one before the start that stays (what the check sees as replaced).
            $current = null;
            $later = null;
            $last = null;
            $laters = [];
            foreach ($assignments[$empNumber] ?? [] as $assignment) {
                if ($assignment['date'] <= $date) {
                    $current = $assignment;
                } else {
                    $later ??= $assignment;
                    $laters[] = $assignment;
                }
                $last = $assignment;
            }
            $replaceable = $laters !== [] && count(array_filter($laters, $madeByRules)) === count($laters);
            $previous = null;
            foreach ($assignments[$empNumber] ?? [] as $assignment) {
                if ($assignment['date'] < $start && ($assignment['date'] <= $date || !$replaceable)) {
                    $previous = $assignment;
                }
            }
            $replaceIds = $replaceable ? array_column($laters, 'id') : [];
            $replaces = $replaceable ? array_map(
                fn (array $assignment) => [
                    'date' => $assignment['date'],
                    'policy' => ['id' => $assignment['policyId'], 'name' => $assignment['policyName']],
                ],
                $laters
            ) : [];
            $row += [
                'currentPolicy' => $current === null
                    ? null
                    : ['id' => $current['policyId'], 'name' => $current['policyName']],
                'newPolicy' => ['id' => $policyId, 'name' => $policy === null ? null : $policy->getName()],
                'rule' => $rule === null ? null : ['id' => $rule->getId(), 'sortOrder' => $rule->getSortOrder()],
                'effectiveFrom' => $start,
            ];
            $alreadyOnIt = $current !== null && $current['policyId'] === $policyId;
            // Already planned onto this policy from its start, with nothing after
            $plannedFromStart = $later !== null && $later === $last && $later['date'] === $start
                && $later['policyId'] === $policyId;
            // On the right policy, but the rules had planned a different one later: only that is removed
            $removesOnly = $alreadyOnIt && $replaceable
                && array_filter($laters, fn (array $assignment) => $assignment['policyId'] !== $policyId) !== [];
            // A future joiner whose automatic policy already is the rules' one
            $joinerOnIt = $current === null && $replaceable
                && $employee['joinedDate'] !== null && $employee['joinedDate'] > $date
                && array_filter($laters, fn (array $assignment) => $assignment['policyId'] !== $policyId) === [];
            if (($alreadyOnIt && !$removesOnly) || $plannedFromStart || $joinerOnIt) {
                $unchanged[] = $row + ['replaces' => []];
                continue;
            }
            $row += ['replaces' => $replaces];
            $replaceIdsByEmp[$empNumber] = $replaceIds;
            if ($removesOnly) {
                if ($empNumber === $ownEmpNumber) {
                    $skipped[] = [
                        'empNumber' => $empNumber,
                        'name' => $employee['name'],
                        'reason' => AssignmentService::SELF_CHANGE_MESSAGE,
                    ];
                } else {
                    $employees[] = $row;
                }
                continue;
            }

            $reason = null;
            if ($empNumber === $ownEmpNumber) {
                $reason = AssignmentService::SELF_CHANGE_MESSAGE;
            } elseif ($later !== null && !$replaceable) {
                $handSet = array_values(array_filter($laters, fn (array $assignment) => !$madeByRules($assignment)));
                $reason = sprintf(self::LATER_ASSIGNMENT_MESSAGE, $handSet[0]['date']);
            } elseif ($policy !== null && !$policy->isActive()) {
                $reason = AssignmentService::INACTIVE_POLICY_MESSAGE;
            } else {
                // The assignment starting on the date, if any, is replaced: the one before it is what's left
                $checks[$start] ??= $this->getAssignmentService()->getEffectiveFromCheck(new DateTime($start));
                $reason = $checks[$start](
                    $policyId,
                    $previous === null ? null : $previous['policyId'],
                    $previous === null,
                    $employee['joinedDate']
                );
            }
            if ($reason !== null) {
                $skipped[] = ['empNumber' => $empNumber, 'name' => $employee['name'], 'reason' => $reason];
                continue;
            }
            $employees[] = $row;
        }

        return [
            'counts' => [
                'total' => count($details),
                'changing' => count($employees),
                'unchanged' => count($unchanged),
                'skipped' => count($skipped),
            ],
            'employees' => $employees,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            // Internal, for apply(): the ids of the later assignments each changing employee's run deletes
            'replaceIds' => $replaceIdsByEmp,
        ];
    }

    /**
     * Assigns what preview() lists, as one bulk run through AssignmentService (validation, lock, history), and
     * evaluates the assigned employees once, at the end. The employees preview() skips are skipped here too.
     *
     * @return array see AssignmentService::assignByRules()
     */
    public function apply(DateTimeInterface $from): array
    {
        $preview = $this->preview($from);
        $choices = [];
        foreach ($preview['employees'] as $employee) {
            $choices[$employee['empNumber']] = [
                'policyId' => $employee['newPolicy']['id'],
                'ruleId' => $employee['rule'] === null ? null : $employee['rule']['id'],
                'effectiveFrom' => new DateTime($employee['effectiveFrom']),
                'replaceIds' => $preview['replaceIds'][$employee['empNumber']] ?? [],
                // On the right policy already: the rules' later assignments are removed, nothing is added
                'assign' => !($employee['currentPolicy'] !== null
                    && $employee['currentPolicy']['id'] === $employee['newPolicy']['id']),
            ];
        }
        return $this->getAssignmentService()->assignByRules($choices, $from, $preview['skipped']);
    }

    /**
     * Name and past-employee flag of the employees that exist, by employee number
     * @param int[] $empNumbers
     * @return array<int, array{name: string, isPastEmployee: bool}>
     */
    public function getEmployeeSummaries(array $empNumbers): array
    {
        return $this->getWfoAssignmentRuleDao()->getEmployeeSummaries($empNumbers);
    }

    /**
     * Adds the rule last. empNumbers null: an organisation rule; a list: a rule naming those employees only
     * @param array{policyId: ?int, subunitIds: int[], includeChildren: bool, jobTitleMode: string,
     *     jobTitleIds: int[], locationIds: int[], empNumbers?: ?int[]} $values
     * @throws InvalidParamException
     */
    public function createRule(array $values): WfoAssignmentRule
    {
        $rule = new WfoAssignmentRule();
        $this->setValues($rule, $values, $this->getChosenPolicy($values['policyId'], null));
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
     * Without an empNumbers key the rule keeps its names (or stays an organisation rule).
     * @param array $values see createRule()
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function updateRule(int $id, array $values): WfoAssignmentRule
    {
        $rule = $this->getWfoAssignmentRuleDao()->getRuleById($id) ?? throw new RecordNotFoundException();
        $policy = $this->getChosenPolicy($values['policyId'], $rule->getPolicy());
        if (!array_key_exists('empNumbers', $values)) {
            $values['empNumbers'] = $rule->getEmpNumbers();
        }
        $old = $this->getSnapshot($rule);
        $this->setValues($rule, $values, $policy);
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
    private function setValues(WfoAssignmentRule $rule, array $values, ?WfoPolicy $policy): void
    {
        $empNumbers = $values['empNumbers'] ?? null;
        if ($empNumbers !== null) {
            $this->setNamedValues($rule, $values, array_values(array_unique(array_map('intval', $empNumbers))));
            $rule->setPolicy($policy);
            return;
        }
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
        $rule->setEmpNumbers(null);
    }

    /**
     * A named rule has no organisation criteria. Every employee must exist; one not already on the rule must be
     * current; the caller can't name themselves.
     * @param int[] $empNumbers unique
     * @throws InvalidParamException
     */
    private function setNamedValues(WfoAssignmentRule $rule, array $values, array $empNumbers): void
    {
        if ($values['jobTitleMode'] !== WfoAssignmentRule::JOB_TITLES_ANY) {
            throw $this->invalidParam('jobTitleMode', 'A rule that names employees has no other criteria');
        }
        foreach (array_keys(self::ID_LISTS) as $key) {
            if (($values[$key] ?? []) !== []) {
                throw $this->invalidParam($key, 'A rule that names employees has no other criteria');
            }
        }
        if ($empNumbers === []) {
            throw $this->invalidParam('empNumbers', 'Choose at least one employee');
        }
        if (count($empNumbers) > self::MAX_NAMED_EMPLOYEES) {
            throw $this->invalidParam('empNumbers', 'At most ' . self::MAX_NAMED_EMPLOYEES . ' employees');
        }
        $ownEmpNumber = $this->getAuthUser()->getEmpNumber();
        if ($ownEmpNumber !== null && in_array($ownEmpNumber, $empNumbers, true)) {
            throw $this->invalidParam('empNumbers', "You can't name yourself in a rule");
        }
        $summaries = $this->getEmployeeSummaries($empNumbers);
        $missing = array_diff($empNumbers, array_keys($summaries));
        if ($missing !== []) {
            throw $this->invalidParam('empNumbers', 'No such record: ' . implode(', ', $missing));
        }
        $already = $rule->getEmpNumbers() ?? [];
        $past = array_filter(
            $empNumbers,
            fn (int $empNumber) => $summaries[$empNumber]['isPastEmployee'] && !in_array($empNumber, $already, true)
        );
        if ($past !== []) {
            throw $this->invalidParam('empNumbers', 'Only current employees can be added: ' . implode(', ', $past));
        }

        $rule->setSubunitIds([]);
        $rule->setIncludeChildren(true);
        $rule->setJobTitleMode(WfoAssignmentRule::JOB_TITLES_ANY);
        $rule->setJobTitleIds([]);
        $rule->setLocationIds([]);
        $rule->setEmpNumbers($empNumbers);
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
            'empNumbers' => $rule->getEmpNumbers(),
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
