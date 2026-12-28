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
use OrangeHRM\Entity\WfoAttachment;
use OrangeHRM\Entity\WfoAttachmentAccess;

/**
 * Fork patch (WFO): attachments of exceptions and home-town requests. Lists and checks read metadata only; the
 * LONGBLOB content is read by getContent() alone, for the file route
 */
class WfoAttachmentDao extends BaseDao
{
    /**
     * @return array{id: int, empNumber: int, ownerType: string, ownerId: int, fileName: string, fileType: string, fileSize: int, createdAt: \DateTimeInterface}[]
     */
    public function getAttachmentMetadata(string $ownerType, int $ownerId): array
    {
        return $this->createMetadataQueryBuilder()
            ->andWhere('attachment.ownerType = :ownerType')
            ->setParameter('ownerType', $ownerType)
            ->andWhere('attachment.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->addOrderBy('attachment.id', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @see getAttachmentMetadata
     */
    public function getAttachmentMetadataById(int $id): ?array
    {
        return $this->createMetadataQueryBuilder()
            ->andWhere('attachment.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countAttachments(string $ownerType, int $ownerId): int
    {
        return (int)$this->createQueryBuilder(WfoAttachment::class, 'attachment')
            ->select('COUNT(attachment.id)')
            ->andWhere('attachment.ownerType = :ownerType')
            ->setParameter('ownerType', $ownerType)
            ->andWhere('attachment.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * One query for a list of owners
     * @param int[] $ownerIds
     * @return array<int, int> owner id => count; owners without attachments are left out
     */
    public function countAttachmentsByOwner(string $ownerType, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }
        $rows = $this->createQueryBuilder(WfoAttachment::class, 'attachment')
            ->select('attachment.ownerId AS ownerId', 'COUNT(attachment.id) AS total')
            ->andWhere('attachment.ownerType = :ownerType')
            ->setParameter('ownerType', $ownerType)
            ->andWhere('attachment.ownerId IN (:ownerIds)')
            ->setParameter('ownerIds', $ownerIds)
            ->groupBy('attachment.ownerId')
            ->getQuery()
            ->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int)$row['ownerId']] = (int)$row['total'];
        }
        return $counts;
    }

    public function saveAttachment(WfoAttachment $attachment): WfoAttachment
    {
        $this->persist($attachment);
        return $attachment;
    }

    /**
     * Deletes the owner's attachments among $ids (their access rows go by the foreign key's cascade)
     * @param int[] $ids
     * @return int how many were deleted
     */
    public function deleteAttachments(string $ownerType, int $ownerId, array $ids): int
    {
        return $this->createQueryBuilder(WfoAttachment::class, 'attachment')
            ->delete()
            ->andWhere('attachment.ownerType = :ownerType')
            ->setParameter('ownerType', $ownerType)
            ->andWhere('attachment.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->andWhere('attachment.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }

    /**
     * @param int[] $ids
     * @return int[] those of $ids that belong to the owner
     */
    public function getOwnedIds(string $ownerType, int $ownerId, array $ids): array
    {
        $rows = $this->createQueryBuilder(WfoAttachment::class, 'attachment')
            ->select('attachment.id')
            ->andWhere('attachment.ownerType = :ownerType')
            ->setParameter('ownerType', $ownerType)
            ->andWhere('attachment.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->andWhere('attachment.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();
        return array_map('intval', array_column($rows, 'id'));
    }

    public function getContent(int $id): ?string
    {
        $content = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT content FROM ohrm_wfo_attachment WHERE id = ?',
            [$id]
        );
        return $content === false ? null : $content;
    }

    public function saveAccess(WfoAttachmentAccess $access): WfoAttachmentAccess
    {
        $this->persist($access);
        return $access;
    }

    private function createMetadataQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder(WfoAttachment::class, 'attachment')
            ->select(
                'attachment.id',
                'IDENTITY(attachment.employee) AS empNumber',
                'attachment.ownerType',
                'attachment.ownerId',
                'attachment.fileName',
                'attachment.fileType',
                'attachment.fileSize',
                'attachment.createdAt'
            );
    }
}
