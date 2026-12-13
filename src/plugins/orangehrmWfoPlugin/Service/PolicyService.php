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

use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoJobTitleDefault;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Wfo\Dao\WfoPolicyDao;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoSettingsServiceTrait;

/**
 * Fork patch (WFO)
 */
class PolicyService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use WfoClockTrait;
    use WfoSettingsServiceTrait;

    public const HISTORY_POLICY = 'policy';
    public const HISTORY_POLICY_VERSION = 'policy_version';
    public const HISTORY_JOB_TITLE_DEFAULT = 'job_title_default';
    public const HISTORY_DEFAULT_POLICY = 'default_policy';
    public const CONFIG_DEFAULT_POLICY = 'wfo.default_policy';
    public const DEFAULT_EXEMPT = 'exempt';

    private ?WfoPolicyDao $wfoPolicyDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;

    public function getWfoPolicyDao(): WfoPolicyDao
    {
        return $this->wfoPolicyDao ??= new WfoPolicyDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    /**
     * @return WfoPolicy[]
     */
    public function getPolicies(bool $activeOnly = false): array
    {
        return $this->getWfoPolicyDao()->getPolicies($activeOnly);
    }

    /**
     * @throws RecordNotFoundException
     */
    public function getPolicy(int $id): WfoPolicy
    {
        return $this->getWfoPolicyDao()->getPolicyById($id) ?? throw new RecordNotFoundException();
    }

    /**
     * @return WfoPolicyVersion[] latest effective_from first
     * @throws RecordNotFoundException
     */
    public function getPolicyVersions(int $policyId): array
    {
        $this->getPolicy($policyId);
        return $this->getWfoPolicyDao()->getPolicyVersions($policyId);
    }

    /**
     * A new policy is inactive until it has a version
     * @throws InvalidParamException
     */
    public function createPolicy(string $name, ?string $description): WfoPolicy
    {
        $name = trim($name);
        $this->assertNameFree($name, null);
        $policy = new WfoPolicy();
        $policy->setName($name);
        $policy->setDescription($description);
        $policy->setActive(false);
        $policy->setCreatedAt($this->getWfoClock()->nowUtc());
        $policy->setCreatedBy($this->getUserReference());
        $this->inTransaction(function () use ($policy): void {
            $this->getWfoPolicyDao()->savePolicy($policy);
            $this->recordPolicy($policy, WfoHistory::ACTION_CREATE, null, $this->getPolicySnapshot($policy));
        });
        return $policy;
    }

    /**
     * Validates everything first, then writes name, description and active flag in one transaction.
     * @param bool|null $active null leaves the flag as is
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function updatePolicy(int $id, string $name, ?string $description, ?bool $active = null): WfoPolicy
    {
        $policy = $this->getPolicy($id);
        $name = trim($name);
        $this->assertNameFree($name, $id);
        if ($active !== null) {
            $this->assertCanSetActive($policy, $active);
        }
        $old = $this->getPolicySnapshot($policy);
        $this->inTransaction(function () use ($policy, $name, $description, $active, $old): void {
            $policy->setName($name);
            $policy->setDescription($description);
            if ($active !== null) {
                $policy->setActive($active);
            }
            $this->saveUpdatedPolicy($policy, $old);
        });
        return $policy;
    }

    /**
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function setActive(int $id, bool $active): void
    {
        $policy = $this->getPolicy($id);
        $this->assertCanSetActive($policy, $active);
        if ($policy->isActive() === $active) {
            return;
        }
        $old = $this->getPolicySnapshot($policy);
        $this->inTransaction(function () use ($policy, $active, $old): void {
            $policy->setActive($active);
            $this->saveUpdatedPolicy($policy, $old);
        });
    }

    /**
     * What new employees get: ['set' => false] when nothing is chosen, else ['set' => true, 'policy' => WfoPolicy|null]
     * (null policy = Exempt)
     * @return array{set: bool, policy: WfoPolicy|null}
     */
    public function getDefaultPolicy(): array
    {
        $value = $this->getWfoSettingsService()->getConfig(self::CONFIG_DEFAULT_POLICY);
        if ($value === self::DEFAULT_EXEMPT) {
            return ['set' => true, 'policy' => null];
        }
        $policy = ctype_digit($value) ? $this->getWfoPolicyDao()->getPolicyById((int)$value) : null;
        return $policy === null ? ['set' => false, 'policy' => null] : ['set' => true, 'policy' => $policy];
    }

    /**
     * @param bool $exempt Exempt as the default (then $policyId must be null)
     * @param int|null $policyId an active policy, or null with $exempt false to have no default
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function setDefaultPolicy(?int $policyId, bool $exempt): void
    {
        if ($exempt && $policyId !== null) {
            throw $this->invalidParam('policyId', 'Send either a policy or Exempt');
        }
        if ($policyId !== null && !$this->getPolicy($policyId)->isActive()) {
            throw $this->invalidParam('policyId', 'Only an active policy can be the default');
        }
        $value = $exempt ? self::DEFAULT_EXEMPT : ($policyId === null ? '' : (string)$policyId);
        $old = $this->getWfoSettingsService()->getConfig(self::CONFIG_DEFAULT_POLICY);
        if ($old === $value) {
            return;
        }
        $this->inTransaction(function () use ($old, $value): void {
            $this->getWfoSettingsService()->getConfigDao()->setValue(self::CONFIG_DEFAULT_POLICY, $value);
            $this->getWfoHistoryService()->record(
                self::HISTORY_DEFAULT_POLICY,
                0,
                null,
                WfoHistory::ACTION_UPDATE,
                ['default' => $old],
                ['default' => $value]
            );
        });
    }

    private function isDefaultPolicy(int $policyId): bool
    {
        return $this->getWfoSettingsService()->getConfig(self::CONFIG_DEFAULT_POLICY) === (string)$policyId;
    }

    private function assertCanSetActive(WfoPolicy $policy, bool $active): void
    {
        if ($policy->isActive() === $active) {
            return;
        }
        if (!$active && $this->isDefaultPolicy($policy->getId())) {
            throw $this->invalidParam('isActive', 'The default policy can not be deactivated');
        }
        $dao = $this->getWfoPolicyDao();
        if ($active && $dao->getPolicyVersionCount($policy->getId()) === 0) {
            throw $this->invalidParam('isActive', 'A policy without a version can not be activated');
        }
        if (!$active && $dao->isJobTitleDefaultPolicy($policy->getId())) {
            throw $this->invalidParam('isActive', 'A policy that is a job title default can not be deactivated');
        }
    }

    /**
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function deletePolicy(int $id): void
    {
        $policy = $this->getPolicy($id);
        $dao = $this->getWfoPolicyDao();
        if ($this->isDefaultPolicy($id)) {
            throw $this->invalidParam('id', 'The default policy can not be deleted');
        }
        if ($dao->isPolicyInUse($id)) {
            throw $this->invalidParam('id', 'A policy in use can not be deleted');
        }
        $this->inTransaction(function () use ($policy, $dao, $id): void {
            foreach ($dao->getPolicyVersions($id) as $version) {
                $this->removeVersion($version);
            }
            $snapshot = $this->getPolicySnapshot($policy);
            $dao->deletePolicy($policy);
            $this->recordPolicy($policy, WfoHistory::ACTION_DELETE, $snapshot, null, $id);
        });
    }

    /**
     * Deletes all or none
     * @param int[] $ids
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function deletePolicies(array $ids): void
    {
        $this->inTransaction(function () use ($ids): void {
            foreach ($ids as $id) {
                $this->deletePolicy($id);
            }
        });
    }

    /**
     * Deletes all or none
     * @param int[] $ids
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function deleteVersions(int $policyId, array $ids): void
    {
        $this->inTransaction(function () use ($policyId, $ids): void {
            foreach ($ids as $id) {
                $this->deleteVersion($policyId, $id);
            }
        });
    }

    /**
     * A version is immutable once saved. Only the first version of a policy may start in the past.
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function saveVersion(
        int $policyId,
        string $period,
        string $scheduleType,
        int $requiredDays,
        DateTimeInterface $effectiveFrom
    ): WfoPolicyVersion {
        $policy = $this->getPolicy($policyId);
        $dao = $this->getWfoPolicyDao();
        $this->assertValidRules($period, $scheduleType, $requiredDays);
        if (!WfoPeriod::isPeriodStart($period, $effectiveFrom)) {
            throw $this->invalidParam('effectiveFrom', 'The effective date must be the first day of a period');
        }
        if ($dao->hasPolicyVersionFrom($policyId, $effectiveFrom)) {
            throw $this->invalidParam('effectiveFrom', 'The policy already has a version from this date');
        }
        if (
            $effectiveFrom->format('Y-m-d') < $this->getWfoClock()->today()->format('Y-m-d')
            && $dao->getPolicyVersionCount($policyId) > 0
        ) {
            throw $this->invalidParam('effectiveFrom', 'A new version can not start in the past');
        }

        $version = new WfoPolicyVersion();
        $version->setPolicy($policy);
        $version->setEffectiveFrom($effectiveFrom);
        $version->setPeriod($period);
        $version->setScheduleType($scheduleType);
        $version->setRequiredDays($requiredDays);
        $version->setCreatedAt($this->getWfoClock()->nowUtc());
        $version->setCreatedBy($this->getUserReference());
        $this->inTransaction(function () use ($dao, $version): void {
            $dao->savePolicyVersion($version);
            $this->getWfoHistoryService()->record(
                self::HISTORY_POLICY_VERSION,
                $version->getId(),
                null,
                WfoHistory::ACTION_CREATE,
                null,
                $this->getVersionSnapshot($version)
            );
        });
        return $version;
    }

    /**
     * Only a version that has not started (effective from today or later) can be deleted, and not the last
     * version of an active policy.
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function deleteVersion(int $policyId, int $versionId): void
    {
        $dao = $this->getWfoPolicyDao();
        $version = $dao->getPolicyVersionById($versionId);
        if ($version === null || $version->getPolicy()->getId() !== $policyId) {
            throw new RecordNotFoundException();
        }
        if ($version->getEffectiveFrom()->format('Y-m-d') < $this->getWfoClock()->today()->format('Y-m-d')) {
            throw $this->invalidParam('id', 'A version that has started can not be deleted');
        }
        if ($version->getPolicy()->isActive() && $dao->getPolicyVersionCount($policyId) <= 1) {
            throw $this->invalidParam('id', 'The last version of an active policy can not be deleted');
        }
        $this->removeVersion($version);
    }

    /**
     * @param int|null $policyId null removes the default
     * @throws InvalidParamException
     */
    public function setJobTitleDefault(int $jobTitleId, ?int $policyId): void
    {
        $dao = $this->getWfoPolicyDao();
        $jobTitle = $dao->getJobTitle($jobTitleId);
        if ($jobTitle === null || $jobTitle->isDeleted()) {
            throw $this->invalidParam('jobTitleId', 'No such job title');
        }
        $default = $dao->getJobTitleDefault($jobTitleId);

        if ($policyId === null) {
            if ($default !== null) {
                $snapshot = $this->getDefaultSnapshot($default);
                $this->inTransaction(function () use ($dao, $default, $jobTitleId, $snapshot): void {
                    $dao->deleteJobTitleDefault($default);
                    $this->getWfoHistoryService()->record(
                        self::HISTORY_JOB_TITLE_DEFAULT,
                        $jobTitleId,
                        null,
                        WfoHistory::ACTION_DELETE,
                        $snapshot,
                        null
                    );
                });
            }
            return;
        }

        $policy = $dao->getPolicyById($policyId);
        if ($policy === null || !$policy->isActive()) {
            throw $this->invalidParam('policyId', 'The policy must exist and be active');
        }
        $old = null;
        $action = WfoHistory::ACTION_CREATE;
        if ($default === null) {
            $default = new WfoJobTitleDefault();
            $default->setJobTitle($jobTitle);
        } else {
            $old = $this->getDefaultSnapshot($default);
            $action = WfoHistory::ACTION_UPDATE;
        }
        $default->setPolicy($policy);
        $this->inTransaction(function () use ($dao, $default, $jobTitleId, $action, $old): void {
            $dao->saveJobTitleDefault($default);
            $this->getWfoHistoryService()->record(
                self::HISTORY_JOB_TITLE_DEFAULT,
                $jobTitleId,
                null,
                $action,
                $old,
                $this->getDefaultSnapshot($default)
            );
        });
    }

    private function inTransaction(callable $fn): void
    {
        $this->beginTransaction();
        try {
            $fn();
            $this->commitTransaction();
        } catch (\Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    private function assertValidRules(string $period, string $scheduleType, int $requiredDays): void
    {
        $weekly = WfoPolicyVersion::PERIOD_WEEKLY;
        $monthly = WfoPolicyVersion::PERIOD_MONTHLY;
        $quarterly = WfoPolicyVersion::PERIOD_QUARTERLY;
        switch ($scheduleType) {
            case WfoPolicyVersion::SCHEDULE_TYPE_FIXED:
                $allowed = [$weekly => [1, 7]];
                break;
            case WfoPolicyVersion::SCHEDULE_TYPE_FLEX:
                $allowed = [$weekly => [1, 7], $monthly => [1, 31], $quarterly => [1, 92]];
                break;
            case WfoPolicyVersion::SCHEDULE_TYPE_BLOCK:
                $min = (int)$this->getWfoSettingsService()->getConfig(WfoSettingsService::CONFIG_BLOCK_MIN_DAYS);
                $allowed = [$monthly => [$min, 31], $quarterly => [$min, 92]];
                break;
            default:
                throw $this->invalidParam('scheduleType', 'Unknown schedule type');
        }
        if (!isset($allowed[$period])) {
            throw $this->invalidParam('period', 'This period is not allowed for the schedule type');
        }
        [$minDays, $maxDays] = $allowed[$period];
        if ($requiredDays < $minDays || $requiredDays > $maxDays) {
            throw $this->invalidParam('requiredDays', "Required days must be between $minDays and $maxDays");
        }
    }

    private function assertNameFree(string $name, ?int $exceptId): void
    {
        if ($name === '') {
            throw $this->invalidParam('name', 'The name is required');
        }
        if ($this->getWfoPolicyDao()->isPolicyNameTaken($name, $exceptId)) {
            throw $this->invalidParam('name', 'A policy with this name already exists');
        }
    }

    private function saveUpdatedPolicy(WfoPolicy $policy, array $old): void
    {
        $policy->setUpdatedAt($this->getWfoClock()->nowUtc());
        $policy->setUpdatedBy($this->getUserReference());
        $this->getWfoPolicyDao()->savePolicy($policy);
        $this->recordPolicy($policy, WfoHistory::ACTION_UPDATE, $old, $this->getPolicySnapshot($policy));
    }

    private function removeVersion(WfoPolicyVersion $version): void
    {
        $id = $version->getId();
        $snapshot = $this->getVersionSnapshot($version);
        $this->getWfoPolicyDao()->deletePolicyVersion($version);
        $this->getWfoHistoryService()->record(
            self::HISTORY_POLICY_VERSION,
            $id,
            null,
            WfoHistory::ACTION_DELETE,
            $snapshot,
            null
        );
    }

    private function recordPolicy(
        WfoPolicy $policy,
        string $action,
        ?array $old,
        ?array $new,
        ?int $id = null
    ): void {
        $this->getWfoHistoryService()->record(
            self::HISTORY_POLICY,
            $id ?? $policy->getId(),
            null,
            $action,
            $old,
            $new
        );
    }

    private function getPolicySnapshot(WfoPolicy $policy): array
    {
        return [
            'name' => $policy->getName(),
            'description' => $policy->getDescription(),
            'isActive' => $policy->isActive(),
        ];
    }

    private function getVersionSnapshot(WfoPolicyVersion $version): array
    {
        return [
            'policyId' => $version->getPolicy()->getId(),
            'effectiveFrom' => $version->getEffectiveFrom()->format('Y-m-d'),
            'period' => $version->getPeriod(),
            'scheduleType' => $version->getScheduleType(),
            'requiredDays' => $version->getRequiredDays(),
        ];
    }

    private function getDefaultSnapshot(WfoJobTitleDefault $default): array
    {
        return ['jobTitleId' => $default->getJobTitle()->getId(), 'policyId' => $default->getPolicy()->getId()];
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
