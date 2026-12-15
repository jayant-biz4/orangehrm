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

namespace OrangeHRM\Attendance\Source;

/**
 * Fork patch (attendance sources): the code side of a source. The facts (owner module, office presence) are in
 * ohrm_attendance_source; this carries the behaviour. See docs/fork-attendance-sources.md
 */
class AttendanceSourceDefinition
{
    private string $key;
    private ?string $moduleName;
    private ?string $dayStart;
    private ?string $oauthClientIdsConfigKey;

    /**
     * @param string $key ohrm_attendance_source.source_key
     * @param string|null $moduleName ohrm_module.name of the owning plugin; null for a built-in source
     * @param string|null $dayStart H:i, when the source's work day starts; null = midnight
     * @param string|null $oauthClientIdsConfigKey hs_hr_config key holding a JSON list of OAuth client ids
     *     (ohrm_oauth2_client.id) whose punches come from this source
     */
    public function __construct(string $key, ?string $moduleName, ?string $dayStart, ?string $oauthClientIdsConfigKey)
    {
        $this->key = $key;
        $this->moduleName = $moduleName;
        $this->dayStart = $dayStart;
        $this->oauthClientIdsConfigKey = $oauthClientIdsConfigKey;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getModuleName(): ?string
    {
        return $this->moduleName;
    }

    public function getDayStart(): ?string
    {
        return $this->dayStart;
    }

    public function getOauthClientIdsConfigKey(): ?string
    {
        return $this->oauthClientIdsConfigKey;
    }
}
