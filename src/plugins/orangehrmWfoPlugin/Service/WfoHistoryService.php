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

use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Dao\WfoExceptionDao;
use OrangeHRM\Wfo\Dao\WfoHistoryDao;
use OrangeHRM\Wfo\Dto\WfoHistoryFilterParams;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

class WfoHistoryService
{
    use AuthUserTrait;
    use WfoClockTrait;
    use WfoRoleResolverTrait;

    public const ENTITY_EXCEPTION = 'exception';

    private ?WfoHistoryDao $wfoHistoryDao = null;

    public function getWfoHistoryDao(): WfoHistoryDao
    {
        return $this->wfoHistoryDao ??= new WfoHistoryDao();
    }

    /**
     * @param string $action one of WfoHistory::ACTION_*
     */
    public function record(
        string $entity,
        int $entityId,
        ?int $empNumber,
        string $action,
        ?array $old,
        ?array $new,
        ?int $bulkAssignmentId = null
    ): void {
        $history = new WfoHistory();
        $history->setEntity($entity);
        $history->setEntityId($entityId);
        $history->setAction($action);
        $history->setOldValue($old);
        $history->setNewValue($new);
        $history->setCreatedAt($this->getWfoClock()->nowUtc());
        $history->setBulkAssignmentId($bulkAssignmentId);
        $this->getWfoHistoryDao()->saveHistory($history, $empNumber, $this->getUserId());
    }

    /**
     * @return WfoHistory[] newest first
     * @throws RecordNotFoundException
     */
    public function getHistory(WfoHistoryFilterParams $filterParams): array
    {
        $this->assertCanRead($filterParams);
        return $this->getWfoHistoryDao()->getHistory($filterParams);
    }

    /**
     * @throws RecordNotFoundException
     */
    public function getHistoryCount(WfoHistoryFilterParams $filterParams): int
    {
        $this->assertCanRead($filterParams);
        return $this->getWfoHistoryDao()->getHistoryCount($filterParams);
    }

    /**
     * WfoHr and WfoViewer read any entity. Anyone else (ESS) reads only the history of their own exceptions;
     * another's, or any other entity, is not found (no existence oracle).
     * @throws RecordNotFoundException
     */
    private function assertCanRead(WfoHistoryFilterParams $filterParams): void
    {
        $userId = $this->getUserId();
        $resolver = $this->getWfoRoleResolver();
        if ($userId !== null && ($resolver->isHr($userId) || $resolver->isViewer($userId))) {
            return;
        }
        $empNumber = $this->getAuthUser()->getEmpNumber();
        if ($filterParams->getEntity() !== self::ENTITY_EXCEPTION || $empNumber === null) {
            throw new RecordNotFoundException();
        }
        $exception = (new WfoExceptionDao())->getExceptionById($filterParams->getEntityId());
        if ($exception === null || $exception->getEmployee()->getEmpNumber() !== $empNumber) {
            throw new RecordNotFoundException();
        }
    }

    /**
     * The logged-in user's id; null when there is no auth user (e.g. console)
     */
    private function getUserId(): ?int
    {
        if (!$this->getContainer()->has(Services::AUTH_USER)) {
            return null;
        }
        return $this->getAuthUser()->getUserId();
    }
}
