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

namespace OrangeHRM\Admin\Service;

use DateInterval;
use DateTime;
use DateTimeZone;
use OrangeHRM\Admin\Dao\WebhookDao;
use OrangeHRM\Admin\Webhook\HostAllowlist;
use OrangeHRM\Admin\Webhook\WebhookEvents;
use OrangeHRM\Admin\Webhook\WebhookSender;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Core\Utility\EncryptionHelperTrait;
use OrangeHRM\Entity\Webhook;
use OrangeHRM\Entity\WebhookDelivery;
use OrangeHRM\Framework\Logger\LoggerFactory;
use Throwable;

/**
 * Fork patch (webhooks): queue events, deliver them with retries, and manage secrets and the
 * allowlist. See docs/fork-webhooks.md.
 */
class WebhookService
{
    use ConfigServiceTrait;
    use EncryptionHelperTrait;

    public const SERVICE_ID = 'admin.webhook_service';
    public const ALLOWLIST_KEY = 'webhook.allowed_hosts';

    /** Minutes to wait after attempt 1, 2, ...; after the last one the delivery fails */
    public const RETRY_DELAYS = [1, 5, 15, 60, 240, 720];
    public const MAX_ATTEMPTS = 7;
    /** A claimed delivery whose run died is due again after this many minutes */
    public const CLAIM_MINUTES = 5;
    public const KEEP_DAYS = 30;

    private ?WebhookDao $webhookDao = null;
    private ?WebhookSender $webhookSender = null;

    public function getWebhookDao(): WebhookDao
    {
        return $this->webhookDao ??= new WebhookDao();
    }

    public function setWebhookDao(WebhookDao $webhookDao): void
    {
        $this->webhookDao = $webhookDao;
    }

    public function getWebhookSender(): WebhookSender
    {
        return $this->webhookSender ??= new WebhookSender();
    }

    public function setWebhookSender(WebhookSender $webhookSender): void
    {
        $this->webhookSender = $webhookSender;
    }

    public function getAllowlist(): HostAllowlist
    {
        return HostAllowlist::fromString($this->getConfigService()->getConfigDao()->getValue(self::ALLOWLIST_KEY));
    }

    public function setAllowlist(HostAllowlist $allowlist): void
    {
        $this->getConfigService()->getConfigDao()->setValue(self::ALLOWLIST_KEY, $allowlist->toString());
    }

    public function getSecret(Webhook $webhook): string
    {
        $stored = $webhook->getStoredSecret();
        return self::encryptionEnabled() ? (string)self::getCryptographer()->decrypt($stored) : $stored;
    }

    public function setSecret(Webhook $webhook, string $secret): void
    {
        $webhook->setStoredSecret(self::encryptionEnabled() ? self::getCryptographer()->encrypt($secret) : $secret);
    }

    /**
     * Queues the event for every enabled webhook subscribed to it. Never throws: a webhook problem
     * must not break the action that raised the event.
     *
     * @param string $eventType one of WebhookEvents::SUBSCRIBABLE
     * @param array $data event data, see docs/fork-webhooks.md
     * @return int deliveries queued
     */
    public function queue(string $eventType, array $data): int
    {
        try {
            $count = 0;
            foreach ($this->getWebhookDao()->getEnabledWebhooksForEvent($eventType) as $webhook) {
                $this->createDelivery($webhook, $eventType, $data);
                $count++;
            }
            return $count;
        } catch (Throwable $e) {
            LoggerFactory::getLogger('webhook')->error(
                sprintf('Could not queue webhook event %s: %s', $eventType, $e->getMessage())
            );
            return 0;
        }
    }

    private function createDelivery(Webhook $webhook, string $eventType, array $data): int
    {
        $now = $this->now();
        $eventId = self::uuid();
        $payload = json_encode(
            [
                'id' => $eventId,
                'type' => $eventType,
                'createdAt' => $now->format('Y-m-d\TH:i:s\Z'),
                'data' => $data,
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        return $this->getWebhookDao()->insertDelivery($webhook->getId(), $eventId, $eventType, $payload, $now);
    }

    /**
     * Sends the pending deliveries that are due.
     *
     * @return array{success: int, retry: int, failed: int}
     */
    public function deliverDue(int $limit = 100): array
    {
        $counts = ['success' => 0, 'retry' => 0, 'failed' => 0];
        $dao = $this->getWebhookDao();
        $allowlist = $this->getAllowlist();
        foreach ($dao->getDueDeliveryIds($this->now(), $limit) as $id) {
            $now = $this->now();
            $lockUntil = (clone $now)->add(new DateInterval('PT' . self::CLAIM_MINUTES . 'M'));
            if (!$dao->claimDelivery($id, $now, $lockUntil)) {
                continue;
            }
            $delivery = $dao->getDeliveryById($id);
            if ($delivery === null) {
                continue;
            }
            $this->deliver($delivery, $allowlist);
            $counts[$delivery->getStatus() === WebhookDelivery::STATUS_SUCCESS
                ? 'success'
                : ($delivery->getStatus() === WebhookDelivery::STATUS_FAILED ? 'failed' : 'retry')]++;
        }
        return $counts;
    }

    /**
     * Makes one attempt and records the outcome.
     */
    public function deliver(WebhookDelivery $delivery, ?HostAllowlist $allowlist = null): WebhookDelivery
    {
        $webhook = $delivery->getWebhook();
        $now = $this->now();
        $delivery->setAttempts($delivery->getAttempts() + 1);
        $delivery->setLastAttemptAt($now);
        if (!$webhook->isEnabled() && $delivery->getEventType() !== WebhookEvents::TEST) {
            $delivery->setStatus(WebhookDelivery::STATUS_FAILED);
            $delivery->setNextAttemptAt(null);
            $delivery->setResponseCode(null);
            $delivery->setError('Webhook is disabled');
            return $this->getWebhookDao()->saveDelivery($delivery);
        }
        $result = $this->getWebhookSender()->send(
            $webhook->getUrl(),
            $webhook->getSecretHeader(),
            $this->getSecret($webhook),
            $delivery->getEventType(),
            $delivery->getEventId(),
            $delivery->getPayload(),
            $allowlist ?? $this->getAllowlist()
        );
        $delivery->setResponseCode($result->getResponseCode());
        $delivery->setError($result->getError());
        if ($result->isOk()) {
            $delivery->setStatus(WebhookDelivery::STATUS_SUCCESS);
            $delivery->setNextAttemptAt(null);
        } elseif ($delivery->getAttempts() >= self::MAX_ATTEMPTS || $delivery->getEventType() === WebhookEvents::TEST) {
            $delivery->setStatus(WebhookDelivery::STATUS_FAILED);
            $delivery->setNextAttemptAt(null);
        } else {
            $delay = self::RETRY_DELAYS[min($delivery->getAttempts(), count(self::RETRY_DELAYS)) - 1];
            $delivery->setStatus(WebhookDelivery::STATUS_PENDING);
            $delivery->setNextAttemptAt((clone $now)->add(new DateInterval('PT' . $delay . 'M')));
        }
        return $this->getWebhookDao()->saveDelivery($delivery);
    }

    /**
     * Sends a test event now (not retried) and returns the recorded delivery.
     */
    public function sendTest(Webhook $webhook): WebhookDelivery
    {
        $id = $this->createDelivery($webhook, WebhookEvents::TEST, [
            'message' => 'Test event from OrangeHRM',
            'webhook' => ['id' => $webhook->getId(), 'name' => $webhook->getName()],
        ]);
        $delivery = $this->getWebhookDao()->getDeliveryById($id);
        return $this->deliver($delivery);
    }

    /**
     * Starts the retries of a delivery over and sends it now.
     */
    public function resend(WebhookDelivery $delivery): WebhookDelivery
    {
        $delivery->setAttempts(0);
        $delivery->setStatus(WebhookDelivery::STATUS_PENDING);
        $delivery->setNextAttemptAt(null);
        return $this->deliver($delivery);
    }

    public function purge(): int
    {
        return $this->getWebhookDao()->purgeDeliveries(
            $this->now()->sub(new DateInterval('P' . self::KEEP_DAYS . 'D'))
        );
    }

    /**
     * Current time in UTC (delivery times are stored in UTC)
     */
    protected function now(): DateTime
    {
        return new DateTime('now', new DateTimeZone('UTC'));
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
