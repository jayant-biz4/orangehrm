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

namespace OrangeHRM\Tests\Wfo\Controller;

use OrangeHRM\Entity\WfoException;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Controller\File\WfoAttachmentController;
use OrangeHRM\Wfo\Service\AttachmentService;

/**
 * /wfo/attachments/{id}: employee 3 (user 91) owns the files; employee 6 (user 90) acts as WfoHr or WfoViewer
 * @group Wfo
 * @group Controller
 */
class WfoAttachmentControllerTest extends KernelTestCase
{
    private int $pdfId;
    private int $pngId;

    protected function setUp(): void
    {
        AttachmentServiceTest::populate($this);
        AttachmentServiceTest::actAs($this, 3, 91);
        $exceptionId = AttachmentServiceTest::insertException($this, 3, '2027-01-07');
        $exception = $this->getEntityManager()->find(WfoException::class, $exceptionId);
        $service = new AttachmentService();
        $this->pdfId = $service->addExceptionAttachment($exception, 'Doctor note "final".pdf', AttachmentServiceTest::pdf())['id'];
        $this->pngId = $service->addExceptionAttachment($exception, 'scan.png', AttachmentServiceTest::png())['id'];
    }

    protected function tearDown(): void
    {
        AttachmentServiceTest::cleanUp($this);
        parent::tearDown();
    }

    private function get(int $id, bool $view = false): Response
    {
        $request = new Request($view ? ['view' => '1'] : [], [], ['id' => (string)$id]);
        return (new WfoAttachmentController())->handle($request);
    }

    private function accessRows(): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT attachment_id, user_id, action FROM ohrm_wfo_attachment_access ORDER BY id'
        );
    }

    public function testOwnerDownloadsWithSafeHeadersAndOneAccessRow(): void
    {
        $response = $this->get($this->pdfId);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(AttachmentServiceTest::pdf(), $response->getContent());
        $headers = $response->headers;
        $this->assertSame('application/pdf', $headers->get('Content-Type'));
        $this->assertSame((string)strlen(AttachmentServiceTest::pdf()), $headers->get('Content-Length'));
        $this->assertStringContainsString('private', $headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', $headers->get('Cache-Control'));
        $this->assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        $this->assertSame('sandbox', $headers->get('Content-Security-Policy'));
        $this->assertStringStartsWith('attachment;', $headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''Doctor%20note%20%22final%22.pdf", $headers->get('Content-Disposition'));
        $this->assertEquals([['attachment_id' => $this->pdfId, 'user_id' => 91, 'action' => 'DOWNLOAD']], $this->accessRows());
    }

    public function testPdfIsAlwaysAnAttachmentAndImagesInlineOnlyOnView(): void
    {
        $this->assertStringStartsWith('attachment;', $this->get($this->pdfId, true)->headers->get('Content-Disposition'));
        $png = $this->get($this->pngId, true);
        $this->assertSame('image/png', $png->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', $png->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment;', $this->get($this->pngId)->headers->get('Content-Disposition'));
        $this->assertSame(
            ['DOWNLOAD', 'VIEW', 'DOWNLOAD'],
            array_column($this->accessRows(), 'action')
        );
    }

    public function testWfoHrAndViewerMayRead(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $this->assertSame(200, $this->get($this->pdfId)->getStatusCode());
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_VIEWER]);
        $this->assertSame(200, $this->get($this->pngId, true)->getStatusCode());
        $this->assertSame([90, 90], array_map('intval', array_column($this->accessRows(), 'user_id')));
    }

    public function testAnotherEmployeeGetsNotFoundAndNothingIsLogged(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90);
        $response = $this->get($this->pdfId);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('', (string)$response->getContent());
        // a user with no employee, and a missing id
        AttachmentServiceTest::actAs($this, null, 90);
        $this->assertSame(404, $this->get($this->pdfId)->getStatusCode());
        AttachmentServiceTest::actAs($this, 3, 91);
        $this->assertSame(404, $this->get(999999)->getStatusCode());
        $this->assertSame([], $this->accessRows());
    }
}
