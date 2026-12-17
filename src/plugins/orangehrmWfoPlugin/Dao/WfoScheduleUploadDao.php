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
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoScheduleUpload;

/**
 * Fork patch (WFO)
 * Saved schedule uploads
 */
class WfoScheduleUploadDao extends BaseDao
{
    public function saveUpload(WfoScheduleUpload $upload): WfoScheduleUpload
    {
        $this->persist($upload);
        return $upload;
    }

    public function getUpload(int $id): ?WfoScheduleUpload
    {
        return $this->getRepository(WfoScheduleUpload::class)->find($id);
    }

    /**
     * Newest first. $status is reserved for the caller's derived status filter and not applied here.
     * @return WfoScheduleUpload[]
     */
    public function getUploads(?string $status, int $limit, int $offset): array
    {
        return $this->createQueryBuilder(WfoScheduleUpload::class, 'upload')
            ->addOrderBy('upload.effectiveFrom', 'DESC')
            ->addOrderBy('upload.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->execute();
    }

    public function countUploads(): int
    {
        return (int)$this->createQueryBuilder(WfoScheduleUpload::class, 'upload')
            ->select('COUNT(upload.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Uploads of the same location whose sub-unit lies strictly inside the sub-unit's subtree and that are
     * effective on or before the date
     * @return WfoScheduleUpload[]
     */
    public function getNarrowerUploads(int $locationId, int $subunitId, DateTimeInterface $on): array
    {
        $q = $this->createQueryBuilder(WfoScheduleUpload::class, 'upload')
            ->innerJoin('upload.subunit', 'subunit')
            ->innerJoin(Subunit::class, 'parent', 'WITH', 'parent.id = :subunitId')
            ->andWhere('IDENTITY(upload.location) = :locationId')
            ->andWhere('subunit.lft > parent.lft')
            ->andWhere('subunit.rgt < parent.rgt')
            ->andWhere('upload.effectiveFrom <= :on')
            ->setParameter('locationId', $locationId)
            ->setParameter('subunitId', $subunitId)
            ->setParameter('on', $on->format('Y-m-d'))
            ->addOrderBy('upload.effectiveFrom')
            ->addOrderBy('upload.id');
        return $q->getQuery()->execute();
    }

    /**
     * Only what the status needs (no rows JSON), newest effective date first then newest id
     * @return array<int, array{id: int, locationId: int|null, subunitId: int|null, effectiveFrom: string}>
     */
    public function getUploadSummaries(): array
    {
        $rows = $this->createQueryBuilder(WfoScheduleUpload::class, 'upload')
            ->select(
                'upload.id AS id',
                'IDENTITY(upload.location) AS locationId',
                'IDENTITY(upload.subunit) AS subunitId',
                'upload.effectiveFrom AS effectiveFrom'
            )
            ->addOrderBy('upload.effectiveFrom', 'DESC')
            ->addOrderBy('upload.id', 'DESC')
            ->getQuery()
            ->getArrayResult();
        return array_map(fn (array $row) => [
            'id' => (int)$row['id'],
            'locationId' => $row['locationId'] === null ? null : (int)$row['locationId'],
            'subunitId' => $row['subunitId'] === null ? null : (int)$row['subunitId'],
            'effectiveFrom' => $row['effectiveFrom']->format('Y-m-d'),
        ], $rows);
    }

    /**
     * @param int[] $ids
     * @return array<int, WfoScheduleUpload> by id, with location, sub-unit and creator fetched
     */
    public function getUploadsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $q = $this->createQueryBuilder(WfoScheduleUpload::class, 'upload')
            ->addSelect('location', 'subunit')
            ->leftJoin('upload.location', 'location')
            ->leftJoin('upload.subunit', 'subunit');
        $q->andWhere($q->expr()->in('upload.id', ':ids'))->setParameter('ids', array_values($ids));
        $uploads = [];
        foreach ($q->getQuery()->execute() as $upload) {
            $uploads[$upload->getId()] = $upload;
        }
        return $uploads;
    }

    /**
     * @param int[] $userIds
     * @return array<int, array{empNumber: int|null, name: string}> by user id: the employee's name, else the user name
     */
    public function getUserDetails(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $q = $this->createQueryBuilder(User::class, 'user')
            ->select(
                'user.id AS id',
                'user.userName AS userName',
                'employee.empNumber AS empNumber',
                'employee.firstName AS firstName',
                'employee.lastName AS lastName'
            )
            ->leftJoin('user.employee', 'employee');
        $q->andWhere($q->expr()->in('user.id', ':userIds'))->setParameter('userIds', array_values($userIds));
        $details = [];
        foreach ($q->getQuery()->getArrayResult() as $row) {
            $details[(int)$row['id']] = $row['empNumber'] === null
                ? ['empNumber' => null, 'name' => $row['userName']]
                : ['empNumber' => (int)$row['empNumber'], 'name' => trim($row['firstName'] . ' ' . $row['lastName'])];
        }
        return $details;
    }
}
