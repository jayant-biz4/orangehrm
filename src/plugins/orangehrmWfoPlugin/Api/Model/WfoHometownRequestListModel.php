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

namespace OrangeHRM\Wfo\Api\Model;

use OrangeHRM\Core\Api\V2\Serializer\CollectionNormalizable;
use OrangeHRM\Entity\WfoAttachment;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Wfo\Dao\WfoAttachmentDao;
use OrangeHRM\Wfo\Dao\WfoHometownDao;
use OrangeHRM\Wfo\Dao\WfoInputDao;

/**
 * Fork patch (WFO)
 * A page of home-town requests, each as WfoHometownRequestModel: the attachment counts, consulted names and work
 * week are read once for the page, not once per row.
 */
class WfoHometownRequestListModel implements CollectionNormalizable
{
    /**
     * @var WfoHometownRequest[]
     */
    private array $requests;

    /**
     * @param WfoHometownRequest[] $requests
     */
    public function __construct(array $requests)
    {
        $this->requests = $requests;
    }

    public function toArray(): array
    {
        $ids = array_map(fn (WfoHometownRequest $request) => $request->getId(), $this->requests);
        $counts = (new WfoAttachmentDao())->countAttachmentsByOwner(WfoAttachment::OWNER_HOMETOWN, $ids);
        $names = [];
        if ($this->withConsulted()) {
            $consulted = array_values(array_unique(array_merge(
                [],
                ...array_map(fn (WfoHometownRequest $request) => $request->getConsulted() ?? [], $this->requests)
            )));
            $names = (new WfoHometownDao())->getEmployeeNames($consulted);
        }
        $workWeek = (new WfoInputDao())->getWorkWeek();
        return array_map(
            function (WfoHometownRequest $request) use ($counts, $names, $workWeek) {
                $row = (new WfoHometownRequestModel(
                    $request,
                    $counts[$request->getId()] ?? 0,
                    $names,
                    $workWeek,
                    false
                ))->toArray();
                if (!$this->withConsulted()) {
                    unset($row['consulted'], $row['managerComments']);
                }
                return $row;
            },
            $this->requests
        );
    }

    /**
     * Whether rows name the managers WFO HR consulted and what they said (not shown to the employee, on /my)
     */
    protected function withConsulted(): bool
    {
        return true;
    }
}
