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

use Doctrine\ORM\Mapping as ORM;
use OrangeHRM\Wfo\Traits\Entity\WfoAuditTrait;

/**
 * Fork patch (WFO)
 * A file of an exception or a home-town request, stored like ClaimAttachment (NFR-10). file_type comes from finfo
 *
 * @ORM\Table(name="ohrm_wfo_attachment")
 * @ORM\Entity
 */
class WfoAttachment
{
    use WfoAuditTrait;

    public const OWNER_EXCEPTION = 'EXCEPTION';
    public const OWNER_HOMETOWN = 'HOMETOWN';

    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\Employee")
     * @ORM\JoinColumn(name="emp_number", referencedColumnName="emp_number", nullable=false)
     */
    private Employee $employee;

    /**
     * @ORM\Column(name="owner_type", type="string", length=32)
     */
    private string $ownerType;

    /**
     * @ORM\Column(name="owner_id", type="integer")
     */
    private int $ownerId;

    /**
     * @ORM\Column(name="file_name", type="string", length=100)
     */
    private string $fileName;

    /**
     * @ORM\Column(name="file_type", type="string", length=100)
     */
    private string $fileType;

    /**
     * @ORM\Column(name="file_size", type="integer")
     */
    private int $fileSize;

    /**
     * @var string|resource
     * @ORM\Column(name="content", type="blob")
     */
    private $content;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmployee(): Employee
    {
        return $this->employee;
    }

    public function setEmployee(Employee $employee): self
    {
        $this->employee = $employee;
        return $this;
    }

    public function getOwnerType(): string
    {
        return $this->ownerType;
    }

    public function setOwnerType(string $ownerType): self
    {
        $this->ownerType = $ownerType;
        return $this;
    }

    public function getOwnerId(): int
    {
        return $this->ownerId;
    }

    public function setOwnerId(int $ownerId): self
    {
        $this->ownerId = $ownerId;
        return $this;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function setFileName(string $fileName): self
    {
        $this->fileName = $fileName;
        return $this;
    }

    public function getFileType(): string
    {
        return $this->fileType;
    }

    public function setFileType(string $fileType): self
    {
        $this->fileType = $fileType;
        return $this;
    }

    public function getFileSize(): int
    {
        return $this->fileSize;
    }

    public function setFileSize(int $fileSize): self
    {
        $this->fileSize = $fileSize;
        return $this;
    }

    /**
     * @return string|resource
     */
    public function getContent()
    {
        return $this->content;
    }

    /**
     * @param string|resource $content
     */
    public function setContent($content): self
    {
        $this->content = $content;
        return $this;
    }
}
