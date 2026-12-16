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

use Doctrine\ORM\QueryBuilder;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Dto\WfoHistoryFilterParams;

class WfoHistoryDao extends BaseDao
{
    public function saveHistory(WfoHistory $history, ?int $empNumber, ?int $userId): WfoHistory
    {
        $history->setEmployee($empNumber === null ? null : $this->getReference(Employee::class, $empNumber));
        $history->setUser($userId === null ? null : $this->getReference(User::class, $userId));
        $this->persist($history);
        return $history;
    }

    /**
     * The acting user and their employee are fetch-joined, so names cost no extra queries
     *
     * @return WfoHistory[]
     */
    public function getHistory(WfoHistoryFilterParams $filterParams): array
    {
        $q = $this->getHistoryQueryBuilder($filterParams);
        $this->setSortingAndPaginationParams($q, $filterParams);
        return $q->addOrderBy('history.id', $filterParams->getSortOrder())->getQuery()->execute();
    }

    public function getHistoryCount(WfoHistoryFilterParams $filterParams): int
    {
        return (int)$this->getHistoryQueryBuilder($filterParams)
            ->select('COUNT(history.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getHistoryQueryBuilder(WfoHistoryFilterParams $filterParams): QueryBuilder
    {
        return $this->createQueryBuilder(WfoHistory::class, 'history')
            ->leftJoin('history.user', 'user')
            ->leftJoin('user.employee', 'userEmployee')
            ->addSelect('user', 'userEmployee')
            ->andWhere('history.entity = :entity')
            ->andWhere('history.entityId = :entityId')
            ->setParameter('entity', $filterParams->getEntity())
            ->setParameter('entityId', $filterParams->getEntityId());
    }
}
