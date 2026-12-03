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

namespace OrangeHRM\Entity;

use DateTime;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fork patch (webhooks): one event sent (or to be sent) to one webhook. Times are UTC.
 *
 * @ORM\Table(name="ohrm_webhook_delivery")
 * @ORM\Entity
 */
class WebhookDelivery
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Webhook")
     * @ORM\JoinColumn(name="webhook_id", referencedColumnName="id", nullable=false)
     */
    private Webhook $webhook;

    /**
     * @ORM\Column(name="event_id", type="string", length=36)
     */
    private string $eventId;

    /**
     * @ORM\Column(name="event_type", type="string", length=64)
     */
    private string $eventType;

    /**
     * @ORM\Column(name="payload", type="text")
     */
    private string $payload;

    /**
     * @ORM\Column(name="status", type="string", length=16)
     */
    private string $status = self::STATUS_PENDING;

    /**
     * @ORM\Column(name="attempts", type="integer")
     */
    private int $attempts = 0;

    /**
     * @ORM\Column(name="next_attempt_at", type="datetime", nullable=true)
     */
    private ?DateTime $nextAttemptAt = null;

    /**
     * @ORM\Column(name="last_attempt_at", type="datetime", nullable=true)
     */
    private ?DateTime $lastAttemptAt = null;

    /**
     * @ORM\Column(name="response_code", type="integer", nullable=true)
     */
    private ?int $responseCode = null;

    /**
     * @ORM\Column(name="error", type="string", length=1000, nullable=true)
     */
    private ?string $error = null;

    /**
     * @ORM\Column(name="created_at", type="datetime")
     */
    private DateTime $createdAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getWebhook(): Webhook
    {
        return $this->webhook;
    }

    public function setWebhook(Webhook $webhook): void
    {
        $this->webhook = $webhook;
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function setEventId(string $eventId): void
    {
        $this->eventId = $eventId;
    }

    public function getEventType(): string
    {
        return $this->eventType;
    }

    public function setEventType(string $eventType): void
    {
        $this->eventType = $eventType;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function setPayload(string $payload): void
    {
        $this->payload = $payload;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): void
    {
        $this->attempts = $attempts;
    }

    public function getNextAttemptAt(): ?DateTime
    {
        return $this->nextAttemptAt;
    }

    public function setNextAttemptAt(?DateTime $nextAttemptAt): void
    {
        $this->nextAttemptAt = $nextAttemptAt;
    }

    public function getLastAttemptAt(): ?DateTime
    {
        return $this->lastAttemptAt;
    }

    public function setLastAttemptAt(?DateTime $lastAttemptAt): void
    {
        $this->lastAttemptAt = $lastAttemptAt;
    }

    public function getResponseCode(): ?int
    {
        return $this->responseCode;
    }

    public function setResponseCode(?int $responseCode): void
    {
        $this->responseCode = $responseCode;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): void
    {
        $this->error = $error === null ? null : mb_substr($error, 0, 1000);
    }

    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTime $createdAt): void
    {
        $this->createdAt = $createdAt;
    }
}
