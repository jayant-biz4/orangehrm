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
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoScheduleUploadAPI;
use OrangeHRM\Wfo\Service\ScheduleFileStore;
use OrangeHRM\Wfo\Service\ScheduleUploadService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Today is 2026-12-12; the user is HR user 1. Pune is location 1, the root sub-unit is 1.
 *
 * @group Wfo
 * @group APIv2
 */
class WfoScheduleUploadAPITest extends EndpointIntegrationTestCase
{
    private string $dir;
    private ?ArrayAdapter $cache = null;
    private bool $populated = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wfo-upload-api-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('UPDATE ohrm_wfo_schedule SET upload_id = NULL');
        $connection->executeStatement('DELETE FROM ohrm_wfo_schedule_upload');
        $connection->executeStatement('DELETE FROM hs_hr_emp_locations');
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        is_dir($this->dir) && rmdir($this->dir);
        TestDataService::truncateSpecificTables([
            WfoHistory::class,
            WfoSchedule::class,
            WfoClientPosting::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            User::class,
            Employee::class,
        ]);
    }

    private function getApi(array $body = [], array $query = [], array $attributes = ['id' => 0], bool $withClock = true, ?string $storeDir = null): WfoScheduleUploadAPI
    {
        if (!$this->populated) {
            $this->populated = true;
            $this->populateFixtures('WfoEmployeeSetup.yaml', null, true);
            $connection = $this->getEntityManager()->getConnection();
            $connection->executeStatement(
                "INSERT IGNORE INTO hs_hr_country (cou_code, name, cou_name, iso3, numcode) VALUES ('IN', 'INDIA', 'India', 'IND', 356)"
            );
            $connection->executeStatement(
                "INSERT IGNORE INTO ohrm_location (id, name, country_code) VALUES (1, 'Pune', 'IN'), (2, 'Mumbai', 'IN')"
            );
            $connection->executeStatement('DELETE FROM hs_hr_emp_locations');
            $connection->executeStatement('INSERT INTO hs_hr_emp_locations (emp_number, location_id) VALUES (7, 1), (4, 1)');
        }
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(1);
        $withClock && $testCaseParams->setNowFromArray(['datetime' => '2026-12-12 10:00:00', 'timezone' => 'UTC']);
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::CACHE => $this->cache ??= new ArrayAdapter(),
        ]);
        $this->registerMockDateTimeHelper($testCaseParams);
        $service = new ScheduleUploadService();
        $service->setFileStore(new ScheduleFileStore($storeDir ?? $this->dir));
        $api = $this->getApiEndpointMockBuilder(WfoScheduleUploadAPI::class, [
            RequestParams::PARAM_TYPE_ATTRIBUTE => $attributes,
            RequestParams::PARAM_TYPE_QUERY => $query,
            RequestParams::PARAM_TYPE_BODY => $body,
        ])->onlyMethods(['getScheduleUploadService'])->getMock();
        $api->method('getScheduleUploadService')->willReturn($service);
        return $api;
    }

    private function seedUpload(int $id, int $location, string $effectiveFrom): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO ohrm_wfo_schedule_upload (id, location_id, subunit_id, effective_from, file_name, stored_name,'
            . " row_count, saved_count, failed_count, `rows`, created_by, created_at) VALUES (?, ?, 1, ?, 'f.xlsx',"
            . " 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 0, 0, 0, '[]', 1, '2026-12-05 10:00:00')",
            [$id, $location, $effectiveFrom]
        );
    }

    public function testChecksThenSavesThroughTheRoute(): void
    {
        $csv = "Employee Id,Weekdays\nE007,\"Mon,Wed\"\n";
        $body = [
            'file' => ['name' => 'plan.csv', 'type' => 'text/csv', 'size' => strlen($csv), 'base64' => base64_encode($csv)],
            'locationId' => 1,
            'subunitId' => 1,
            'effectiveFrom' => '2026-12-14',
        ];
        $api = $this->getApi($body);
        $this->assertTrue($this->validate($body + ['id' => 0], $api->getValidationRuleForCreate()));
        $checked = $api->create()->normalize();
        $this->assertSame([], $checked['rows'][0]['errors']);

        $body = ['uploadId' => $checked['uploadId']];
        $api = $this->getApi($body);
        $this->assertTrue($this->validate($body + ['id' => 0], $api->getValidationRuleForUpdate()));
        $saved = $api->update()->normalize();
        $this->assertTrue($saved['rows'][0]['saved']);
        $this->assertGreaterThan(0, $saved['id']);
        $this->assertSame('plan.csv', $saved['fileName']);

        $api = $this->getApi([], [], ['id' => (string)$saved['id']]);
        $this->assertTrue($this->validate(['id' => (string)$saved['id']], $api->getValidationRuleForGetOne()));
        $detail = $api->getOne()->normalize();
        $this->assertSame('STARTS', $detail['rows'][0]['now']['status']);
        $this->assertSame($saved['id'], $detail['id']);
    }

    public function testAStoreFailureIsA422WithTheMessage(): void
    {
        $csv = "Employee Id,Weekdays\nE007,\"Mon,Wed\"\n";
        $file = ['name' => 'plan.csv', 'type' => 'text/csv', 'size' => strlen($csv), 'base64' => base64_encode($csv)];
        $api = $this->getApi(['file' => $file, 'locationId' => 1, 'subunitId' => 1, 'effectiveFrom' => '2026-12-14']);
        $uploadId = $api->create()->normalize()['uploadId'];

        $blocker = tempnam(sys_get_temp_dir(), 'wfo-blocker-');
        $api = $this->getApi(['uploadId' => $uploadId], [], ['id' => 0], true, $blocker . '/files');
        try {
            $api->update();
            $this->fail('InvalidParamException expected');
        } catch (\OrangeHRM\Core\Api\V2\Exception\InvalidParamException $e) {
            $this->assertSame("Couldn't store the file", $e->getErrorBag()['file']->getMessage());
        } finally {
            unlink($blocker);
        }
    }

    public function testPostWithoutAScopeIsRefused(): void
    {
        $csv = "Employee Id,Weekdays\nE007,Mon\n";
        $file = ['name' => 'plan.csv', 'type' => 'text/csv', 'size' => strlen($csv), 'base64' => base64_encode($csv)];
        $api = $this->getApi([], [], ['id' => 0], false);
        foreach ([
            ['file' => $file, 'subunitId' => 1, 'effectiveFrom' => '2026-12-14'],
            ['file' => $file, 'locationId' => 1, 'effectiveFrom' => '2026-12-14'],
            ['file' => $file, 'locationId' => 1, 'subunitId' => 1],
            ['file' => $file, 'locationId' => 'x', 'subunitId' => 1, 'effectiveFrom' => '2026-12-14'],
        ] as $body) {
            try {
                $this->validate($body + ['id' => 0], $api->getValidationRuleForCreate());
                $this->fail('InvalidParamException expected');
            } catch (\OrangeHRM\Core\Api\V2\Exception\InvalidParamException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function testRefusesOtherFileTypes(): void
    {
        $body = [
            'file' => ['name' => 'plan.pdf', 'type' => 'application/pdf', 'size' => 1, 'base64' => base64_encode('x')],
            'locationId' => 1, 'subunitId' => 1, 'effectiveFrom' => '2026-12-14',
        ];
        $this->expectInvalidParamException();
        $this->validate($body + ['id' => 0], $this->getApi($body, [], ['id' => 0], false)->getValidationRuleForCreate());
    }

    public function testListsActiveOrAllWithPagination(): void
    {
        $this->getApi([], [], ['id' => 0], false);
        $this->seedUpload(1, 1, '2026-11-30');
        $this->seedUpload(2, 1, '2026-12-07');
        $this->seedUpload(3, 1, '2026-12-21');
        $this->seedUpload(4, 2, '2026-12-07');

        $api = $this->getApi([], ['status' => 'active'], ['id' => 0]);
        $this->assertTrue($this->validate(['status' => 'active'], $api->getValidationRuleForGetAll()));
        $result = $api->getAll();
        $rows = $result->normalize();
        $this->assertSame([3, 4, 2], array_column($rows, 'id'));
        $this->assertSame(3, $result->getMeta()->get('total'));
        $this->assertSame(['UPCOMING', 'CURRENT', 'CURRENT'], array_column($rows, 'status'));
        $this->assertSame(
            [
                'id' => 3,
                'location' => ['id' => 1, 'name' => 'Pune'],
                'subunit' => ['id' => 1, 'name' => 'Organization'],
                'effectiveFrom' => '2026-12-21',
                'status' => 'UPCOMING',
                'replacedOn' => null,
                'rowCount' => 0,
                'savedCount' => 0,
                'failedCount' => 0,
                'fileName' => 'f.xlsx',
                'uploadedBy' => ['empNumber' => 1, 'name' => 'Hema Ops'],
                'uploadedAt' => '2026-12-05 10:00:00',
            ],
            $rows[0]
        );

        $result = $this->getApi([], ['status' => 'all', 'limit' => '2', 'offset' => '1'])->getAll();
        $this->assertSame([4, 2], array_column($result->normalize(), 'id'));
        $this->assertSame(4, $result->getMeta()->get('total'));
        $replaced = $this->getApi([], ['status' => 'all', 'limit' => '1', 'offset' => '3'])->getAll()->normalize();
        $this->assertSame([['REPLACED', '2026-12-07']], array_map(fn ($row) => [$row['status'], $row['replacedOn']], $replaced));
    }

    public function testRefusesABadStatus(): void
    {
        $query = ['status' => 'old'];
        $this->expectInvalidParamException();
        $this->validate($query, $this->getApi([], $query, ['id' => 0], false)->getValidationRuleForGetAll());
    }

    public function testUnknownUploadIsNotFound(): void
    {
        $api = $this->getApi([], [], ['id' => '999'], false);
        $this->assertTrue($this->validate(['id' => '999'], $api->getValidationRuleForGetOne()));
        $this->expectException(RecordNotFoundException::class);
        $api->getOne();
    }
}
