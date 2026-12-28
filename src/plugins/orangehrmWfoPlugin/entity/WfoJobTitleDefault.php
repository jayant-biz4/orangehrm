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
 * Fork patch (WFO)
 *
 * @ORM\Table(name="ohrm_wfo_job_title_default")
 * @ORM\Entity
 */
class WfoJobTitleDefault
{
    /**
     * @ORM\Id
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\JobTitle")
     * @ORM\JoinColumn(name="job_title_id", referencedColumnName="id", nullable=false)
     */
    private JobTitle $jobTitle;

    /**
     * @ORM\ManyToOne(targetEntity="OrangeHRM\Entity\WfoPolicy")
     * @ORM\JoinColumn(name="policy_id", referencedColumnName="id", nullable=false)
     */
    private WfoPolicy $policy;

    public function getJobTitle(): JobTitle
    {
        return $this->jobTitle;
    }

    public function setJobTitle(JobTitle $jobTitle): self
    {
        $this->jobTitle = $jobTitle;
        return $this;
    }

    public function getPolicy(): WfoPolicy
    {
        return $this->policy;
    }

    public function setPolicy(WfoPolicy $policy): self
    {
        $this->policy = $policy;
        return $this;
    }
}
