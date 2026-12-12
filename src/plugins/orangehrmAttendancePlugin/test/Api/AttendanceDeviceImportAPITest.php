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

use OrangeHRM\Attendance\Api\AttendanceDeviceImportAPI;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\EndpointTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Attendance
 * @group APIv2
 */
class AttendanceDeviceImportAPITest extends EndpointTestCase
{
    public function testCreate(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAttendancePlugin/test/fixtures/AttendanceDeviceImportService.yaml'
        );
        $this->createKernelWithMockServices([Services::CLASS_HELPER => new ClassHelper()]);
        $api = new AttendanceDeviceImportAPI($this->getRequest([], [
            AttendanceDeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            AttendanceDeviceImportAPI::PARAMETER_DAY_STARTS_AT => '08:00',
            AttendanceDeviceImportAPI::PARAMETER_PUNCHES => [
                ['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00'],
                ['empCode' => '1123', 'timestamp' => '2026-12-07T20:07:00'],
                ['empCode' => '7777', 'timestamp' => '2026-12-07T09:00:00'],
            ],
        ]));

        $this->assertSame([
            'punches' => 3,
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'skippedDays' => [],
            'unknownEmpCodes' => ['7777'],
            'ambiguousEmpCodes' => [],
        ], $api->create()->normalize());
    }

    public function testGetValidationRuleForCreate(): void
    {
        $api = new AttendanceDeviceImportAPI($this->getRequest());
        $rules = $api->getValidationRuleForCreate();
        $valid = [
            AttendanceDeviceImportAPI::PARAMETER_TIMEZONE => 'Asia/Kolkata',
            AttendanceDeviceImportAPI::PARAMETER_DAY_STARTS_AT => '08:00',
            AttendanceDeviceImportAPI::PARAMETER_PUNCHES => [['empCode' => '1123', 'timestamp' => '2026-12-07T11:46:00']],
        ];
        $this->assertTrue($this->validate($valid, $rules));

        $this->assertInvalidParamException(
            fn () => $this->validate(array_merge($valid, [AttendanceDeviceImportAPI::PARAMETER_TIMEZONE => 'India']), $rules),
            [AttendanceDeviceImportAPI::PARAMETER_TIMEZONE]
        );
        foreach (['8:00', '24:00', '08:00:00', '0800', ''] as $dayStartsAt) {
            $this->assertInvalidParamException(
                fn () => $this->validate(array_merge($valid, [AttendanceDeviceImportAPI::PARAMETER_DAY_STARTS_AT => $dayStartsAt]), $rules),
                [AttendanceDeviceImportAPI::PARAMETER_DAY_STARTS_AT]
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
                fn () => $this->validate(array_merge($valid, [AttendanceDeviceImportAPI::PARAMETER_PUNCHES => $punches]), $rules),
                [AttendanceDeviceImportAPI::PARAMETER_PUNCHES]
            );
        }
    }

    public function testGetAll(): void
    {
        $api = new AttendanceDeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getAll();
    }

    public function testGetValidationRuleForGetAll(): void
    {
        $api = new AttendanceDeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForGetAll();
    }

    public function testDelete(): void
    {
        $api = new AttendanceDeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->delete();
    }

    public function testGetValidationRuleForDelete(): void
    {
        $api = new AttendanceDeviceImportAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForDelete();
    }
}
