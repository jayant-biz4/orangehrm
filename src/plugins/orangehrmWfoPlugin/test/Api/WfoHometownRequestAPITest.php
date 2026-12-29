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

use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Api\WfoHometownPreviewAPI;
use OrangeHRM\Wfo\Api\WfoHometownRequestAPI;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;

/**
 * Fork patch (WFO)
 * /api/v2/wfo/hometown-requests and /hometown-preview. Employees of WfoEvaluation.yaml; now is Tue 2027-01-12.
 * Report-to (setUp): 1 supervises 2 (direct) and 4 (terminated) and 5 (another reporting method); 2 supervises 3.
 * Employee 6 (user 90) acts as WFO HR or Viewer. Who may call (WfoHr writes, WfoViewer and Supervisor read)
 * comes from the data groups (WfoApiPermissionTest); this test covers what each caller sees.
 * @group Wfo
 * @group APIv2
 */
class WfoHometownRequestAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::populate($this);
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
    }

    protected function tearDown(): void
    {
        self::cleanUp($this);
        parent::tearDown();
    }

    public static function populate(KernelTestCase $test): void
    {
        AttachmentServiceTest::populate($test);
        TestDataService::truncateSpecificTables([WfoHometownNote::class, WfoHometownRequest::class, WfoHistory::class]);
        $connection = $test->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_emp_reportto');
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_emp_reporting_method (reporting_method_id, reporting_method_name) VALUES (1, 'Direct'), (2, 'Indirect')"
        );
        foreach ([[1, 2, 1], [1, 4, 1], [1, 5, 2], [2, 3, 1]] as [$supervisor, $subordinate, $method]) {
            $connection->insert('hs_hr_emp_reportto', [
                'erep_sup_emp_number' => $supervisor,
                'erep_sub_emp_number' => $subordinate,
                'erep_reporting_mode' => $method,
            ]);
        }
        $connection->executeStatement('INSERT IGNORE INTO ohrm_emp_termination_reason (id, name) VALUES (1, \'Other\')');
        $connection->insert('ohrm_emp_termination', ['emp_number' => 4, 'reason_id' => 1, 'termination_date' => '2027-01-10']);
        $connection->update('hs_hr_employee', ['termination_id' => $connection->lastInsertId()], ['emp_number' => 4]);
    }

    public static function cleanUp(KernelTestCase $test): void
    {
        $connection = $test->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM hs_hr_emp_reportto');
        $connection->executeStatement('UPDATE hs_hr_employee SET termination_id = NULL');
        $connection->executeStatement('DELETE FROM ohrm_emp_termination');
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.hometown_visibility'");
        TestDataService::truncateSpecificTables([WfoHometownNote::class, WfoHometownRequest::class, WfoHistory::class]);
        AttachmentServiceTest::cleanUp($test);
    }

    public static function insertRequest(
        KernelTestCase $test,
        int $empNumber,
        string $from,
        string $to,
        string $status = WfoHometownRequest::STATUS_PENDING
    ): int {
        $connection = $test->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_hometown_request', [
            'emp_number' => $empNumber,
            'requested_from' => $from,
            'requested_to' => $to,
            'from_date' => $from,
            'to_date' => $to,
            'home_town' => 'Nagpur',
            'reason' => 'Father unwell',
            'status' => $status,
            'source' => WfoHometownRequest::SOURCE_EMPLOYEE,
            'created_at' => '2027-01-10 00:00:00',
        ]);
        return (int)$connection->lastInsertId();
    }

    private function api(array $query = [], array $body = [], array $attributes = []): WfoHometownRequestAPI
    {
        return new WfoHometownRequestAPI(new Request(new HttpRequest($query, $body, $attributes)));
    }

    /**
     * One request each for employees 2, 3, 4 (terminated) and 5
     * @return array<int, int> emp number => request id
     */
    private function insertOnePerEmployee(): array
    {
        $ids = [];
        foreach ([2, 3, 4, 5] as $i => $empNumber) {
            $ids[$empNumber] = self::insertRequest($this, $empNumber, '2027-01-1' . (4 + $i), '2027-01-2' . $i);
        }
        return $ids;
    }

    private function listedEmployees(array $query = []): array
    {
        $result = $this->api($query)->getAll();
        $empNumbers = array_map(fn (array $row) => $row['employee']['empNumber'], $result->normalize());
        sort($empNumbers);
        $this->assertSame(count($empNumbers), $result->getMeta()->get('total'));
        return $empNumbers;
    }

    private function assertNotFound(callable $fn): void
    {
        try {
            $fn();
            $this->fail('RecordNotFoundException expected');
        } catch (RecordNotFoundException $e) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Review Focus 1: A (1) supervises B (2), who supervises C (3). A sees B's request, never C's (no chain);
     * B sees C's. A terminated reportee (4) is out of scope; another reporting method (5) is in.
     */
    public function testSupervisorSeesDirectReporteesOnly(): void
    {
        $this->insertOnePerEmployee();
        AttachmentServiceTest::actAs($this, 1, 92);
        $this->assertSame([2, 5], $this->listedEmployees());
        // a filter can't widen the scope
        $this->assertSame([], $this->listedEmployees(['empNumber' => 3]));
        $this->assertSame([2], $this->listedEmployees(['empNumber' => 2]));

        AttachmentServiceTest::actAs($this, 2, 93);
        $this->assertSame([3], $this->listedEmployees());

        // no reportees, and a user with no employee: nothing
        AttachmentServiceTest::actAs($this, 3, 91);
        $this->assertSame([], $this->listedEmployees());
        AttachmentServiceTest::actAs($this, null, 94);
        $this->assertSame([], $this->listedEmployees());
    }

    public function testSupervisorGetOneOutsideScope404(): void
    {
        $ids = $this->insertOnePerEmployee();
        AttachmentServiceTest::actAs($this, 1, 92);
        $this->assertSame(2, $this->api([], [], ['id' => $ids[2]])->getOne()->normalize()['employee']['empNumber']);
        foreach ([3, 4] as $empNumber) {
            $this->assertNotFound(fn () => $this->api([], [], ['id' => $ids[$empNumber]])->getOne());
        }
        $this->assertNotFound(fn () => $this->api([], [], ['id' => 999999])->getOne());
    }

    public function testViewerSeesAll(): void
    {
        $ids = $this->insertOnePerEmployee();
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_VIEWER]);
        $this->assertSame([2, 3, 4, 5], $this->listedEmployees());
        $this->assertSame(3, $this->api([], [], ['id' => $ids[3]])->getOne()->normalize()['employee']['empNumber']);
        // a viewer who is also a supervisor sees all
        AttachmentServiceTest::actAs($this, 1, 92, [WfoRoleResolver::ROLE_VIEWER]);
        $this->assertSame([2, 3, 4, 5], $this->listedEmployees());
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $this->assertSame([2, 3, 4, 5], $this->listedEmployees());
    }

    public function testListFiltersAndModel(): void
    {
        $pending = self::insertRequest($this, 3, '2027-01-18', '2027-01-22');
        self::insertRequest($this, 3, '2027-02-01', '2027-02-05', WfoHometownRequest::STATUS_REJECTED);
        self::insertRequest($this, 2, '2027-01-25', '2027-01-29', WfoHometownRequest::STATUS_APPROVED);
        $this->getEntityManager()->getConnection()->update(
            'ohrm_wfo_hometown_request',
            ['consulted' => '[1,2,999]'],
            ['id' => $pending]
        );

        $rows = fn (array $query) => array_map(
            fn (array $row) => $row['employee']['empNumber'] . ' ' . $row['fromDate'],
            $this->api($query)->getAll()->normalize()
        );
        $this->assertSame(['3 2027-02-01', '2 2027-01-25', '3 2027-01-18'], $rows([]));
        $this->assertSame(['3 2027-01-18', '3 2027-02-01', '2 2027-01-25'], $rows(['pendingFirst' => 'true']));
        $this->assertSame(['2 2027-01-25'], $rows(['status' => 'APPROVED']));
        $this->assertSame(['3 2027-02-01', '3 2027-01-18'], $rows(['empNumber' => 3]));
        $this->assertSame(['2 2027-01-25', '3 2027-01-18'], $rows(['fromDate' => '2027-01-20', 'toDate' => '2027-01-31']));
        $this->assertSame(['2 2027-01-25'], $rows(['locationId' => 1]));

        $row = $this->api([], [], ['id' => $pending])->getOne()->normalize();
        $this->assertSame(
            ['empNumber' => 3, 'firstName' => 'Cid', 'lastName' => 'Absent', 'employeeId' => 'E003', 'terminationId' => null],
            $row['employee']
        );
        $this->assertSame(
            ['2027-01-18', '2027-01-22', '2027-01-18', '2027-01-22', 'Nagpur', 'Father unwell', 'PENDING', 'EMPLOYEE'],
            [$row['requestedFrom'], $row['requestedTo'], $row['fromDate'], $row['toDate'], $row['homeTown'],
                $row['reason'], $row['status'], $row['source']]
        );
        // Mon 18 .. Fri 22: the work week's five working days
        $this->assertSame(5, $row['workDays']);
        // a purged consulted manager is left out
        $this->assertSame(
            [['empNumber' => 1, 'firstName' => 'Asha', 'lastName' => 'Two'], ['empNumber' => 2, 'firstName' => 'Ben', 'lastName' => 'Present']],
            $row['consulted']
        );
        $this->assertSame([null, null, null, '2027-01-10T00:00:00Z', 0], [
            $row['decisionComment'], $row['decidedBy'], $row['decidedAt'], $row['createdAt'], $row['attachmentCount'],
        ]);
        $listed = $this->api(['empNumber' => 3, 'status' => 'PENDING'])->getAll()->normalize()[0];
        // a list leaves the thread out
        unset($row['notes']);
        $this->assertSame($row, $listed);
    }

    public function testHrRecordAndDecide(): void
    {
        $recorded = $this->api([], [
            'empNumber' => 3,
            'fromDate' => '2027-01-18',
            'toDate' => '2027-01-22',
            'homeTown' => 'Nagpur',
            'reason' => 'Father unwell (email)',
            'consulted' => [2],
        ])->create()->normalize();
        $this->assertSame(['APPROVED', 'HR', [2]], [
            $recorded['status'], $recorded['source'], array_column($recorded['consulted'], 'empNumber'),
        ]);
        $this->assertSame(['empNumber' => 6, 'name' => 'Fay Unassigned'], $recorded['decidedBy']);

        // END: shortened to Wed 20
        $ended = $this->api([], ['action' => 'END', 'toDate' => '2027-01-20', 'comment' => 'Back early'], ['id' => $recorded['id']])
            ->update()->normalize();
        $this->assertSame(['APPROVED', '2027-01-20', '2027-01-22'], [$ended['status'], $ended['toDate'], $ended['requestedTo']]);

        // APPROVE a shorter range, REJECT with a comment
        $pending = self::insertRequest($this, 2, '2027-02-01', '2027-02-10');
        $approved = $this->api([], ['action' => 'APPROVE', 'fromDate' => '2027-02-02', 'toDate' => '2027-02-05', 'comment' => 'Ok'], ['id' => $pending])
            ->update()->normalize();
        $this->assertSame(['APPROVED', '2027-02-02', '2027-02-05', 'Ok'], [
            $approved['status'], $approved['fromDate'], $approved['toDate'], $approved['decisionComment'],
        ]);
        $other = self::insertRequest($this, 2, '2027-03-01', '2027-03-05');
        $rejected = $this->api([], ['action' => 'REJECT', 'comment' => 'Team short'], ['id' => $other])->update()->normalize();
        $this->assertSame('REJECTED', $rejected['status']);

        // CANCEL an approved one; a final one can't change any more (403, ruling)
        $cancelled = $this->api([], ['action' => 'CANCEL', 'reason' => 'Trip off'], ['id' => $pending])->update()->normalize();
        $this->assertSame('CANCELLED', $cancelled['status']);
        try {
            $this->api([], ['action' => 'APPROVE'], ['id' => $other])->update();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->addToAssertionCount(1);
        }
        $this->assertNotFound(fn () => $this->api([], ['action' => 'CANCEL'], ['id' => 999999])->update());
    }

    public function testBlankManagerCommentsClearOmittedKeep(): void
    {
        $kept = self::insertRequest($this, 2, '2027-03-01', '2027-03-05');
        $this->api([], ['action' => 'SEND_BACK', 'note' => 'n', 'managerComments' => 'first'], ['id' => $kept])->update();
        $this->assertSame('first', $this->api([], ['action' => 'REJECT', 'comment' => 'c'], ['id' => $kept])
            ->update()->normalize()['managerComments']);

        $cleared = self::insertRequest($this, 2, '2027-03-10', '2027-03-12');
        $this->api([], ['action' => 'SEND_BACK', 'note' => 'n', 'managerComments' => 'first'], ['id' => $cleared])->update();
        $this->assertNull($this->api([], ['action' => 'REJECT', 'comment' => 'c', 'managerComments' => ''], ['id' => $cleared])
            ->update()->normalize()['managerComments']);
    }

    public function testHrResponseShowsManagerCommentsAndNotes(): void
    {
        $id = self::insertRequest($this, 2, '2027-02-01', '2027-02-10');
        $sent = $this->api([], [
            'action' => 'SEND_BACK',
            'note' => 'Please attach the invoice',
            'consulted' => [3],
            'managerComments' => 'PM wants the dates cut',
        ], ['id' => $id])->update()->normalize();
        $this->assertSame(['INFO_REQUESTED', 'PM wants the dates cut', [3]], [
            $sent['status'], $sent['managerComments'], array_column($sent['consulted'], 'empNumber'),
        ]);
        $this->assertCount(1, $sent['notes']);
        $this->assertSame(['HR_NOTE', 'Please attach the invoice', 6, 'Fay'], [
            $sent['notes'][0]['kind'],
            $sent['notes'][0]['note'],
            $sent['notes'][0]['author']['empNumber'],
            $sent['notes'][0]['author']['firstName'],
        ]);
        $this->assertArrayHasKey('terminationId', $sent['notes'][0]['author']);

        // single resource and filter by the new status; lists carry managerComments, not the thread
        $one = $this->api([], [], ['id' => $id])->getOne()->normalize();
        $this->assertSame($sent['notes'], $one['notes']);
        $rows = $this->api(['status' => 'INFO_REQUESTED'])->getAll()->normalize();
        $this->assertSame([$id], array_column($rows, 'id'));
        $this->assertSame('PM wants the dates cut', $rows[0]['managerComments']);
        $this->assertArrayNotHasKey('notes', $rows[0]);

        // the note is required, within 1000 characters; managerComments within 2000
        $rules = $this->api([], ['action' => 'SEND_BACK'], ['id' => $id])->getValidationRuleForUpdate();
        $this->assertTrue(Validator::validate(['id' => $id, 'action' => 'SEND_BACK', 'note' => 'x'], $rules));
        foreach ([[], ['note' => str_repeat('x', 1001)], ['note' => 'x', 'managerComments' => str_repeat('x', 2001)]] as $extra) {
            try {
                Validator::validate(['id' => $id, 'action' => 'SEND_BACK'] + $extra, $rules);
                $this->fail('InvalidParamException expected');
            } catch (InvalidParamException $e) {
                $this->addToAssertionCount(1);
            }
        }

        // approving waits for the resubmit; rejecting does not
        try {
            $this->api([], ['action' => 'APPROVE'], ['id' => $id])->update();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->addToAssertionCount(1);
        }
        $rejected = $this->api([], ['action' => 'REJECT', 'comment' => 'No', 'managerComments' => 'DM no'], ['id' => $id])
            ->update()->normalize();
        $this->assertSame(['REJECTED', 'DM no'], [$rejected['status'], $rejected['managerComments']]);

        $recorded = $this->api([], [
            'empNumber' => 3,
            'fromDate' => '2027-01-18',
            'toDate' => '2027-01-22',
            'homeTown' => 'Nagpur',
            'reason' => 'Email',
            'managerComments' => 'DM okayed',
        ])->create()->normalize();
        $this->assertSame('DM okayed', $recorded['managerComments']);
    }

    /**
     * Ruling: HR's working notes are not shown to the applicant, even as WFO HR or Viewer themselves (employee 6)
     */
    public function testApplicantWhoIsHrOrViewerDoesNotSeeConsultedAndManagerComments(): void
    {
        $own = self::insertRequest($this, 6, '2027-02-01', '2027-02-05');
        $other = self::insertRequest($this, 2, '2027-02-08', '2027-02-12');
        $connection = $this->getEntityManager()->getConnection();
        foreach ([$own, $other] as $id) {
            $connection->update(
                'ohrm_wfo_hometown_request',
                ['consulted' => '[1,2]', 'manager_comments' => 'PM said no'],
                ['id' => $id]
            );
        }
        foreach ([WfoRoleResolver::ROLE_HR, WfoRoleResolver::ROLE_VIEWER] as $role) {
            AttachmentServiceTest::actAs($this, 6, 90, [$role]);
            $one = $this->api([], [], ['id' => $own])->getOne()->normalize();
            $this->assertArrayNotHasKey('consulted', $one);
            $this->assertArrayNotHasKey('managerComments', $one);
            $rows = array_column($this->api()->getAll()->normalize(), null, 'id');
            $this->assertArrayNotHasKey('consulted', $rows[$own]);
            $this->assertArrayNotHasKey('managerComments', $rows[$own]);
            // someone else's request still shows them
            $this->assertSame('PM said no', $rows[$other]['managerComments']);
            $this->assertSame([1, 2], array_column($rows[$other]['consulted'], 'empNumber'));
            $this->assertSame(
                'PM said no',
                $this->api([], [], ['id' => $other])->getOne()->normalize()['managerComments']
            );
        }
    }

    public function testHrCanNotActOnTheirOwnRequest(): void
    {
        $own = self::insertRequest($this, 6, '2027-01-18', '2027-01-22');
        foreach ([['action' => 'APPROVE'], ['action' => 'REJECT', 'comment' => 'No'], ['action' => 'SEND_BACK', 'note' => 'More'], ['action' => 'CANCEL']] as $body) {
            try {
                $this->api([], $body, ['id' => $own])->update();
                $this->fail('ForbiddenException expected');
            } catch (ForbiddenException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPreview(): void
    {
        AttachmentServiceTest::insertException($this, 3, '2027-01-19');
        $api = new WfoHometownPreviewAPI(new Request(new HttpRequest(
            ['empNumber' => 3, 'fromDate' => '2027-01-18', 'toDate' => '2027-01-22'],
            [],
            ['id' => 0]
        )));
        $this->assertSame(
            ['exceptions' => ['2027-01-19'], 'makeups' => [], 'warn' => false, 'workDays' => 5],
            $api->getOne()->normalize()
        );
    }
}
