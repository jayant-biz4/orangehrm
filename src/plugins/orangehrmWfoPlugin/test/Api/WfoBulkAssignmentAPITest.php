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

namespace OrangeHRM\Tests\Wfo\Api;

use DateTime;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Wfo\Service\AbstractWfoEmployeeSetupTestCase;
use OrangeHRM\Wfo\Api\WfoBulkAssignmentAPI;
use OrangeHRM\Wfo\Service\AssignmentService;

/**
 * @group Wfo
 * @group APIv2
 */
class WfoBulkAssignmentAPITest extends AbstractWfoEmployeeSetupTestCase
{
    private function api(array $query = [], array $attributes = []): WfoBulkAssignmentAPI
    {
        return new WfoBulkAssignmentAPI(new Request(new HttpRequest($query, [], $attributes)));
    }

    public function testListIsNewestFirstAndPaged(): void
    {
        $first = (new AssignmentService())->assignBulk(['subunitIds' => [2]], 1, new DateTime('2026-12-14'));
        $second = (new AssignmentService())->assignBulk(['subunitIds' => [5, 4]], null, new DateTime('2026-12-21'));

        $result = $this->api()->getAll();
        $data = $result->normalize();
        $this->assertEquals(['total' => 2], $result->getMeta()->all());
        $this->assertEquals(
            [$second['bulkAssignment']->getId(), $first['bulkAssignment']->getId()],
            array_column($data, 'id')
        );
        $this->assertNull($data[0]['policy']);
        $this->assertEquals(
            ['subunitIds' => [['id' => 5, 'name' => 'HR Operations'], ['id' => 4, 'name' => 'Platform']]],
            (array)$data[0]['filters']
        );
        $this->assertEquals(['userName' => 'hema', 'employeeName' => 'Hema Ops'], $data[1]['createdBy']);
        $this->assertEquals(1, $data[1]['assignedCount']);
        $this->assertEquals(1, $data[1]['skippedCount']);

        $this->assertEquals(
            [$first['bulkAssignment']->getId()],
            array_column($this->api(['limit' => 1, 'offset' => 1])->getAll()->normalize(), 'id')
        );
    }

    public function testOneRunListsItsAssignedAndSkippedEmployees(): void
    {
        $run = (new AssignmentService())->assignBulk(['subunitIds' => [2]], 1, new DateTime('2026-12-14'));
        $this->getEntityManager()->clear();

        $result = $this->api([], ['id' => $run['bulkAssignment']->getId()])->getOne();
        $this->assertEquals('Standard', $result->normalize()['policy']['name']);
        $this->assertEquals(
            [
                'assigned' => [['empNumber' => 2, 'name' => 'Ravi Rao', 'employeeId' => 'E002']],
                'skipped' => [[
                    'empNumber' => 1,
                    'name' => 'Hema Ops',
                    'employeeId' => 'E001',
                    'reason' => AssignmentService::SELF_CHANGE_MESSAGE,
                ]],
            ],
            $result->getMeta()->all()
        );
    }

    public function testUnknownRunIsNotFound(): void
    {
        $this->expectException(RecordNotFoundException::class);
        $this->api([], ['id' => 999])->getOne();
    }
}
