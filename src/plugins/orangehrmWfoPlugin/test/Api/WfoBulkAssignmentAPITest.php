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
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoBulkAssignment;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Wfo\Service\AbstractWfoEmployeeSetupTestCase;
use OrangeHRM\Wfo\Api\WfoBulkAssignmentAPI;
use OrangeHRM\Wfo\Dao\WfoBulkAssignmentDao;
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

    /**
     * A run of the bulk assign form, which assignment rules replaced: such runs stay viewable
     */
    private function manualRun(): WfoBulkAssignment
    {
        $run = new WfoBulkAssignment();
        $run->setPolicy($this->getEntityManager()->getReference(WfoPolicy::class, 1));
        $run->setEffectiveFrom(new DateTime('2026-12-14'));
        $run->setFilters(['subunitIds' => [['id' => 2, 'name' => 'HR']]]);
        $run->setAssignedCount(0);
        $run->setSkippedCount(1);
        $run->setCreatedBy($this->getEntityManager()->getReference(User::class, 1));
        $run->setCreatedAt(new DateTime('2026-12-01 10:00:00'));
        return (new WfoBulkAssignmentDao())->saveBulkAssignment(
            $run,
            [['empNumber' => 1, 'reason' => AssignmentService::SELF_CHANGE_MESSAGE]]
        );
    }

    private function ruleRun(): WfoBulkAssignment
    {
        $choices = [1 => ['policyId' => 1, 'ruleId' => null], 2 => ['policyId' => 1, 'ruleId' => null]];
        return (new AssignmentService())->assignByRules($choices, new DateTime('2026-12-14'), [])['bulkAssignment'];
    }

    public function testListIsNewestFirstAndPaged(): void
    {
        $first = $this->manualRun();
        $second = $this->ruleRun();

        $result = $this->api()->getAll();
        $data = $result->normalize();
        $this->assertEquals(['total' => 2], $result->getMeta()->all());
        $this->assertEquals([$second->getId(), $first->getId()], array_column($data, 'id'));
        $this->assertNull($data[0]['policy']);
        $this->assertEquals(AssignmentService::ASSIGNMENT_RULES_FILTERS, (array)$data[0]['filters']);
        $this->assertEquals('Standard', $data[1]['policy']['name']);
        $this->assertEquals(['subunitIds' => [['id' => 2, 'name' => 'HR']]], (array)$data[1]['filters']);
        $this->assertEquals(['userName' => 'hema', 'employeeName' => 'Hema Ops'], $data[1]['createdBy']);
        $this->assertEquals(1, $data[0]['assignedCount']);
        $this->assertEquals(1, $data[0]['skippedCount']);

        $this->assertEquals(
            [$first->getId()],
            array_column($this->api(['limit' => 1, 'offset' => 1])->getAll()->normalize(), 'id')
        );
    }

    public function testOneRunListsItsAssignedAndSkippedEmployees(): void
    {
        $run = $this->ruleRun();
        $this->getEntityManager()->clear();

        $result = $this->api([], ['id' => $run->getId()])->getOne();
        $this->assertNull($result->normalize()['policy']);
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

    public function testAManualRunStaysViewable(): void
    {
        $run = $this->manualRun();
        $this->getEntityManager()->clear();

        $result = $this->api([], ['id' => $run->getId()])->getOne();
        $this->assertEquals('Standard', $result->normalize()['policy']['name']);
        $this->assertEquals([], $result->getMeta()->all()['assigned']);
        $this->assertEquals([1], array_column($result->getMeta()->all()['skipped'], 'empNumber'));
    }

    public function testUnknownRunIsNotFound(): void
    {
        $this->expectException(RecordNotFoundException::class);
        $this->api([], ['id' => 999])->getOne();
    }
}
