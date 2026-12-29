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
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Api\WfoMyHometownPreviewAPI;
use OrangeHRM\Wfo\Api\WfoMyHometownRequestAPI;
use Throwable;

/**
 * Fork patch (WFO)
 * /api/v2/wfo/my/hometown-requests and /my/hometown-preview, as employee 3 (user 91). Now is Tue 2027-01-12.
 * @group Wfo
 * @group APIv2
 */
class WfoMyHometownRequestAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        WfoHometownRequestAPITest::populate($this);
        AttachmentServiceTest::actAs($this, 3, 91);
    }

    protected function tearDown(): void
    {
        WfoHometownRequestAPITest::cleanUp($this);
        parent::tearDown();
    }

    private function api(array $query = [], array $body = [], array $attributes = []): WfoMyHometownRequestAPI
    {
        return new WfoMyHometownRequestAPI(new Request(new HttpRequest($query, $body, $attributes)));
    }

    private function assertThrows(string $class, callable $fn): void
    {
        try {
            $fn();
            $this->fail($class . ' expected');
        } catch (Throwable $e) {
            $this->assertInstanceOf($class, $e);
        }
    }

    public function testMyApplyAndCancel(): void
    {
        $body = ['fromDate' => '2027-01-18', 'toDate' => '2027-01-22', 'homeTown' => 'Nagpur', 'reason' => 'Father unwell'];
        $applied = $this->api([], $body)->create()->normalize();
        $this->assertSame([3, 'PENDING', 'EMPLOYEE', 5], [
            $applied['employee']['empNumber'], $applied['status'], $applied['source'], $applied['workDays'],
        ]);

        // only their own: someone else's is not found, in the list too
        $other = WfoHometownRequestAPITest::insertRequest($this, 2, '2027-02-01', '2027-02-05');
        $this->assertSame([$applied['id']], array_column($this->api()->getAll()->normalize(), 'id'));
        $this->assertSame([], $this->api(['status' => 'APPROVED'])->getAll()->normalize());
        $this->assertSame($applied['id'], $this->api([], [], ['id' => $applied['id']])->getOne()->normalize()['id']);
        $this->assertThrows(RecordNotFoundException::class, fn () => $this->api([], [], ['id' => $other])->getOne());
        $this->assertThrows(
            RecordNotFoundException::class,
            fn () => $this->api([], ['action' => 'CANCEL'], ['id' => $other])->update()
        );
        $this->assertSame('PENDING', $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT status FROM ohrm_wfo_hometown_request WHERE id = ?', [$other]));

        $cancelled = $this->api([], ['action' => 'CANCEL', 'reason' => 'Trip off'], ['id' => $applied['id']])->update()->normalize();
        $this->assertSame('CANCELLED', $cancelled['status']);
        // already final
        $this->assertThrows(
            ForbiddenException::class,
            fn () => $this->api([], ['action' => 'CANCEL'], ['id' => $applied['id']])->update()
        );
    }

    public function testMyApplyApproversOnly403(): void
    {
        $this->getEntityManager()->getConnection()->insert(
            'hs_hr_config',
            ['name' => 'wfo.hometown_visibility', 'value' => 'approvers_only']
        );
        $body = ['fromDate' => '2027-01-18', 'toDate' => '2027-01-22', 'homeTown' => 'Nagpur', 'reason' => 'Father unwell'];
        $this->assertThrows(ForbiddenException::class, fn () => $this->api([], $body)->create());
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_hometown_request'));
    }

    public function testUserWithoutEmployeeIsForbidden(): void
    {
        AttachmentServiceTest::actAs($this, null, 94);
        $this->assertThrows(ForbiddenException::class, fn () => $this->api()->getAll());
        $body = ['fromDate' => '2027-01-18', 'toDate' => '2027-01-22', 'homeTown' => 'Nagpur', 'reason' => 'Father unwell'];
        $this->assertThrows(ForbiddenException::class, fn () => $this->api([], $body)->create());
    }

    /**
     * Always the caller's own dates: an empNumber in the query is not accepted
     */
    public function testMyPreviewIsOwn(): void
    {
        AttachmentServiceTest::insertException($this, 3, '2027-01-19');
        AttachmentServiceTest::insertException($this, 2, '2027-01-21');
        $api = new WfoMyHometownPreviewAPI(new Request(new HttpRequest(
            ['fromDate' => '2027-01-18', 'toDate' => '2027-01-22'],
            [],
            ['id' => 0]
        )));
        $this->assertSame(['2027-01-19'], $api->getOne()->normalize()['exceptions']);
        $rules = $api->getValidationRuleForGetOne();
        $values = ['id' => 0, 'fromDate' => '2027-01-18', 'toDate' => '2027-01-22'];
        $this->assertTrue(Validator::validate($values, $rules));
        $this->assertThrows(
            InvalidParamException::class,
            fn () => Validator::validate($values + ['empNumber' => 2], $rules)
        );
    }

    /**
     * Ruling: the thread is shown to the employee, HR's PM/DM comments are not; they can answer a sent-back request
     */
    public function testMyResponseHidesManagerCommentsShowsNotes(): void
    {
        $id = WfoHometownRequestAPITest::insertRequest($this, 3, '2027-01-18', '2027-01-22', 'INFO_REQUESTED');
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('ohrm_wfo_hometown_request', ['manager_comments' => 'PM says no'], ['id' => $id]);
        $connection->insert('ohrm_wfo_hometown_note', [
            'request_id' => $id,
            'author_emp_number' => 6,
            'kind' => 'HR_NOTE',
            'note' => 'Attach the invoice',
            'created_at' => '2027-01-11 10:00:00',
        ]);

        $one = $this->api([], [], ['id' => $id])->getOne()->normalize();
        $this->assertArrayNotHasKey('managerComments', $one);
        $this->assertSame('INFO_REQUESTED', $one['status']);
        $this->assertSame(['HR_NOTE', 'Attach the invoice', 6, '2027-01-11T10:00:00Z'], [
            $one['notes'][0]['kind'],
            $one['notes'][0]['note'],
            $one['notes'][0]['author']['empNumber'],
            $one['notes'][0]['createdAt'],
        ]);
        $rows = $this->api(['status' => 'INFO_REQUESTED'])->getAll()->normalize();
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('managerComments', $rows[0]);

        // the apply rules and a reply are required to resubmit
        $body = [
            'action' => 'RESUBMIT',
            'fromDate' => '2027-01-25',
            'toDate' => '2027-01-29',
            'homeTown' => 'Pune',
            'reason' => 'New reason',
            'reply' => 'Dates changed',
        ];
        $rules = $this->api([], $body, ['id' => $id])->getValidationRuleForUpdate();
        $this->assertTrue(Validator::validate(['id' => $id] + $body, $rules));
        unset($body['reply']);
        $this->assertThrows(
            InvalidParamException::class,
            fn () => Validator::validate(['id' => $id] + $body, $rules)
        );

        $body['reply'] = 'Dates changed';
        $resubmitted = $this->api([], $body, ['id' => $id])->update()->normalize();
        $this->assertSame(['PENDING', '2027-01-25', 'Pune'], [
            $resubmitted['status'], $resubmitted['fromDate'], $resubmitted['homeTown'],
        ]);
        $this->assertSame(['HR_NOTE', 'REPLY'], array_column($resubmitted['notes'], 'kind'));
        $this->assertSame(3, $resubmitted['notes'][1]['author']['empNumber']);
        $this->assertArrayNotHasKey('managerComments', $resubmitted);
        // not sent back any more
        $this->assertThrows(ForbiddenException::class, fn () => $this->api([], $body, ['id' => $id])->update());
    }

    /**
     * Ruling: the managers HR consulted are not shown to the employee
     */
    public function testConsultedIsNotShownToTheEmployee(): void
    {
        $id = WfoHometownRequestAPITest::insertRequest($this, 3, '2027-01-18', '2027-01-22', 'APPROVED');
        $this->getEntityManager()->getConnection()
            ->update('ohrm_wfo_hometown_request', ['consulted' => '[1,2]'], ['id' => $id]);

        $one = $this->api([], [], ['id' => $id])->getOne()->normalize();
        $this->assertArrayNotHasKey('consulted', $one);
        $this->assertSame([$id, 5], [$one['id'], $one['workDays']]);
        $rows = $this->api()->getAll()->normalize();
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('consulted', $rows[0]);
        // a list leaves the thread out
        unset($one['notes']);
        $this->assertSame($one, $rows[0]);
    }
}
