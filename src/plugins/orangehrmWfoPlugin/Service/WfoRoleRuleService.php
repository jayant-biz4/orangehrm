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
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Wfo\Dao\WfoRoleRuleDao;
use OrangeHRM\Wfo\Dto\WfoRoleRuleSearchFilterParams;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;
use RuntimeException;
use Throwable;

/**
 * Who may change role rules:
 * - HR rules: a WfoHr user, or an Admin only while no active user resolves to WfoHr (bootstrap)
 * - VIEWER and PLANNER rules: Admin only
 * The last HR rule can't be deleted, so the HR team can't be emptied and the Admin bootstrap reopened.
 */
class WfoRoleRuleService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use WfoClockTrait;
    use WfoRoleResolverTrait;

    public const HISTORY_ENTITY = 'role_rule';
    public const ADMIN_ROLE_NAME = 'Admin';
    public const LOCK_FAILED_MESSAGE = 'Role rules are being changed by another request, try again';

    private ?WfoRoleRuleDao $wfoRoleRuleDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;

    public function getWfoRoleRuleDao(): WfoRoleRuleDao
    {
        return $this->wfoRoleRuleDao ??= new WfoRoleRuleDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    /**
     * @return array[] see WfoRoleRuleDao::getRoleRuleRows
     */
    public function getRoleRuleRows(WfoRoleRuleSearchFilterParams $filterParams): array
    {
        return $this->getWfoRoleRuleDao()->getRoleRuleRows($filterParams);
    }

    public function getRoleRuleRowCount(WfoRoleRuleSearchFilterParams $filterParams): int
    {
        return $this->getWfoRoleRuleDao()->getRoleRuleRowCount($filterParams);
    }

    public function getRoleRuleRow(int $id): ?array
    {
        return $this->getWfoRoleRuleDao()->getRoleRuleRow($id);
    }

    /**
     * @param string $role WfoRoleRule::ROLE_*
     * @param string $ruleType WfoRoleRule::RULE_TYPE_*
     * @throws ForbiddenException|InvalidParamException
     */
    public function addRule(string $role, string $ruleType, int $refId): WfoRoleRule
    {
        return $this->inLockedTransaction(function () use ($role, $ruleType, $refId): WfoRoleRule {
            $dao = $this->getWfoRoleRuleDao();
            if ($role === WfoRoleRule::ROLE_HR) {
                if (!$this->canManageHrRules()) {
                    throw new ForbiddenException();
                }
            } elseif (!$this->isAdminCaller()) {
                throw new ForbiddenException();
            }

            if (!$dao->isValidRef($ruleType, $refId)) {
                throw $this->getInvalidParamException('refId', 'No such record for this rule type');
            }
            if ($ruleType === WfoRoleRule::RULE_TYPE_USER && $dao->isClientCredentialsUser($refId)) {
                throw $this->getInvalidParamException('refId', 'A service account user can not get a WFO role');
            }
            if ($dao->hasRoleRule($role, $ruleType, $refId)) {
                throw $this->getInvalidParamException('refId', 'This rule already exists');
            }

            $rule = new WfoRoleRule();
            $rule->setRole($role);
            $rule->setRuleType($ruleType);
            $rule->setRefId($refId);
            $rule->setCreatedAt($this->getWfoClock()->nowUtc());
            $rule->setCreatedBy($this->getReference(User::class, $this->getAuthUser()->getUserId()));
            $dao->saveRoleRule($rule);
            $this->getWfoHistoryService()->record(
                self::HISTORY_ENTITY,
                $rule->getId(),
                null,
                WfoHistory::ACTION_CREATE,
                null,
                $this->getSnapshot($rule)
            );
            return $rule;
        });
    }

    /**
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function deleteRule(int $id): void
    {
        $this->deleteRules([$id]);
    }

    /**
     * Deletes all or none
     * @param int[] $ids
     * @throws ForbiddenException|InvalidParamException|RecordNotFoundException
     */
    public function deleteRules(array $ids): void
    {
        $this->inLockedTransaction(function () use ($ids): void {
            $dao = $this->getWfoRoleRuleDao();
            $rules = $dao->getRoleRulesByIds($ids);
            if ($ids === [] || count($rules) !== count(array_unique($ids))) {
                throw new RecordNotFoundException();
            }
            $roles = array_map(fn (WfoRoleRule $rule) => $rule->getRole(), $rules);
            $hrRuleCount = count(array_keys($roles, WfoRoleRule::ROLE_HR, true));

            if ($hrRuleCount > 0) {
                // checked before the caller, so HR and Admin alike get 422 for the last HR rule
                if ($dao->getRoleRuleCount(WfoRoleRule::ROLE_HR) <= $hrRuleCount) {
                    throw $this->getInvalidParamException('ids', 'The last HR rule can not be deleted');
                }
                if (!$this->canManageHrRules()) {
                    throw new ForbiddenException();
                }
            }
            // Viewer and Planner rules are Admin's
            if (count($roles) > $hrRuleCount && !$this->isAdminCaller()) {
                throw new ForbiddenException();
            }

            foreach ($rules as $rule) {
                $id = $rule->getId();
                $snapshot = $this->getSnapshot($rule);
                $dao->deleteRoleRule($rule);
                $this->getWfoHistoryService()->record(
                    self::HISTORY_ENTITY,
                    $id,
                    null,
                    WfoHistory::ACTION_DELETE,
                    $snapshot,
                    null
                );
            }
        });
    }

    /**
     * Runs $fn in a transaction under the role rule lock. The resolver cache is cleared before (so role
     * checks read the rules as they are now) and after (so later checks see the change).
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function inLockedTransaction(callable $fn)
    {
        $dao = $this->getWfoRoleRuleDao();
        if (!$dao->acquireLock()) {
            throw new RuntimeException(self::LOCK_FAILED_MESSAGE);
        }
        try {
            $this->getWfoRoleResolver()->clearCache();
            $this->beginTransaction();
            try {
                $result = $fn();
                $this->commitTransaction();
            } catch (Throwable $e) {
                $this->rollBackTransaction();
                throw $e;
            }
            return $result;
        } finally {
            $this->getWfoRoleResolver()->clearCache();
            $dao->releaseLock();
        }
    }

    /**
     * Whether the caller is an Admin who may add HR rules because nobody active resolves to WfoHr yet
     */
    public function isHrBootstrapOpen(): bool
    {
        return $this->isAdminCaller()
            && !$this->getWfoRoleRuleDao()->hasActiveUserWithRole(WfoRoleRule::ROLE_HR);
    }

    /**
     * WfoHr, or Admin while nobody active resolves to WfoHr (Admin bootstrap: no HR rule, or none matching an
     * active user)
     */
    private function canManageHrRules(): bool
    {
        return $this->isHrCaller()
            || ($this->isAdminCaller() && !$this->getWfoRoleRuleDao()->hasActiveUserWithRole(WfoRoleRule::ROLE_HR));
    }

    private function isAdminCaller(): bool
    {
        return $this->getAuthUser()->getUserRoleName() === self::ADMIN_ROLE_NAME;
    }

    private function isHrCaller(): bool
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId !== null && $this->getWfoRoleResolver()->isHr($userId);
    }

    private function getSnapshot(WfoRoleRule $rule): array
    {
        return ['role' => $rule->getRole(), 'ruleType' => $rule->getRuleType(), 'refId' => $rule->getRefId()];
    }

    private function getInvalidParamException(string $key, string $message): InvalidParamException
    {
        return new InvalidParamException([$key => new InvalidArgumentException($message)]);
    }
}
