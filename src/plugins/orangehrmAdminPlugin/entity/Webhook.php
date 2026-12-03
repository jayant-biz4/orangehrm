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
 * Fork patch (webhooks). The secret is stored encrypted when OrangeHRM encryption is enabled; use
 * WebhookService::getSecret()/setSecret(), not the raw column.
 *
 * @ORM\Table(name="ohrm_webhook")
 * @ORM\Entity
 */
class Webhook
{
    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\Column(name="name", type="string", length=100)
     */
    private string $name;

    /**
     * @ORM\Column(name="url", type="string", length=2000)
     */
    private string $url;

    /**
     * @ORM\Column(name="secret_header", type="string", length=64)
     */
    private string $secretHeader;

    /**
     * @ORM\Column(name="secret", type="string", length=1024)
     */
    private string $storedSecret;

    /**
     * @var string[]
     *
     * @ORM\Column(name="events", type="json")
     */
    private array $events = [];

    /**
     * @ORM\Column(name="enabled", type="boolean")
     */
    private bool $enabled = true;

    /**
     * @ORM\Column(name="created_at", type="datetime")
     */
    private DateTime $createdAt;

    /**
     * @ORM\Column(name="updated_at", type="datetime")
     */
    private DateTime $updatedAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }

    public function getSecretHeader(): string
    {
        return $this->secretHeader;
    }

    public function setSecretHeader(string $secretHeader): void
    {
        $this->secretHeader = $secretHeader;
    }

    public function getStoredSecret(): string
    {
        return $this->storedSecret;
    }

    public function setStoredSecret(string $storedSecret): void
    {
        $this->storedSecret = $storedSecret;
    }

    /**
     * @return string[]
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /**
     * @param string[] $events
     */
    public function setEvents(array $events): void
    {
        $this->events = array_values(array_unique($events));
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTime $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getUpdatedAt(): DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTime $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }
}
