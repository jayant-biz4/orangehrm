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
 * Fork patch (attendance sources): what a save changes in a record's sources. A null origin keeps that punch's
 * source; an edited flag marks that someone changed that punch's date or time.
 */
class SourceChange
{
    private ?PunchOrigin $in;
    private ?PunchOrigin $out;
    private bool $inEdited;
    private bool $outEdited;

    public function __construct(
        ?PunchOrigin $in = null,
        ?PunchOrigin $out = null,
        bool $inEdited = false,
        bool $outEdited = false
    ) {
        $this->in = $in;
        $this->out = $out;
        $this->inEdited = $inEdited;
        $this->outEdited = $outEdited;
    }

    public function getIn(): ?PunchOrigin
    {
        return $this->in;
    }

    public function getOut(): ?PunchOrigin
    {
        return $this->out;
    }

    public function isInEdited(): bool
    {
        return $this->inEdited;
    }

    public function isOutEdited(): bool
    {
        return $this->outEdited;
    }
}
