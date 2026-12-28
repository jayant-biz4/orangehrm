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
use OrangeHRM\Wfo\Api\WfoMyExceptionAPI;
use OrangeHRM\Wfo\Api\WfoMyExceptionAttachmentAPI;
use OrangeHRM\Wfo\Service\ExceptionService;

/**
 * /api/v2/wfo/my/exceptions and /my/exceptions/{exceptionId}/attachments. Employees of WfoEvaluation.yaml
 * (expected Tue and Thu); employee 3 is user 91. Now is Tue 2027-01-12 in India.
 * @group Wfo
 * @group APIv2
 */
class WfoMyExceptionAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        AttachmentServiceTest::populate($this);
        AttachmentServiceTest::actAs($this, 3, 91);
    }

    protected function tearDown(): void
    {
        AttachmentServiceTest::cleanUp($this);
        parent::tearDown();
    }

    private function api(array $query = [], array $body = [], array $attributes = []): WfoMyExceptionAPI
    {
        return new WfoMyExceptionAPI(new Request(new HttpRequest($query, $body, $attributes)));
    }

    private function attachmentApi(int $exceptionId, array $body = []): WfoMyExceptionAttachmentAPI
    {
        return new WfoMyExceptionAttachmentAPI(
            new Request(new HttpRequest([], $body, ['exceptionId' => $exceptionId]))
        );
    }

    public static function base64Pdf(): array
    {
        $pdf = AttachmentServiceTest::pdf();
        return ['name' => 'note.pdf', 'type' => 'application/pdf', 'base64' => base64_encode($pdf), 'size' => strlen($pdf)];
    }

    private function status(int $id): string
    {
        return $this->getEntityManager()->getConnection()
            ->fetchOne('SELECT status FROM ohrm_wfo_exception WHERE id = ?', [$id]);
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

    private function assertForbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function testListsOwnExceptionsNewestFirst(): void
    {
        AttachmentServiceTest::insertException($this, 3, '2027-01-05');
        AttachmentServiceTest::insertException($this, 3, '2027-01-07', WfoException::STATUS_REJECTED);
        AttachmentServiceTest::insertException($this, 2, '2027-01-07');

        $result = $this->api(['empNumber' => 2])->getAll();
        $data = $result->normalize();
        $this->assertSame(['2027-01-07', '2027-01-05'], array_column($data, 'date'));
        $this->assertSame([3, 3], array_column(array_column($data, 'employee'), 'empNumber'));
        $this->assertSame(2, $result->getMeta()->get('total'));
    }

    public function testListFiltersByPendingAndDecided(): void
    {
        AttachmentServiceTest::insertException($this, 3, '2027-01-05');
        AttachmentServiceTest::insertException($this, 3, '2027-01-07', WfoException::STATUS_REJECTED);
        AttachmentServiceTest::insertException($this, 3, '2027-01-09', WfoException::STATUS_APPROVED_WAIVED);

        $pending = $this->api(['status' => 'PENDING'])->getAll();
        $this->assertSame(['2027-01-05'], array_column($pending->normalize(), 'date'));
        $decided = $this->api(['status' => 'DECIDED'])->getAll();
        $this->assertSame(['2027-01-09', '2027-01-07'], array_column($decided->normalize(), 'date'));
        $this->assertSame(2, $decided->getMeta()->get('total'));
        $this->assertCount(3, $this->api()->getAll()->normalize());
    }

    /**
     * Review Focus 1: someone else's exception id through /my/exceptions/{id} (get, cancel) and its attachments
     */
    public function testAnotherEmployeesExceptionIsNotFound(): void
    {
        $other = AttachmentServiceTest::insertException($this, 2, '2027-01-07');
        AttachmentServiceTest::actAs($this, 2, null);
        $this->attachmentApi($other, ['attachment' => self::base64Pdf()])->create();
        AttachmentServiceTest::actAs($this, 3, 91);

        $this->assertNotFound(fn () => $this->api([], [], ['id' => $other])->getOne());
        $this->assertNotFound(fn () => $this->api([], ['status' => 'CANCELLED'], ['id' => $other])->update());
        $this->assertNotFound(fn () => $this->attachmentApi($other)->getAll());
        $this->assertNotFound(fn () => $this->attachmentApi($other, ['attachment' => self::base64Pdf()])->create());
        $this->assertNotFound(fn () => $this->attachmentApi($other, ['ids' => [1]])->delete());
        $this->assertSame(WfoException::STATUS_PENDING, $this->status($other));
        $this->assertSame(1, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_attachment'));
    }

    public function testUserWithoutAnEmployeeIsForbidden(): void
    {
        $id = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        AttachmentServiceTest::actAs($this, null, 90);
        $this->assertForbidden(fn () => $this->api()->getAll());
        $this->assertForbidden(fn () => $this->api([], [], ['id' => $id])->getOne());
        // the same for an id that doesn't exist: no existence oracle
        $this->assertForbidden(fn () => $this->api([], [], ['id' => 999999])->getOne());
        $this->assertForbidden(fn () => $this->api([], [
            'date' => '2027-01-07', 'category' => 'PERSONAL', 'reason' => 'Doctor visit',
        ])->create());
        $this->assertForbidden(fn () => $this->attachmentApi($id)->getAll());
    }

    public function testApplyThenCancel(): void
    {
        $data = $this->api([], [
            'date' => '2027-01-07',
            'category' => 'ILLNESS',
            'reason' => 'Fever',
            'makeupDate' => '2027-01-08',
            // ignored: always the logged-in employee
            'empNumber' => 2,
        ])->create()->normalize();
        $this->assertSame(3, $data['employee']['empNumber']);
        $this->assertSame(
            ['2027-01-07', 'ILLNESS', 'Fever', '2027-01-08', 'PENDING', false],
            [$data['date'], $data['category'], $data['reason'], $data['makeupDate'], $data['status'], $data['raisedByHr']]
        );

        $cancelled = $this->api([], ['status' => 'CANCELLED'], ['id' => $data['id']])->update()->normalize();
        $this->assertSame('CANCELLED', $cancelled['status']);
    }

    public function testUpdatePendingByAction(): void
    {
        $id = $this->api([], ['date' => '2027-01-07', 'category' => 'OTHER', 'reason' => 'x'])->create()->normalize()['id'];
        $body = ['action' => 'update', 'category' => 'ILLNESS', 'reason' => 'Fever', 'makeupDate' => '2027-01-08'];
        $rules = $this->api([], $body)->getValidationRuleForUpdate();
        $this->assertTrue(Validator::validate($body + ['id' => $id], $rules));
        $this->assertInvalid(['id' => $id, 'action' => 'update', 'category' => 'X', 'reason' => 'y'], $rules);
        $this->assertInvalid(['id' => $id, 'action' => 'update', 'category' => 'OTHER'], $rules);

        $data = $this->api([], $body, ['id' => $id])->update()->normalize();
        $this->assertSame(['ILLNESS', 'Fever', '2027-01-08', 'PENDING'], [
            $data['category'], $data['reason'], $data['makeupDate'], $data['status'],
        ]);
        $data = $this->api([], ['action' => 'update', 'category' => 'OTHER', 'reason' => 'z', 'makeupDate' => null], ['id' => $id])
            ->update()->normalize();
        $this->assertNull($data['makeupDate']);
        $this->assertSame('PENDING', $this->status($id));
        $this->assertNotFound(
            fn () => $this->api([], $body, ['id' => 99999])->update()
        );
    }

    public function testUpdateEdges(): void
    {
        $edit = ['action' => 'update', 'category' => 'OTHER', 'reason' => 'x'];
        $approved = AttachmentServiceTest::insertException($this, 3, '2027-01-07', WfoException::STATUS_APPROVED_MAKEUP);
        try {
            $this->api([], $edit, ['id' => $approved])->update();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertSame('Only a pending exception can be changed.', $e->getMessage());
        }
        $other = AttachmentServiceTest::insertException($this, 2, '2027-01-07');
        $this->assertNotFound(fn () => $this->api([], $edit, ['id' => $other])->update());

        $this->assertInvalid(
            ['id' => 1, 'action' => 'delete', 'category' => 'OTHER', 'reason' => 'x'],
            $this->api([], ['action' => 'delete'])->getValidationRuleForUpdate()
        );
        $both = $edit + ['status' => 'CANCELLED'];
        $this->assertInvalid(['id' => 1] + $both, $this->api([], $both)->getValidationRuleForUpdate());

        AttachmentServiceTest::actAs($this, null, 90);
        $this->assertForbidden(fn () => $this->api([], $edit, ['id' => $approved])->update());
    }

    public function testExemptEmployeeCanNotApply(): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_assignment', [
            'emp_number' => 3, 'policy_id' => null, 'effective_from' => '2027-01-12', 'created_at' => '2026-12-01 00:00:00',
        ]);
        try {
            $this->api([], ['date' => '2027-01-07', 'category' => 'PERSONAL', 'reason' => 'Doctor visit'])->create();
            $this->fail('ForbiddenException expected');
        } catch (ForbiddenException $e) {
            $this->assertSame(ExceptionService::EXEMPT_MESSAGE, $e->getMessage());
        }
    }

    public function testAttachmentsOfOwnException(): void
    {
        $id = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        $added = $this->attachmentApi($id, ['attachment' => self::base64Pdf()])->create()->normalize();
        $this->assertSame(['fileName' => 'note.pdf', 'fileType' => 'application/pdf'], [
            'fileName' => $added['fileName'], 'fileType' => $added['fileType'],
        ]);
        $list = $this->attachmentApi($id)->getAll();
        $this->assertSame([$added], $list->normalize());
        $this->assertSame(1, $list->getMeta()->get('total'));

        $this->assertSame([$added['id']], $this->attachmentApi($id, ['ids' => [$added['id']]])->delete()->normalize());
        $this->assertSame([], $this->attachmentApi($id)->getAll()->normalize());
    }

    public function testValidation(): void
    {
        $rules = $this->api()->getValidationRuleForCreate();
        $this->assertTrue(Validator::validate(['date' => '2027-01-07', 'category' => 'OTHER', 'reason' => 'x'], $rules));
        foreach ([
            ['date' => '2027-01-07', 'category' => 'HOLIDAY', 'reason' => 'x'],
            ['date' => '2027-01-07', 'category' => 'OTHER', 'reason' => ''],
            ['date' => '2027-01-07', 'category' => 'OTHER', 'reason' => str_repeat('x', 1001)],
            ['date' => 'tomorrow', 'category' => 'OTHER', 'reason' => 'x'],
        ] as $body) {
            $this->assertInvalid($body, $rules);
        }
        $update = $this->api()->getValidationRuleForUpdate();
        $this->assertTrue(Validator::validate(['id' => 1, 'status' => 'CANCELLED'], $update));
        $this->assertInvalid(['id' => 1, 'status' => 'APPROVED_WAIVED'], $update);
    }

    /**
     * The request's file: allowed client types and extensions, and the size limit from wfo.attachment_max_mb
     */
    public function testAttachmentValidation(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.attachment_max_mb'");
        $connection->insert('hs_hr_config', ['name' => 'wfo.attachment_max_mb', 'value' => '1']);
        try {
            $rules = $this->attachmentApi(1)->getValidationRuleForCreate();
            $this->assertTrue(Validator::validate(['exceptionId' => 1, 'attachment' => self::base64Pdf()], $rules));
            $big = str_repeat('x', 1024 * 1024 + 1);
            foreach ([
                ['type' => 'text/html', 'name' => 'page.html'],
                ['name' => 'note.exe'],
                ['base64' => base64_encode($big), 'size' => strlen($big)],
            ] as $change) {
                $this->assertInvalid(['exceptionId' => 1, 'attachment' => array_merge(self::base64Pdf(), $change)], $rules);
            }
        } finally {
            $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.attachment_max_mb'");
        }
    }

    private function assertInvalid(array $values, $rules): void
    {
        try {
            Validator::validate($values, $rules);
            $this->fail('InvalidParamException expected for ' . substr(json_encode($values), 0, 200));
        } catch (InvalidParamException $e) {
            $this->addToAssertionCount(1);
        }
    }
}
