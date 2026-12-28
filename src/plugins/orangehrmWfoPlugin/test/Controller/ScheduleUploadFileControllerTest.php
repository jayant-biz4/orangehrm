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

use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Wfo\Service\AttachmentServiceTest;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Controller\File\ClientPostingTemplateController;
use OrangeHRM\Wfo\Controller\File\CurrentScheduleExportController;
use OrangeHRM\Wfo\Controller\File\ScheduleTemplateController;
use OrangeHRM\Wfo\Controller\File\ScheduleUploadFileController;
use OrangeHRM\Wfo\Service\ScheduleFileStore;

/**
 * The HR-only file controllers of the schedules: an upload's original file, the template and the current schedule
 * @group Wfo
 * @group Controller
 */
class ScheduleUploadFileControllerTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wfo-file-controller-test-' . bin2hex(random_bytes(4));
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT IGNORE INTO hs_hr_country (cou_code, name, cou_name, iso3, numcode) VALUES ('IN', 'INDIA', 'India', 'IND', 356)"
        );
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_location (id, name, country_code) VALUES (1, 'Pune', 'IN')"
        );
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_wfo_schedule_upload');
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        is_dir($this->dir) && rmdir($this->dir);
        parent::tearDown();
    }

    private function insertUpload(string $fileName, ?string $content): int
    {
        $storedName = $content === null ? '11111111-2222-3333-4444-555555555555' : (new ScheduleFileStore($this->dir))->store($content);
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_schedule_upload', [
            'location_id' => 1, 'subunit_id' => 1, 'effective_from' => '2026-12-14',
            'file_name' => $fileName, 'stored_name' => $storedName, 'row_count' => 0, 'saved_count' => 0,
            'failed_count' => 0, '`rows`' => '[]', 'created_at' => '2026-12-12 00:00:00',
        ]);
        return (int)$connection->lastInsertId();
    }

    private function controller(): ScheduleUploadFileController
    {
        $controller = new ScheduleUploadFileController();
        $controller->setFileStore(new ScheduleFileStore($this->dir));
        return $controller;
    }

    private function download(int $id): \OrangeHRM\Framework\Http\Response
    {
        return $this->controller()->handle(new Request([], [], ['id' => (string)$id]));
    }

    public function testHrGetsTheStoredBytesWithTheOriginalName(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $id = $this->insertUpload('plan.xlsx', 'PK-bytes');

        $response = $this->download($id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('PK-bytes', $response->getContent());
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('plan.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testCsvTypeAndSanitisedName(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $id = $this->insertUpload("pl\"an\r\nX-Evil: 1.csv", "a,b\n");

        $response = $this->download($id);

        $this->assertSame('text/csv', $response->headers->get('Content-Type'));
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString('"an', $disposition);
        $this->assertNull($response->headers->get('X-Evil'));
    }

    public function testNonHrIsForbiddenAndUnknownIsNotFound(): void
    {
        $id = $this->insertUpload('plan.xlsx', 'PK-bytes');
        foreach ([[], [WfoRoleResolver::ROLE_VIEWER]] as $roles) {
            AttachmentServiceTest::actAs($this, 6, 90, $roles);
            $response = $this->download($id);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame('', (string)$response->getContent());
        }
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $this->assertSame(404, $this->download($id + 100)->getStatusCode());
    }

    public function testPlannerUsesTheScheduleFiles(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_PLANNER]);
        $this->assertSame(200, $this->download($this->insertUpload('plan.xlsx', 'PK-bytes'))->getStatusCode());
        $template = (new ScheduleTemplateController())->handle(
            new Request(['locationId' => '1', 'subunitId' => '1', 'effectiveFrom' => '2026-12-14'])
        );
        $this->assertSame(200, $template->getStatusCode());
        $this->assertSame(200, (new CurrentScheduleExportController())->handle(new Request())->getStatusCode());
    }

    public function testMissingStoredFileIsNotFound(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $id = $this->insertUpload('plan.xlsx', null);
        $this->assertSame(404, $this->download($id)->getStatusCode());
    }

    public function testTemplateControllerParamsAndGate(): void
    {
        $get = fn (array $query) => (new ScheduleTemplateController())->handle(new Request($query));
        AttachmentServiceTest::actAs($this, 6, 90, []);
        $this->assertSame(403, $get(['locationId' => '1', 'subunitId' => '1', 'effectiveFrom' => '2026-12-14'])->getStatusCode());

        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $this->assertSame(400, $get([])->getStatusCode());
        $this->assertSame(400, $get(['locationId' => 'x', 'subunitId' => '1', 'effectiveFrom' => '2026-12-14'])->getStatusCode());
        $this->assertSame(400, $get(['locationId' => '1', 'subunitId' => '1', 'effectiveFrom' => 'tomorrow'])->getStatusCode());
        $this->assertSame(400, $get(['locationId' => '1', 'subunitId' => '1', 'effectiveFrom' => '2026-12-15'])->getStatusCode());
        $this->assertSame(404, $get(['locationId' => '999', 'subunitId' => '1', 'effectiveFrom' => '2026-12-14'])->getStatusCode());
        $this->assertSame(404, $get(['locationId' => '1', 'subunitId' => '999', 'effectiveFrom' => '2026-12-14'])->getStatusCode());

        $response = $get(['locationId' => '1', 'subunitId' => '1', 'effectiveFrom' => '2026-12-14']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('attachment; filename*=utf-8\'\'wfo-schedule-template-pune-organization-2026-12-14.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', (string)$response->getContent());
    }

    public function testCurrentScheduleControllerGate(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_VIEWER]);
        $this->assertSame(403, (new CurrentScheduleExportController())->handle(new Request())->getStatusCode());

        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $response = (new CurrentScheduleExportController())->handle(new Request());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('wfo-current-schedule-', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', (string)$response->getContent());
    }

    public function testClientPostingTemplateIsForHrOnly(): void
    {
        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_PLANNER]);
        $this->assertSame(403, (new ClientPostingTemplateController())->handle(new Request())->getStatusCode());

        AttachmentServiceTest::actAs($this, 6, 90, [WfoRoleResolver::ROLE_HR]);
        $response = (new ClientPostingTemplateController())->handle(new Request());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('PK', $response->getContent());
        $this->assertStringContainsString('wfo-client-posting-template.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
