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

use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * Fork patch (WFO)
 * One read of an attachment (FR-8.2), written in the transaction that serves the file. accessed_at is UTC
 *
 * @ORM\Table(name="ohrm_wfo_attachment_access")
 * @ORM\Entity
 */
class WfoAttachmentAccess
{
    public const ACTION_VIEW = 'VIEW';
    public const ACTION_DOWNLOAD = 'DOWNLOAD';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoAttachment")
     * @ORM\JoinColumn(name="attachment_id", referencedColumnName="id", nullable=false)
     */
    private WfoAttachment $attachment;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\User")
     * @ORM\JoinColumn(name="user_id", referencedColumnName="id", nullable=true)
     */
    private ?User $user = null;

    /**
     * @ORM\Column(name="action", type="string", length=16)
     */
    private string $action;

    /**
     * @ORM\Column(name="accessed_at", type="datetime")
     */
    private DateTimeInterface $accessedAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAttachment(): WfoAttachment
    {
        return $this->attachment;
    }

    public function setAttachment(WfoAttachment $attachment): self
    {
        $this->attachment = $attachment;
        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;
        return $this;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function setAction(string $action): self
    {
        $this->action = $action;
        return $this;
    }

    public function getAccessedAt(): DateTimeInterface
    {
        return $this->accessedAt;
    }

    public function setAccessedAt(DateTimeInterface $accessedAt): self
    {
        $this->accessedAt = $accessedAt;
        return $this;
    }
}
