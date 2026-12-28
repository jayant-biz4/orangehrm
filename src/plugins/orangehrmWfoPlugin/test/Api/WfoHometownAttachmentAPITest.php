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
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Api\WfoHometownAttachmentAPI;
use OrangeHRM\Wfo\Api\WfoHometownRequestAPI;
use OrangeHRM\Wfo\Api\WfoMyHometownAttachmentAPI;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Controller\File\WfoAttachmentController;
use Throwable;

/**
 * Fork patch (WFO)
 * /api/v2/wfo/hometown-requests/{requestId}/attachments and the /my variant. Report-to as in
 * WfoHometownRequestAPITest: 1 supervises 2, 2 supervises 3. Employee 3 is user 91; 6 (user 90) is WFO HR.
 * @group Wfo
 * @group APIv2
 */
class WfoHometownAttachmentAPITest extends KernelTestCase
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

    private function myApi(int $requestId, array $body = []): WfoMyHometownAttachmentAPI
    {
        return new WfoMyHometownAttachmentAPI(new Request(new HttpRequest([], $body, ['requestId' => $requestId])));
    }

    private function hrApi(int $requestId, array $body = []): WfoHometownAttachmentAPI
    {
        return new WfoHometownAttachmentAPI(new Request(new HttpRequest([], $body, ['requestId' => $requestId])));
    }

    private function file(): array
    {
        return ['attachment' => WfoMyExceptionAPITest::base64Pdf()];
    }

    private function setStatus(int $id, string $status): void
    {
        $this->getEntityManager()->getConnection()
            ->update('ohrm_wfo_hometown_request', ['status' => $status], ['id' => $id]);
        $this->getEntityManager()->clear();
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

    public function testSupervisorSeesAttachmentNamesButFileRoute404(): void
    {
        $id = WfoHometownRequestAPITest::insertRequest($this, 3, '2027-01-18', '2027-01-22');
        $attachment = $this->myApi($id, $this->file())->create()->normalize();
        $this->assertSame('note.pdf', $attachment['fileName']);

        // 2 supervises 3: sees the name, can't open the file
        AttachmentServiceTest::actAs($this, 2, 93);
        $this->assertSame(['note.pdf'], array_column($this->hrApi($id)->getAll()->normalize(), 'fileName'));
        $controller = new WfoAttachmentController();
        $response = $controller->handle(new HttpRequest([], [], ['id' => (string)$attachment['id']]));
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_attachment_access'));

        // 1 supervises 2, not 3 (no chain): not found
        AttachmentServiceTest::actAs($this, 1, 92);
        $this->assertThrows(RecordNotFoundException::class, fn () => $this->hrApi($id)->getAll());

        // the list's attachment count
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_VIEWER]);
        $this->assertSame(1, (new WfoHometownRequestAPI(
            new Request(new HttpRequest([], [], ['id' => $id]))
        ))->getOne()->normalize()['attachmentCount']);
    }

    public function testEmployeeAddsAndRemovesOnlyWhilePending(): void
    {
        $id = WfoHometownRequestAPITest::insertRequest($this, 3, '2027-01-18', '2027-01-22');
        $first = $this->myApi($id, $this->file())->create()->normalize();
        $this->assertSame([$first['id']], $this->myApi($id, ['ids' => [$first['id']]])->delete()->normalize());
        $this->myApi($id, $this->file())->create();
        $this->setStatus($id, WfoHometownRequest::STATUS_APPROVED);
        $this->assertThrows(InvalidParamException::class, fn () => $this->myApi($id, $this->file())->create());

        // someone else's request is not found
        $other = WfoHometownRequestAPITest::insertRequest($this, 2, '2027-02-01', '2027-02-05');
        $this->assertThrows(RecordNotFoundException::class, fn () => $this->myApi($other)->getAll());
        $this->assertThrows(RecordNotFoundException::class, fn () => $this->myApi($other, $this->file())->create());
    }

    public function testHrAddsOnAnyNonFinalButNotTheirOwn(): void
    {
        $id = WfoHometownRequestAPITest::insertRequest($this, 3, '2027-01-18', '2027-01-22', WfoHometownRequest::STATUS_APPROVED);
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $added = $this->hrApi($id, $this->file())->create()->normalize();
        $this->assertSame([$added['id']], $this->hrApi($id, ['ids' => [$added['id']]])->delete()->normalize());
        $this->setStatus($id, WfoHometownRequest::STATUS_CANCELLED);
        $this->assertThrows(InvalidParamException::class, fn () => $this->hrApi($id, $this->file())->create());

        $own = WfoHometownRequestAPITest::insertRequest($this, 6, '2027-02-01', '2027-02-05');
        $this->assertThrows(ForbiddenException::class, fn () => $this->hrApi($own, $this->file())->create());
    }
}
