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

namespace OrangeHRM\Tests\Wfo\Maintenance;

use OrangeHRM\Admin\Service\CompanyStructureService;
use OrangeHRM\Admin\Service\CountryService;
use OrangeHRM\Admin\Service\PayGradeService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Framework\Services;
use OrangeHRM\Maintenance\Service\MaintenanceService;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockCacheService;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Service\TimesheetService;

/**
 * @group Wfo
 * @group Maintenance
 */
class WfoAccessTest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoPurge.yaml');
        $this->createKernelWithMockServices([
            Services::DATETIME_HELPER_SERVICE => new DateTimeHelperService(),
            Services::CACHE => MockCacheService::getCache(),
            Services::COUNTRY_SERVICE => new CountryService(),
            Services::PAY_GRADE_SERVICE => new PayGradeService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::TIMESHEET_SERVICE => new TimesheetService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
        ]);
    }

    public function testAccessEmployeeDataIncludesWfoEvaluationRows(): void
    {
        $result = (new MaintenanceService())->accessEmployeeData(1);

        $this->assertEquals('2026-12-08', $result['WfoDayResult'][0]['date']);
        $this->assertEquals('MET', $result['WfoDayResult'][0]['status']);
        $this->assertEquals('essl', $result['WfoDayResult'][0]['presentSource']);
        $this->assertEquals('09:05:00', $result['WfoDayResult'][0]['deviceIn']);
        $this->assertEquals('18:00:00', $result['WfoDayResult'][0]['deviceOut']);

        $this->assertEquals('2026-12-07', $result['WfoPeriodResult'][0]['periodStart']);
        $this->assertEquals('2026-12-13', $result['WfoPeriodResult'][0]['periodEnd']);
        $this->assertEquals('MET', $result['WfoPeriodResult'][0]['status']);

        $this->assertEquals('2026-12-09', $result['WfoCorrection'][0]['date']);
        $this->assertTrue($result['WfoCorrection'][0]['present']);
        $this->assertEquals('Badge forgotten', $result['WfoCorrection'][0]['reason']);

        $this->assertEquals('2026-06-01', $result['WfoEmploymentGap'][0]['terminatedOn']);
        $this->assertEquals('2026-07-01', $result['WfoEmploymentGap'][0]['reactivatedOn']);
    }

    public function testAccessEmployeeDataIncludesExceptionsAttachmentsAndReminders(): void
    {
        $result = (new MaintenanceService())->accessEmployeeData(1);

        $this->assertCount(1, $result['WfoException']);
        $exception = $result['WfoException'][0];
        $this->assertEquals('2026-12-08', $exception['date']);
        $this->assertEquals('ILLNESS', $exception['category']);
        $this->assertEquals('Fever', $exception['reason']);
        $this->assertEquals('2026-12-11', $exception['makeupDate']);
        $this->assertEquals('APPROVED_MAKEUP', $exception['status']);
        $this->assertTrue($exception['raisedByHr']);
        $this->assertEquals('Get well', $exception['decisionComment']);

        $this->assertCount(1, $result['WfoHometownRequest']);
        $hometown = $result['WfoHometownRequest'][0];
        $this->assertEquals('2026-12-14', $hometown['requestedFrom']);
        $this->assertEquals('2026-12-16', $hometown['toDate']);
        $this->assertEquals('Pune', $hometown['homeTown']);
        $this->assertEquals('Family', $hometown['reason']);
        $this->assertEquals('APPROVED', $hometown['status']);
        $this->assertEquals('HR', $hometown['source']);
        $this->assertEquals('Take care', $hometown['decisionComment']);

        $this->assertEquals('note.pdf', $result['WfoAttachment'][0]['fileName']);
        $this->assertEquals('application/pdf', $result['WfoAttachment'][0]['fileType']);
        $this->assertEquals(4, $result['WfoAttachment'][0]['fileSize']);
        $this->assertArrayNotHasKey('content', $result['WfoAttachment'][0]);

        $this->assertEquals('2026-12-08', $result['WfoReminder'][0]['missDate']);
    }
}
