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

namespace OrangeHRM\Admin\Dao;

use DateTime;
use OrangeHRM\Admin\Dto\WebhookDeliverySearchFilterParams;
use OrangeHRM\Admin\Dto\WebhookSearchFilterParams;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Webhook;
use OrangeHRM\Entity\WebhookDelivery;
use OrangeHRM\ORM\Paginator;

/**
 * Fork patch (webhooks)
 */
class WebhookDao extends BaseDao
{
    public function saveWebhook(Webhook $webhook): Webhook
    {
        $this->persist($webhook);
        return $webhook;
    }

    public function getWebhookById(int $id): ?Webhook
    {
        return $this->getRepository(Webhook::class)->find($id);
    }

    /**
     * @param int[] $ids
     */
    public function deleteWebhooks(array $ids): int
    {
        $q = $this->createQueryBuilder(Webhook::class, 'webhook');
        $q->delete()
            ->andWhere($q->expr()->in('webhook.id', ':ids'))
            ->setParameter('ids', $ids);
        return $q->getQuery()->execute();
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    public function getExistingWebhookIds(array $ids): array
    {
        $q = $this->createQueryBuilder(Webhook::class, 'webhook');
        $q->select('webhook.id')
            ->andWhere($q->expr()->in('webhook.id', ':ids'))
            ->setParameter('ids', $ids);
        return $q->getQuery()->getSingleColumnResult();
    }

    /**
     * @return Webhook[]
     */
    public function getWebhooks(WebhookSearchFilterParams $filterParams): array
    {
        return $this->getWebhookPaginator($filterParams)->getQuery()->execute();
    }

    public function getWebhookCount(WebhookSearchFilterParams $filterParams): int
    {
        return $this->getWebhookPaginator($filterParams)->count();
    }

    private function getWebhookPaginator(WebhookSearchFilterParams $filterParams): Paginator
    {
        $q = $this->createQueryBuilder(Webhook::class, 'webhook');
        $this->setSortingAndPaginationParams($q, $filterParams);
        return $this->getPaginator($q);
    }

    /**
     * @return Webhook[] enabled webhooks subscribed to the event
     */
    public function getEnabledWebhooksForEvent(string $eventType): array
    {
        $webhooks = $this->getRepository(Webhook::class)->findBy(['enabled' => true]);
        return array_values(array_filter(
            $webhooks,
            static fn (Webhook $webhook) => in_array($eventType, $webhook->getEvents(), true)
        ));
    }

    /**
     * Inserted with plain SQL so that queuing never flushes other pending changes of the request.
     */
    public function insertDelivery(int $webhookId, string $eventId, string $eventType, string $payload, DateTime $now): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->createQueryBuilder()
            ->insert('ohrm_webhook_delivery')
            ->values([
                'webhook_id' => ':webhookId',
                'event_id' => ':eventId',
                'event_type' => ':eventType',
                'payload' => ':payload',
                'status' => ':status',
                'attempts' => '0',
                'next_attempt_at' => ':now',
                'created_at' => ':now',
            ])
            ->setParameter('webhookId', $webhookId)
            ->setParameter('eventId', $eventId)
            ->setParameter('eventType', $eventType)
            ->setParameter('payload', $payload)
            ->setParameter('status', WebhookDelivery::STATUS_PENDING)
            ->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->executeStatement();
        return (int)$connection->lastInsertId();
    }

    public function getDeliveryById(int $id): ?WebhookDelivery
    {
        return $this->getRepository(WebhookDelivery::class)->find($id);
    }

    public function saveDelivery(WebhookDelivery $delivery): WebhookDelivery
    {
        $this->persist($delivery);
        return $delivery;
    }

    /**
     * @return WebhookDelivery[]
     */
    public function getDeliveries(WebhookDeliverySearchFilterParams $filterParams): array
    {
        return $this->getDeliveryPaginator($filterParams)->getQuery()->execute();
    }

    public function getDeliveryCount(WebhookDeliverySearchFilterParams $filterParams): int
    {
        return $this->getDeliveryPaginator($filterParams)->count();
    }

    private function getDeliveryPaginator(WebhookDeliverySearchFilterParams $filterParams): Paginator
    {
        $q = $this->createQueryBuilder(WebhookDelivery::class, 'delivery');
        $this->setSortingAndPaginationParams($q, $filterParams);
        $q->andWhere('delivery.webhook = :webhookId')
            ->setParameter('webhookId', $filterParams->getWebhookId());
        if ($filterParams->getStatus() !== null) {
            $q->andWhere('delivery.status = :status')
                ->setParameter('status', $filterParams->getStatus());
        }
        return $this->getPaginator($q);
    }

    /**
     * @return int[] ids of pending deliveries due at $now, oldest first
     */
    public function getDueDeliveryIds(DateTime $now, int $limit): array
    {
        $q = $this->createQueryBuilder(WebhookDelivery::class, 'delivery');
        $q->select('delivery.id')
            ->andWhere('delivery.status = :status')
            ->setParameter('status', WebhookDelivery::STATUS_PENDING)
            ->andWhere('delivery.nextAttemptAt <= :now')
            ->setParameter('now', $now)
            ->orderBy('delivery.id')
            ->setMaxResults($limit);
        return array_map('intval', $q->getQuery()->getSingleColumnResult());
    }

    /**
     * Takes a due delivery for this run by moving its next attempt to $lockUntil. Only one of two
     * overlapping runs gets it; if the run dies, the delivery is due again at $lockUntil.
     */
    public function claimDelivery(int $id, DateTime $now, DateTime $lockUntil): bool
    {
        $q = $this->createQueryBuilder(WebhookDelivery::class, 'delivery');
        $q->update()
            ->set('delivery.nextAttemptAt', ':lockUntil')
            ->setParameter('lockUntil', $lockUntil)
            ->andWhere('delivery.id = :id')
            ->setParameter('id', $id)
            ->andWhere('delivery.status = :status')
            ->setParameter('status', WebhookDelivery::STATUS_PENDING)
            ->andWhere('delivery.nextAttemptAt <= :now')
            ->setParameter('now', $now);
        return $q->getQuery()->execute() === 1;
    }

    /**
     * Deletes finished deliveries created before $before.
     */
    public function purgeDeliveries(DateTime $before): int
    {
        $q = $this->createQueryBuilder(WebhookDelivery::class, 'delivery');
        $q->delete()
            ->andWhere('delivery.createdAt < :before')
            ->setParameter('before', $before)
            ->andWhere('delivery.status != :status')
            ->setParameter('status', WebhookDelivery::STATUS_PENDING);
        return $q->getQuery()->execute();
    }
}
