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
 * One message in a home-town request's thread: an HR note asking for more information, or the applicant's reply.
 * created_at is UTC. The author is null once their employee is purged.
 *
 * @ORM\Table(name="ohrm_wfo_hometown_note")
 * @ORM\Entity
 */
class WfoHometownNote
{
    public const KIND_HR_NOTE = 'HR_NOTE';
    public const KIND_REPLY = 'REPLY';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoHometownRequest", inversedBy="notes")
     * @ORM\JoinColumn(name="request_id", referencedColumnName="id", nullable=false)
     */
    private WfoHometownRequest $request;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Employee")
     * @ORM\JoinColumn(name="author_emp_number", referencedColumnName="emp_number", nullable=true)
     */
    private ?Employee $author = null;

    /**
     * @ORM\Column(name="kind", type="string", length=16)
     */
    private string $kind;

    /**
     * @ORM\Column(name="note", type="text")
     */
    private string $note;

    /**
     * @ORM\Column(name="created_at", type="datetime")
     */
    private DateTimeInterface $createdAt;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRequest(): WfoHometownRequest
    {
        return $this->request;
    }

    public function setRequest(WfoHometownRequest $request): self
    {
        $this->request = $request;
        return $this;
    }

    public function getAuthor(): ?Employee
    {
        return $this->author;
    }

    public function setAuthor(?Employee $author): self
    {
        $this->author = $author;
        return $this;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): self
    {
        $this->kind = $kind;
        return $this;
    }

    public function getNote(): string
    {
        return $this->note;
    }

    public function setNote(string $note): self
    {
        $this->note = $note;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeInterface $createdAt): self
    {
        $this->createdAt = $createdAt;
        return $this;
    }
}
