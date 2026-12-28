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
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Api\WfoExceptionAPI;
use OrangeHRM\Wfo\Api\WfoExceptionAttachmentAPI;
use OrangeHRM\Wfo\Service\AttachmentService;
use OrangeHRM\Wfo\Service\ExceptionService;

/**
 * /api/v2/wfo/exceptions and /exceptions/{exceptionId}/attachments, as WfoHr (employee 6, user 90). Employees of
 * WfoEvaluation.yaml (expected Tue and Thu); now is Tue 2027-01-12 in India. Who may call comes from the data
 * groups (WfoApiPermissionTest).
 * @group Wfo
 * @group APIv2
 */
class WfoExceptionAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        AttachmentServiceTest::populate($this);
        AttachmentServiceTest::actAs($this, 6, 90);
    }

    protected function tearDown(): void
    {
        AttachmentServiceTest::cleanUp($this);
        parent::tearDown();
    }

    private function api(array $query = [], array $body = [], array $attributes = []): WfoExceptionAPI
    {
        return new WfoExceptionAPI(new Request(new HttpRequest($query, $body, $attributes)));
    }

    private function attachmentApi(int $exceptionId, array $body = []): WfoExceptionAttachmentAPI
    {
        return new WfoExceptionAttachmentAPI(new Request(new HttpRequest([], $body, ['exceptionId' => $exceptionId])));
    }

    private function assertForbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function testListFilters(): void
    {
        AttachmentServiceTest::insertException($this, 3, '2027-01-05');
        AttachmentServiceTest::insertException($this, 3, '2027-01-07', WfoException::STATUS_APPROVED_WAIVED);
        AttachmentServiceTest::insertException($this, 2, '2027-01-07');
        AttachmentServiceTest::insertException($this, 2, '2027-01-12');

        $dates = fn (array $query) => array_map(
            fn (array $row) => $row['employee']['empNumber'] . ' ' . $row['date'],
            $this->api($query)->getAll()->normalize()
        );
        $this->assertSame(['2 2027-01-12', '2 2027-01-07', '3 2027-01-07', '3 2027-01-05'], $dates([]));
        $this->assertSame(['2 2027-01-12', '2 2027-01-07', '3 2027-01-05'], $dates(['status' => 'PENDING']));
        $this->assertSame(['3 2027-01-07', '3 2027-01-05'], $dates(['empNumber' => 3]));
        $this->assertSame(['2 2027-01-07', '3 2027-01-07'], $dates(['fromDate' => '2027-01-06', 'toDate' => '2027-01-11']));
        $this->assertSame(['3 2027-01-05', '3 2027-01-07'], $dates(['empNumber' => 3, 'sortOrder' => 'ASC']));
        $paged = $this->api(['limit' => 1, 'offset' => 1])->getAll();
        $this->assertSame(['2027-01-07'], array_column($paged->normalize(), 'date'));
        $this->assertSame(4, $paged->getMeta()->get('total'));
    }

    public function testListByCategoryLocationAndPendingFirst(): void
    {
        AttachmentServiceTest::insertException($this, 3, '2027-01-05');
        $illness = AttachmentServiceTest::insertException($this, 3, '2027-01-07', WfoException::STATUS_APPROVED_WAIVED);
        AttachmentServiceTest::insertException($this, 2, '2027-01-07');
        AttachmentServiceTest::insertException($this, 2, '2027-01-12', WfoException::STATUS_REJECTED);
        $this->getEntityManager()->getConnection()->update(
            'ohrm_wfo_exception',
            ['category' => WfoException::CATEGORY_ILLNESS],
            ['id' => $illness]
        );

        $dates = fn (array $query) => array_map(
            fn (array $row) => $row['employee']['empNumber'] . ' ' . $row['date'],
            $this->api($query)->getAll()->normalize()
        );
        $this->assertSame(['3 2027-01-07'], $dates(['category' => 'ILLNESS']));
        // Employee 2 works at Pune (1); employee 3 has no location
        $this->assertSame(['2 2027-01-12', '2 2027-01-07'], $dates(['locationId' => 1]));
        $this->assertSame([], $dates(['locationId' => 2]));
        // Pending first, then by date, newest first
        $this->assertSame(
            ['2 2027-01-07', '3 2027-01-05', '2 2027-01-12', '3 2027-01-07'],
            $dates(['pendingFirst' => 'true'])
        );
        $paged = $this->api(['pendingFirst' => 'true', 'limit' => 1, 'offset' => 2])->getAll();
        $this->assertSame(['2027-01-12'], array_column($paged->normalize(), 'date'));
        $this->assertSame(4, $paged->getMeta()->get('total'));
        $this->assertSame(2, $this->api(['locationId' => 1])->getAll()->getMeta()->get('total'));
    }

    public function testDecideAndCancel(): void
    {
        $id = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        $pending = $this->api([], [], ['id' => $id])->getOne()->normalize();
        $this->assertSame(['2027-01-10T00:00:00Z', null, null], [$pending['createdAt'], $pending['decidedAt'], $pending['decidedBy']]);

        $approved = $this->api([], ['status' => 'APPROVED_WAIVED', 'comment' => 'Fine'], ['id' => $id])->update()->normalize();
        $this->assertSame(['APPROVED_WAIVED', 'Fine'], [$approved['status'], $approved['decisionComment']]);
        $this->assertSame(AttachmentServiceTest::NOW_UTC_ISO, $approved['decidedAt']);
        $this->assertSame(['empNumber' => 6, 'name' => 'Fay Unassigned'], $approved['decidedBy']);

        // the cancel reason is `reason` (as on /my); errors name it, not the decision comment
        foreach ([['status' => 'CANCELLED'], ['status' => 'CANCELLED', 'comment' => 'Was in office']] as $body) {
            try {
                $this->api([], $body, ['id' => $id])->update();
                $this->fail('InvalidParamException expected');
            } catch (InvalidParamException $e) {
                $this->assertSame([ExceptionService::CANCEL_REASON_MESSAGE], array_map(
                    fn ($error) => $error->getMessage(),
                    array_values($e->getErrorBag())
                ));
                $this->assertArrayHasKey('reason', $e->getErrorBag());
            }
        }
        $cancelled = $this->api([], ['status' => 'CANCELLED', 'reason' => 'Was in office'], ['id' => $id])->update()->normalize();
        $this->assertSame(['CANCELLED', 'Was in office', 'Fine'], [$cancelled['status'], $cancelled['cancelReason'], $cancelled['decisionComment']]);

        $this->expectException(RecordNotFoundException::class);
        $this->api([], ['status' => 'REJECTED', 'comment' => 'No'], ['id' => 999999])->update();
    }

    public function testRaiseOnBehalfAndApproveAtOnce(): void
    {
        $data = $this->api([], [
            'empNumber' => 3,
            'date' => '2027-01-07',
            'category' => 'OFFICIAL',
            'reason' => 'Client visit',
            'decision' => 'APPROVED_WAIVED',
            'comment' => 'Agreed',
        ])->create()->normalize();
        $this->assertSame(
            [3, 'APPROVED_WAIVED', true, 'Agreed'],
            [$data['employee']['empNumber'], $data['status'], $data['raisedByHr'], $data['decisionComment']]
        );
        $pending = $this->api([], [
            'empNumber' => 3, 'date' => '2027-01-12', 'category' => 'OTHER', 'reason' => 'Train late',
        ])->create()->normalize();
        $this->assertSame([WfoException::STATUS_PENDING, true], [$pending['status'], $pending['raisedByHr']]);
    }

    /**
     * The raise and its decision are one transaction: a refused decision stores nothing, and a retry works
     */
    public function testRaiseWithARefusedDecisionStoresNothing(): void
    {
        $body = ['empNumber' => 3, 'date' => '2027-01-07', 'category' => 'OTHER', 'reason' => 'Train late'];
        try {
            $this->api([], $body + ['decision' => 'REJECTED'])->create();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertArrayHasKey('comment', $e->getErrorBag());
        }
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_exception'));
        $data = $this->api([], $body + ['decision' => 'REJECTED', 'comment' => 'Was in office'])->create()->normalize();
        $this->assertSame('REJECTED', $data['status']);
    }

    /**
     * T-R25: WfoHr on their own record (employee 3 here as HR)
     */
    public function testHrCanNotActOnTheirOwnRecord(): void
    {
        $id = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        AttachmentServiceTest::actAs($this, 3, 91);
        $this->assertForbidden(fn () => $this->api([], ['status' => 'APPROVED_WAIVED'], ['id' => $id])->update());
        $this->assertForbidden(fn () => $this->api([], [
            'empNumber' => 3, 'date' => '2027-01-12', 'category' => 'OTHER', 'reason' => 'x',
        ])->create());
        $this->assertForbidden(fn () => $this->attachmentApi($id, ['attachment' => WfoMyExceptionAPITest::base64Pdf()])->create());
        $this->assertForbidden(fn () => $this->attachmentApi($id, ['ids' => [1]])->delete());
        // reading is fine
        $this->assertSame([], $this->attachmentApi($id)->getAll()->normalize());
    }

    public function testHrAttachesAndRemovesOnlyWhilePending(): void
    {
        $id = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        $added = $this->attachmentApi($id, ['attachment' => WfoMyExceptionAPITest::base64Pdf()])->create()->normalize();
        $this->assertSame(
            ['emp_number' => 3, 'created_by' => 90],
            array_map('intval', $this->getEntityManager()->getConnection()->fetchAssociative(
                'SELECT emp_number, created_by FROM ohrm_wfo_attachment WHERE id = ?',
                [$added['id']]
            ))
        );
        $this->getEntityManager()->getConnection()->update(
            'ohrm_wfo_exception',
            ['status' => WfoException::STATUS_REJECTED],
            ['id' => $id]
        );
        foreach ([
            fn () => $this->attachmentApi($id, ['ids' => [$added['id']]])->delete(),
            fn () => $this->attachmentApi($id, ['attachment' => WfoMyExceptionAPITest::base64Pdf()])->create(),
        ] as $call) {
            try {
                $call();
                $this->fail('InvalidParamException expected');
            } catch (InvalidParamException $e) {
                $this->assertSame(AttachmentService::NOT_PENDING_MESSAGE, $e->getErrorBag()['status']->getMessage());
            }
        }
        $this->assertSame(1, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_attachment'));
        $this->expectException(RecordNotFoundException::class);
        $this->attachmentApi(999999)->getAll();
    }

    public function testValidation(): void
    {
        $update = $this->api()->getValidationRuleForUpdate();
        $this->assertTrue(Validator::validate(['id' => 1, 'status' => 'CANCELLED', 'reason' => 'x'], $update));
        foreach (['APPROVED_MAKEUP', 'APPROVED_WAIVED', 'REJECTED', 'CANCELLED'] as $status) {
            $this->assertTrue(Validator::validate(['id' => 1, 'status' => $status], $update));
        }
        $this->assertTrue(Validator::validate(['id' => 1, 'status' => 'APPROVED_MAKEUP', 'makeupDate' => '2027-01-08'], $update));
        $create = $this->api()->getValidationRuleForCreate();
        $body = ['empNumber' => 3, 'date' => '2027-01-07', 'category' => 'OTHER', 'reason' => 'x'];
        $this->assertTrue(Validator::validate($body, $create));
        foreach ([
            [$update, ['id' => 1, 'status' => 'PENDING']],
            [$update, ['id' => 1, 'status' => 'REJECTED', 'comment' => str_repeat('x', 1001)]],
            [$update, ['id' => 1, 'status' => 'CANCELLED', 'reason' => str_repeat('x', 1001)]],
            [$create, ['date' => '2027-01-07', 'category' => 'OTHER', 'reason' => 'x']],
            [$create, $body + ['decision' => 'CANCELLED']],
            [$this->api()->getValidationRuleForGetAll(), ['status' => 'OPEN']],
        ] as [$rules, $values]) {
            try {
                Validator::validate($values, $rules);
                $this->fail('InvalidParamException expected for ' . json_encode($values));
            } catch (InvalidParamException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
