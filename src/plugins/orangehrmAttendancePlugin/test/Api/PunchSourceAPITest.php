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

namespace OrangeHRM\Tests\Attendance\Api;

use OrangeHRM\Attendance\Api\AttendanceRecordAPI;
use OrangeHRM\Attendance\Api\EmployeeAttendanceRecordAPI;
use OrangeHRM\Attendance\Api\EmployeeLatestAttendanceRecordAPI;
use OrangeHRM\Attendance\Api\MyAttendanceRecordAPI;
use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Attendance\Service\AttendanceService;
use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Dao\ConfigDao;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\WorkflowStateMachine;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Dto\AttendanceDetailsReportSearchFilterParams;
use OrangeHRM\Time\Report\AttendanceDetailsReport;
use OrangeHRM\Time\Report\AttendanceDetailsReportData;
use RuntimeException;

/**
 * Fork patch (attendance sources): the source written by the upstream punch and edit endpoints. Reuses the first
 * case of each upstream test case file.
 * @group Attendance
 * @group APIv2
 */
class PunchSourceAPITest extends EndpointIntegrationTestCase
{
    private const ESSL_CLIENT_ID = 77;
    private const TEAMS_CLIENT_ID = 78;

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement("DELETE FROM ohrm_attendance_source WHERE source_key IN ('essl', 'teams')");
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name IN ('essl_device', 'teams_bot')");
    }

    /**
     * @param array $attributes merged into the case's attributes
     * @param array $body merged into the case's body
     */
    private function getApi(
        string $apiClass,
        string $fixture,
        string $casesFile,
        string $section,
        array $attributes = [],
        array $body = [],
        ?string $case = null
    ): Endpoint {
        $cases = $this->getTestCases($casesFile, $section);
        /** @var TestCaseParams $params */
        $params = ($case === null ? array_values($cases)[0] : $cases[$case])[0];
        $params->setAttributes(array_merge($params->getAttributes() ?? [], $attributes));
        $params->setBody(array_merge($params->getBody() ?? [], $body));

        if ($apiClass === MyAttendanceRecordAPI::class) {
            TestDataService::truncateSpecificTables([WorkflowStateMachine::class]);
        } elseif ($apiClass === EmployeeAttendanceRecordAPI::class) {
            TestDataService::populate(
                Config::get(Config::TEST_DIR) . '/phpunit/fixtures/WorkflowStateMachine.yaml',
                false
            );
        }
        $this->populateFixtures($fixture, null, true);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($params)]);
        $this->registerServices($params);
        $this->registerMockDateTimeHelper($params);
        $this->setUpPluginSources();
        $api = $this->getApiEndpointMock($apiClass, $params);
        $hook = $params->getHook(TestCaseParams::HOOK_PRE_ASSERT_VALID_TEST_CASE);
        is_null($hook) ?: call_user_func_array($hook, [$params, $api, '']);
        return $api;
    }

    private function setUpPluginSources(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        SchemaUpdate::insertSource($connection, 'teams', 'teams_bot', false);
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name IN ('essl_device', 'teams_bot')");
        $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        $connection->insert('ohrm_module', ['name' => 'teams_bot', 'status' => 1, 'display_name' => 'Teams Bot']);
        (new ConfigDao())->setValue('test.essl_client_ids', json_encode([self::ESSL_CLIENT_ID]));
        (new ConfigDao())->setValue('test.teams_client_ids', json_encode([self::TEAMS_CLIENT_ID]));

        $registry = $this->getAttendanceService()->getAttendanceSourceService()->getRegistry();
        $registry->register(new AttendanceSourceDefinition('essl', 'essl_device', '08:00', 'test.essl_client_ids'));
        $registry->register(new AttendanceSourceDefinition('teams', 'teams_bot', null, 'test.teams_client_ids'));
    }

    private function getAttendanceService(): AttendanceService
    {
        return $this->getContainer()->get(Services::ATTENDANCE_SERVICE);
    }

    private function setModuleStatus(string $module, bool $enabled): void
    {
        $this->getEntityManager()->getConnection()
            ->update('ohrm_module', ['status' => $enabled ? 1 : 0], ['name' => $module]);
    }

    /**
     * @return array{punchIn: string, punchOut: ?string}
     */
    private function getSourceKeys(int $recordId): array
    {
        return (new AttendanceRecordSourceDao())->getSourceKeys([$recordId])[$recordId];
    }

    private function getSourceRow(int $recordId): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM ohrm_attendance_record_source WHERE attendance_record_id = ?',
            [$recordId]
        ) ?: [];
    }

    private function insertSourceRow(int $recordId, string $inKey): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_attendance_record_source', [
            'attendance_record_id' => $recordId,
            'punch_in_source_id' => $connection->fetchOne(
                'SELECT id FROM ohrm_attendance_source WHERE source_key = ?',
                [$inKey]
            ),
        ]);
    }

    private function myPunchIn(array $attributes = []): Endpoint
    {
        return $this->getApi(
            MyAttendanceRecordAPI::class,
            'MyAttendanceRecord.yaml',
            'MyAttendanceRecordAPITestCases.yaml',
            'Create',
            $attributes
        );
    }

    private function proxyPunchOut(): Endpoint
    {
        return $this->getApi(
            EmployeeAttendanceRecordAPI::class,
            'EmployeeAttendanceRecord.yaml',
            'EmployeeAttendanceRecordAPITestCases.yaml',
            'Update'
        );
    }

    private function edit(array $body = []): Endpoint
    {
        return $this->getApi(
            AttendanceRecordAPI::class,
            'AttendanceRecord.yaml',
            'AttendanceRecordAPITestCases.yaml',
            'Update',
            [],
            $body
        );
    }

    public function testOwnPunchInIsWeb(): void
    {
        $id = $this->myPunchIn()->create()->normalize()['id'];
        $this->assertEquals(['punchIn' => 'web', 'punchOut' => null], $this->getSourceKeys($id));
        $this->assertNull($this->getSourceRow($id)['punch_in_client_id']);
    }

    public function testOwnPunchInWithApiClientRecordsClient(): void
    {
        $id = $this->myPunchIn(['_oauth_client_id' => 99])->create()->normalize()['id'];
        $this->assertEquals('api', $this->getSourceKeys($id)['punchIn']);
        $this->assertEquals(99, $this->getSourceRow($id)['punch_in_client_id']);
    }

    public function testOwnPunchInWithOfficePresenceClientForbidden(): void
    {
        $api = $this->myPunchIn(['_oauth_client_id' => self::ESSL_CLIENT_ID]);
        $this->expectException(ForbiddenException::class);
        $api->create();
    }

    public function testOwnPunchInFromDisabledSourceForbidden(): void
    {
        $api = $this->myPunchIn(['_oauth_client_id' => self::TEAMS_CLIENT_ID]);
        $this->setModuleStatus('teams_bot', false);
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('This attendance source is disabled');
        $api->create();
    }

    public function testProxyPunchOutOfRecordWithoutRow(): void
    {
        $this->proxyPunchOut()->update();
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'web'], $this->getSourceKeys(5));
    }

    public function testProxyPunchOutOfDeviceRecordWithModuleOff(): void
    {
        $api = $this->proxyPunchOut();
        $this->insertSourceRow(5, 'essl');
        $this->setModuleStatus('essl_device', false);
        $api->update();
        $this->assertEquals(['punchIn' => 'essl', 'punchOut' => 'web'], $this->getSourceKeys(5));
    }

    public function testProxyPunchOutRolledBackWhenSourceWriteFails(): void
    {
        $api = $this->proxyPunchOut();
        $dao = $this->getMockBuilder(AttendanceRecordSourceDao::class)->onlyMethods(['apply'])->getMock();
        $dao->method('apply')->willThrowException(new RuntimeException('source write failed'));
        $this->getAttendanceService()->setAttendanceRecordSourceDao($dao);
        try {
            $api->update();
            $this->fail('Expected the source write to fail');
        } catch (RuntimeException $e) {
            $this->getEntityManager()->clear();
            $record = $this->getEntityManager()->getRepository(AttendanceRecord::class)->find(5);
            $this->assertEquals(AttendanceRecord::STATE_PUNCHED_IN, $record->getState());
        }
    }

    public function testEditTimesMarksEditedAndKeepsSource(): void
    {
        $api = $this->edit();
        $this->insertSourceRow(2, 'essl');
        $api->update();
        $row = $this->getSourceRow(2);
        $this->assertNotNull($row['punch_in_edited_at']);
        $this->assertNotNull($row['punch_out_edited_at']);
        $this->assertEquals('essl', $this->getSourceKeys(2)['punchIn']);
    }

    public function testEditNoteOnlyIsNotAnEdit(): void
    {
        $api = $this->edit([
            'punchInTime' => '16:00',
            'punchOutTime' => '19:00',
            'punchInNote' => 'changed note',
        ]);
        $this->insertSourceRow(2, 'essl');
        $api->update();
        $row = $this->getSourceRow(2);
        $this->assertNull($row['punch_in_edited_at']);
        $this->assertNull($row['punch_out_edited_at']);
    }

    public function testEditRolledBackWhenSourceWriteFails(): void
    {
        $api = $this->edit();
        $dao = $this->getMockBuilder(AttendanceRecordSourceDao::class)->onlyMethods(['apply'])->getMock();
        $dao->method('apply')->willThrowException(new RuntimeException('source write failed'));
        $this->getAttendanceService()->setAttendanceRecordSourceDao($dao);
        try {
            $api->update();
            $this->fail('Expected the source write to fail');
        } catch (RuntimeException $e) {
            $this->getEntityManager()->clear();
            $record = $this->getEntityManager()->getRepository(AttendanceRecord::class)->find(2);
            $this->assertEquals('16:00', $record->getPunchInUserTime()->format('H:i'));
        }
    }

    private function myPunchOut(string $case): Endpoint
    {
        return $this->getApi(
            MyAttendanceRecordAPI::class,
            'MyAttendanceRecord.yaml',
            'MyAttendanceRecordAPITestCases.yaml',
            'Update',
            [],
            [],
            $case
        );
    }

    /**
     * Fork patch (back-dated punch out): a punch out entered for an earlier day is marked edited
     */
    public function testOwnBackDatedPunchOutIsWebAndEdited(): void
    {
        $this->myPunchOut('Back-dated punch out - user can not change time - punch in from a previous day')->update();
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'web'], $this->getSourceKeys(5));
        $this->assertNotNull($this->getSourceRow(5)['punch_out_edited_at']);
    }

    public function testOwnLivePunchOutIsNotEdited(): void
    {
        $this->myPunchOut(
            'Punch out my attendance Record - user can not change time - |punchOutDateTime - currentDateTime| < 180'
        )->update();
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'web'], $this->getSourceKeys(5));
        $this->assertNull($this->getSourceRow(5)['punch_out_edited_at']);
    }

    public function testOwnSameDayPunchOutWithTimeEnteredIsNotEdited(): void
    {
        $this->myPunchOut('Back-dated punch out - user can change time - same day, typed 4 minutes back')->update();
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'web'], $this->getSourceKeys(5));
        $this->assertNull($this->getSourceRow(5)['punch_out_edited_at']);
    }

    public function testGetAllMetaShowsSources(): void
    {
        $api = $this->getApi(
            MyAttendanceRecordAPI::class,
            'MyAttendanceRecord.yaml',
            'MyAttendanceRecordAPITestCases.yaml',
            'GetAll'
        );
        $this->insertSourceRow(8, 'essl');
        $meta = $api->getAll()->getMeta()->all();
        $this->assertEquals([8 => ['punchIn' => 'essl', 'punchOut' => null]], $meta['sources']);
    }

    public function testLatestRecordMetaShowsItsSources(): void
    {
        $this->populateFixtures('MyAttendanceRecord.yaml', null, true);
        $params = new TestCaseParams();
        $params->setUserId(4);
        $params->setAttributes(['id' => 0]);
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($params)]);
        $params->setServices([Services::ATTENDANCE_SERVICE => AttendanceService::class]);
        $this->registerServices($params);
        $this->setUpPluginSources();

        // Record 5 is employee 4's open record
        $api = $this->getApiEndpointMock(EmployeeLatestAttendanceRecordAPI::class, $params);
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => null], $api->getOne()->getMeta()->get('sources'));

        $this->insertSourceRow(5, 'essl');
        $api = $this->getApiEndpointMock(EmployeeLatestAttendanceRecordAPI::class, $params);
        $this->assertEquals(['punchIn' => 'essl', 'punchOut' => null], $api->getOne()->getMeta()->get('sources'));
    }

    public function testPunchInReportShowsSources(): void
    {
        $this->populateFixtures('MyAttendanceRecord.yaml', null, true);
        $params = new TestCaseParams();
        $params->setServices([
            Services::ATTENDANCE_SERVICE => AttendanceService::class,
            Services::DATETIME_HELPER_SERVICE => \OrangeHRM\Core\Service\DateTimeHelperService::class,
            Services::NUMBER_HELPER_SERVICE => \OrangeHRM\Core\Service\NumberHelperService::class,
        ]);
        $i18nHelper = $this->getMockBuilder(\OrangeHRM\I18N\Service\I18NHelper::class)
            ->onlyMethods(['trans', 'transBySource'])
            ->getMock();
        $i18nHelper->method('trans')->willReturnArgument(0);
        $i18nHelper->method('transBySource')->willReturnArgument(0);
        $this->createKernelWithMockServices([Services::I18N_HELPER => $i18nHelper]);
        $this->registerServices($params);
        $this->setUpPluginSources();
        $this->insertSourceRow(5, 'essl');

        // Employee 4: record 4 (no source row, punched out) and record 5 (eSSL, open)
        $filterParams = new AttendanceDetailsReportSearchFilterParams();
        $filterParams->setEmployeeNumbers([4]);
        $rows = (new AttendanceDetailsReportData($filterParams))->normalize();

        // Latest punch in first
        $this->assertEquals(
            ['2022-01-24', '2011-04-02'],
            array_column($rows, AttendanceDetailsReport::PARAMETER_PUNCHIN_DATE)
        );

        $sources = array_map(fn (array $row) => [
            $row[AttendanceDetailsReport::PARAMETER_PUNCHIN_SOURCE],
            $row[AttendanceDetailsReport::PARAMETER_PUNCHOUT_SOURCE],
        ], $rows);
        sort($sources);
        $this->assertEquals([
            ['attendance.source_essl', ''],
            ['attendance.source_unknown', 'attendance.source_unknown'],
        ], $sources);
    }
}
