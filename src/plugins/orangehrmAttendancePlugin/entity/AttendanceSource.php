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

/**
 * Fork patch (attendance sources): where a punch can come from (web, eSSL device, ...).
 * See docs/fork-attendance-sources.md
 *
 * @ORM\Table(name="ohrm_attendance_source")
 * @ORM\Entity
 */
class AttendanceSource
{
    /**
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue(strategy="AUTO")
     */
    private int $id;

    /**
     * @ORM\Column(name="source_key", type="string", length=30, unique=true)
     */
    private string $sourceKey;

    /**
     * Module (ohrm_module.name) of the plugin that owns it; null for a built-in source
     * @ORM\Column(name="module_name", type="string", length=30, nullable=true)
     */
    private ?string $moduleName = null;

    /**
     * @ORM\Column(name="office_presence", type="boolean", options={"default" : 0})
     */
    private bool $officePresence = false;

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    public function setSourceKey(string $sourceKey): void
    {
        $this->sourceKey = $sourceKey;
    }

    public function getModuleName(): ?string
    {
        return $this->moduleName;
    }

    public function setModuleName(?string $moduleName): void
    {
        $this->moduleName = $moduleName;
    }

    public function isOfficePresence(): bool
    {
        return $this->officePresence;
    }

    public function setOfficePresence(bool $officePresence): void
    {
        $this->officePresence = $officePresence;
    }
}
