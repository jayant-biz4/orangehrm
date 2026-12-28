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

use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Api\WfoHistoryAPI;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;

/**
 * /api/v2/wfo/history. Employees of WfoEvaluation.yaml; employee 3 is user 91 (ESS), employee 6 is user 90 (HR).
 * @group Wfo
 * @group APIv2
 */
class WfoHistoryAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        AttachmentServiceTest::populate($this);
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_wfo_history');
        AttachmentServiceTest::actAs($this, 3, 91);
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_wfo_history');
        AttachmentServiceTest::cleanUp($this);
        parent::tearDown();
    }

    private function api(string $entity, int $entityId, array $query = []): WfoHistoryAPI
    {
        return new WfoHistoryAPI(new Request(new HttpRequest(
            ['entity' => $entity, 'entityId' => $entityId] + $query
        )));
    }

    private function insertHistory(string $entity, int $entityId, string $createdAt, ?int $userId, string $action = 'UPDATE'): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_history', [
            'entity' => $entity,
            'entity_id' => $entityId,
            'emp_number' => 3,
            'action' => $action,
            'old_value' => '{"status":"PENDING"}',
            'new_value' => '{"status":"APPROVED"}',
            'user_id' => $userId,
            'created_at' => $createdAt,
        ]);
    }

    public function testHrReadsAnyEntityNewestFirstWithUserNames(): void
    {
        $exceptionId = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        $this->insertHistory('exception', $exceptionId, '2027-01-10 01:00:00', 90, 'CREATE');
        $this->insertHistory('exception', $exceptionId, '2027-01-12 01:00:00', 91);
        $this->insertHistory('exception', $exceptionId, '2027-01-11 01:00:00', null);
        $this->insertHistory('assignment', 5, '2027-01-11 01:00:00', 90);
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE ohrm_user SET emp_number = NULL WHERE id = 91');
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);

        $result = $this->api('exception', $exceptionId)->getAll();
        $data = $result->normalize();
        $this->assertSame(3, $result->getMeta()->get('total'));
        $this->assertSame(
            ['2027-01-12T01:00:00Z', '2027-01-11T01:00:00Z', '2027-01-10T01:00:00Z'],
            array_column($data, 'createdAt')
        );
        // employee name, else user name, else none
        $this->assertSame('wfo-ess-91', $data[0]['user']['name']);
        $this->assertNull($data[1]['user']);
        $this->assertSame('Fay Unassigned', $data[2]['user']['name']);
        $this->assertSame(['status' => 'APPROVED'], $data[0]['newValue']);

        $other = $this->api('assignment', 5)->getAll()->normalize();
        $this->assertCount(1, $other);
    }

    public function testViewerReadsAnyEntity(): void
    {
        $this->insertHistory('assignment', 5, '2027-01-11 01:00:00', 90);
        AttachmentServiceTest::actAs($this, 2, 92, [WfoRoleResolver::ROLE_VIEWER]);
        $this->assertCount(1, $this->api('assignment', 5)->getAll()->normalize());
    }

    public function testPaging(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->insertHistory('assignment', 5, "2027-01-1$i 01:00:00", 90);
        }
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $result = $this->api('assignment', 5, ['limit' => 2, 'offset' => 1])->getAll();
        $this->assertSame(
            ['2027-01-12T01:00:00Z', '2027-01-11T01:00:00Z'],
            array_column($result->normalize(), 'createdAt')
        );
        $this->assertSame(3, $result->getMeta()->get('total'));
    }

    public function testEssReadsOwnExceptionHistory(): void
    {
        $own = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        $this->insertHistory('exception', $own, '2027-01-10 01:00:00', 91, WfoHistory::ACTION_CREATE);
        $result = $this->api('exception', $own)->getAll();
        $this->assertCount(1, $result->normalize());
        $this->assertSame(1, $result->getMeta()->get('total'));
    }

    public function testEssGetsNotFoundForAnotherEmployeesExceptionOrOtherEntities(): void
    {
        $other = AttachmentServiceTest::insertException($this, 2, '2027-01-07');
        $this->insertHistory('exception', $other, '2027-01-10 01:00:00', 90);
        $this->insertHistory('assignment', 5, '2027-01-10 01:00:00', 90);
        foreach ([['exception', $other], ['assignment', 5], ['exception', 999999]] as [$entity, $id]) {
            try {
                $this->api($entity, $id)->getAll();
                $this->fail('RecordNotFoundException expected');
            } catch (RecordNotFoundException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
