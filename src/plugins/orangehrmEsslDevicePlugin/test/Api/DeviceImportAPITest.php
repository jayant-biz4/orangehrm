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

namespace OrangeHRM\Tests\EsslDevice\Api;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\DriverManager;
use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\BadRequestException;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Api\DeviceImportAPI;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\EndpointTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group APIv2
 */
class DeviceImportAPITest extends EndpointTestCase
{
    use EntityManagerHelperTrait;

    private const ESSL_CLIENT_ID = 77;
    private const OTHER_CLIENT_ID = 99;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmEsslDevicePlugin/test/fixtures/DeviceImportService.yaml'
        );
        $connection = $this->getEntityManager()->getConnection();
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name IN ('essl_device.oauth_client_ids', 'essl_device.day_start', 'essl_device.punch_out_from', 'essl_device.last_import_at')");
        $connection->insert('hs_hr_config', ['name' => 'essl_device.oauth_client_ids', 'value' => json_encode([self::ESSL_CLIENT_ID])]);
        $this->createKernelWithMockServices([Services::CLASS_HELPER => new ClassHelper()]);
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name IN ('essl_device.oauth_client_ids', 'essl_device.day_start', 'essl_device.punch_out_from', 'essl_device.last_import_at')");
    }

    private function getApi(?int $clientId = self::ESSL_CLIENT_ID, string $dayStartsAt = '08:00'): DeviceImportAPI
    {
        return new DeviceImportAPI($this->getApiRequest($clientId, $dayStartsAt));
    }

    private function getApiRequest(?int $clientId = self::ESSL_CLIENT_ID, string $dayStartsAt = '08:00', array $extraBody = []): Request
    {
        return $this->getRequest(
            [],
            $extraBody + [
                DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
                DeviceImportAPI::PARAMETER_DAY_STARTS_AT => $dayStartsAt,
                DeviceImportAPI::PARAMETER_PUNCHES => [
                    ['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00'],
                    ['empCode' => '1123', 'timestamp' => '2026-12-07T20:07:00'],
                    ['empCode' => '7777', 'timestamp' => '2026-12-07T09:00:00'],
                ],
            ],
            $clientId === null ? [] : ['_oauth_client_id' => $clientId]
        );
    }

    public function testCreate(): void
    {
        $api = $this->getApi();

        $this->assertSame([
            'punches' => 3,
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'skippedDays' => [],
            'unknownEmpCodes' => ['7777'],
            'ambiguousEmpCodes' => [],
            'presenceDays' => 1,
        ], $api->create()->normalize());
    }

    public function testCreatePresenceOnly(): void
    {
        $api = new DeviceImportAPI($this->getApiRequest(self::ESSL_CLIENT_ID, '08:00', [DeviceImportAPI::PARAMETER_PRESENCE_ONLY => true]));
        $recordsBefore = $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_record');

        $result = $api->create()->normalize();

        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'presenceDays' => 1], [
            'created' => $result['created'], 'updated' => $result['updated'], 'unchanged' => $result['unchanged'],
            'skipped' => $result['skipped'], 'presenceDays' => $result['presenceDays'],
        ]);
        $this->assertEquals($recordsBefore, $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_record'));
        $this->assertEquals(1, $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_device_presence'));
    }

    public function testPresenceOnlyMustBeBoolean(): void
    {
        $api = new DeviceImportAPI($this->getRequest());
        $rules = $api->getValidationRuleForCreate();
        $valid = [
            DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            DeviceImportAPI::PARAMETER_DAY_STARTS_AT => '08:00',
            DeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00']],
        ];
        $this->assertTrue($this->validate($valid + [DeviceImportAPI::PARAMETER_PRESENCE_ONLY => true], $rules));
        $this->assertInvalidParamException(
            fn () => $this->validate($valid + [DeviceImportAPI::PARAMETER_PRESENCE_ONLY => 'yes'], $rules),
            [DeviceImportAPI::PARAMETER_PRESENCE_ONLY]
        );
    }

    public function testCreateRecordsTheSourceAndClient(): void
    {
        $this->getApi()->create();
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT recordSource.* FROM ohrm_attendance_record_source recordSource
             JOIN ohrm_attendance_record record ON record.id = recordSource.attendance_record_id
             WHERE record.employee_id = 1 AND record.punch_in_user_time = ?',
            ['2026-12-07 11:46:00']
        );
        $id = (int)$row['attendance_record_id'];
        $this->assertEquals(['punchIn' => 'essl', 'punchOut' => 'essl'], (new AttendanceRecordSourceDao())->getSourceKeys([$id])[$id]);
        $this->assertEquals(self::ESSL_CLIENT_ID, $row['punch_in_client_id']);
        $this->assertEquals(self::ESSL_CLIENT_ID, $row['punch_out_client_id']);
    }

    public function testModuleRowAbsentIsForbidden(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $this->expectExceptionObject(new ForbiddenException('The eSSL device module is disabled'));
        $this->getApi()->create();
    }

    public function testModuleOffIsForbidden(): void
    {
        $this->getEntityManager()->getConnection()->update('ohrm_module', ['status' => 0], ['name' => 'essl_device']);
        $this->expectException(ForbiddenException::class);
        $this->getApi()->create();
    }

    public function testBrowserSessionIsForbidden(): void
    {
        $this->expectExceptionObject(new ForbiddenException('Only eSSL device clients may import punches'));
        $this->getApi(null)->create();
    }

    public function testOtherClientIsForbidden(): void
    {
        $this->expectExceptionObject(new ForbiddenException('Only eSSL device clients may import punches'));
        $this->getApi(self::OTHER_CLIENT_ID)->create();
    }

    public function testDayStartsAtFromAnOldConfigIsAcceptedAndIgnored(): void
    {
        // An old PC config still sends 08:00; the server's day start (default 00:00) decides: 07:45 stays on its own day
        $request = $this->getRequest([], [
            DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            DeviceImportAPI::PARAMETER_DAY_STARTS_AT => '08:00',
            DeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-08T07:45:00']],
        ], ['_oauth_client_id' => self::ESSL_CLIENT_ID]);

        $result = (new DeviceImportAPI($request))->create()->normalize();

        $this->assertSame(1, $result['created']);
        $this->assertSame('2026-12-08', $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT work_date FROM ohrm_attendance_device_presence'
        ));
    }

    public function testDayStartsAtMayBeLeftOut(): void
    {
        $request = $this->getRequest([], [
            DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            DeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-08T07:45:00']],
        ], ['_oauth_client_id' => self::ESSL_CLIENT_ID]);
        $api = new DeviceImportAPI($request);

        $this->assertTrue($this->validate([
            DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            DeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-08T07:45:00']],
        ], $api->getValidationRuleForCreate()));
        $this->assertSame(1, $api->create()->normalize()['created']);
    }

    public function testTheServersDayStartSettingDecidesTheWorkDate(): void
    {
        (new EsslDeviceSettingsService())->save('08:00', '18:00');
        $request = $this->getRequest([], [
            DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            DeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-08T07:45:00']],
        ], ['_oauth_client_id' => self::ESSL_CLIENT_ID]);

        (new DeviceImportAPI($request))->create();

        $this->assertSame('2026-12-07', $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT work_date FROM ohrm_attendance_device_presence'
        ));
    }

    public function testASuccessfulImportRecordsTheTime(): void
    {
        $this->assertNull((new EsslDeviceSettingsService())->getLastImportAt());
        $before = new DateTime('now', new DateTimeZone('UTC'));

        $this->getApi()->create();

        $last = (new EsslDeviceSettingsService())->getLastImportAt();
        $this->assertGreaterThanOrEqual($before->getTimestamp() - 1, $last->getTimestamp());
        $this->assertLessThanOrEqual(time() + 1, $last->getTimestamp());
    }

    public function testAFailedImportDoesNotRecordTheTime(): void
    {
        try {
            $this->getApi(self::OTHER_CLIENT_ID)->create();
        } catch (ForbiddenException $e) {
        }
        $this->assertNull((new EsslDeviceSettingsService())->getLastImportAt());
    }

    public function testImportWhileAnotherRunsIsRefused(): void
    {
        $other = DriverManager::getConnection($this->getEntityManager()->getConnection()->getParams());
        $this->assertEquals(1, $other->fetchOne('SELECT GET_LOCK(?, 0)', [DeviceImportAPI::LOCK_NAME]));
        try {
            $api = new class ($this->getApiRequest()) extends DeviceImportAPI {
                protected function getLockTimeoutSeconds(): int
                {
                    return 0;
                }
            };
            $this->expectExceptionObject(new BadRequestException('Another import is running, retry'));
            $api->create();
        } finally {
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [DeviceImportAPI::LOCK_NAME]);
            $other->close();
        }
    }

    public function testLockIsReleased(): void
    {
        $this->getApi()->create();
        $this->assertEquals(1, $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT IS_FREE_LOCK(?)',
            [DeviceImportAPI::LOCK_NAME]
        ));
    }

    public function testGetValidationRuleForCreate(): void
    {
        $api = new DeviceImportAPI($this->getRequest());
        $rules = $api->getValidationRuleForCreate();
        $valid = [
            DeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            DeviceImportAPI::PARAMETER_DAY_STARTS_AT => '08:00',
            DeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00']],
        ];
        $this->assertTrue($this->validate($valid, $rules));

        $this->assertInvalidParamException(
            fn () => $this->validate(array_merge($valid, [DeviceImportAPI::PARAMETER_TIMEZONE => 'India']), $rules),
            [DeviceImportAPI::PARAMETER_TIMEZONE]
        );
        foreach (['8:00', '24:00', '08:00:00', '0800'] as $dayStartsAt) {
            $this->assertInvalidParamException(
                fn () => $this->validate(array_merge($valid, [DeviceImportAPI::PARAMETER_DAY_STARTS_AT => $dayStartsAt]), $rules),
                [DeviceImportAPI::PARAMETER_DAY_STARTS_AT]
            );
        }
        $badPunchLists = [
            'empty' => [],
            'not a list of objects' => ['1123'],
            'missing timestamp' => [['empCode' => '1123']],
            'numeric emp code' => [['empCode' => 1123, 'timestamp' => '2026-12-07T11:46:00']],
            'blank emp code' => [['empCode' => '', 'timestamp' => '2026-12-07T11:46:00']],
            'padded emp code' => [['empCode' => ' 1123', 'timestamp' => '2026-12-07T11:46:00']],
            'long emp code' => [['empCode' => str_repeat('1', 51), 'timestamp' => '2026-12-07T11:46:00']],
            'no seconds' => [['empCode' => '1123', 'timestamp' => '2026-12-07T11:46']],
            'with offset' => [['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00+05:30']],
            'impossible date' => [['empCode' => '1123', 'timestamp' => '2026-02-30T11:46:00']],
            'too many' => array_fill(0, 1001, ['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00']),
        ];
        foreach ($badPunchLists as $punches) {
            $this->assertInvalidParamException(
                fn () => $this->validate(array_merge($valid, [DeviceImportAPI::PARAMETER_PUNCHES => $punches]), $rules),
                [DeviceImportAPI::PARAMETER_PUNCHES]
            );
        }
    }

    public function testGetAll(): void
    {
        $api = new DeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getAll();
    }

    public function testGetValidationRuleForGetAll(): void
    {
        $api = new DeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForGetAll();
    }

    public function testDelete(): void
    {
        $api = new DeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->delete();
    }

    public function testGetValidationRuleForDelete(): void
    {
        $api = new DeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForDelete();
    }
}
