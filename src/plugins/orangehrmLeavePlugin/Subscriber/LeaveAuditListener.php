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

namespace OrangeHRM\Leave\Subscriber;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\LeaveAudit\Backfill;
use Throwable;

/**
 * Fork patch (leave audit): sets ohrm_leave.created_by / updated_by and records status changes in
 * ohrm_leave_status_history, for every leave saved through Doctrine. The bulk "approved -> taken"
 * update is handled in LeaveRequestDao::markApprovedLeaveAsTaken(). See docs/fork-leave-audit.md.
 */
class LeaveAuditListener
{
    use ServiceContainerTrait;

    public const HISTORY_TABLE = 'ohrm_leave_status_history';

    private static ?self $registered = null;

    /** @var array<array{0: Leave, 1: int|null, 2: int, 3: int|null}> leave, old status, new status, user */
    private array $pending = [];

    private ?int $systemUserId = null;

    public static function register(EntityManagerInterface $entityManager): void
    {
        if (self::$registered !== null) {
            return;
        }
        self::$registered = new self();
        $entityManager->getEventManager()->addEventListener(
            [Events::onFlush, Events::postFlush],
            self::$registered
        );
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->pending = [];
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        $userId = null;
        $metadata = null;

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            if (!$entity instanceof Leave) {
                continue;
            }
            $userId ??= $this->getUserId($entityManager);
            $metadata ??= $entityManager->getClassMetadata(Leave::class);
            $entity->setCreatedBy($userId);
            $entity->setUpdatedBy($userId);
            $unitOfWork->recomputeSingleEntityChangeSet($metadata, $entity);
            $this->pending[] = [$entity, null, $entity->getStatus(), $userId];
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Leave) {
                continue;
            }
            $changeSet = self::realChanges($unitOfWork->getEntityChangeSet($entity));
            if (empty($changeSet)) {
                continue;
            }
            $userId ??= $this->getUserId($entityManager);
            $metadata ??= $entityManager->getClassMetadata(Leave::class);
            $entity->setUpdatedBy($userId);
            $unitOfWork->recomputeSingleEntityChangeSet($metadata, $entity);
            if (isset($changeSet['status']) && (int)$changeSet['status'][0] !== (int)$changeSet['status'][1]) {
                $this->pending[] = [$entity, (int)$changeSet['status'][0], (int)$changeSet['status'][1], $userId];
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if (empty($this->pending)) {
            return;
        }
        $pending = $this->pending;
        $this->pending = [];
        $connection = $args->getObjectManager()->getConnection();
        foreach ($pending as [$leave, $oldStatus, $newStatus, $userId]) {
            $connection->insert(self::HISTORY_TABLE, [
                'leave_id' => $leave->getId(),
                'leave_request_id' => $leave->getLeaveRequest()->getId(),
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'changed_by' => $userId,
            ]);
        }
    }

    /**
     * Drops changes Doctrine reports for values that are equal, e.g. decimal columns loaded as
     * "8.00" and set back as 8.0, or equal dates in different DateTime objects
     */
    private static function realChanges(array $changeSet): array
    {
        return array_filter($changeSet, static function (array $change): bool {
            [$old, $new] = $change;
            if (is_numeric($old) && is_numeric($new)) {
                return (float)$old !== (float)$new;
            }
            if ($old instanceof DateTimeInterface && $new instanceof DateTimeInterface) {
                return $old->format('Y-m-d H:i:s') !== $new->format('Y-m-d H:i:s');
            }
            return $old !== $new;
        });
    }

    /**
     * Logged-in user (web or API token); the system user (see Backfill::findSystemUserId()) for
     * console, cron and anything else without a user
     */
    private function getUserId(EntityManagerInterface $entityManager): ?int
    {
        try {
            $container = $this->getContainer();
            if ($container->has(Services::AUTH_USER)) {
                $userId = $container->get(Services::AUTH_USER)->getUserId();
                if ($userId !== null) {
                    return $userId;
                }
            }
        } catch (Throwable $e) {
            // No session (console, cron)
        }
        return $this->systemUserId ??= Backfill::findSystemUserId($entityManager->getConnection());
    }
}
