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

namespace OrangeHRM\Tests\Attendance\Command;

use OrangeHRM\Attendance\Command\AttendanceSourcesSetupCommand;
use OrangeHRM\Config\Config;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 * @group Command
 */
class AttendanceSourcesSetupCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        // Other suites may empty the lang string groups the first step writes to
        $connection = $this->getEntityManager()->getConnection();
        // The eSSL step adds a settings page, so it needs the roles, data groups and the Admin > Configuration menu
        $fixtures = Config::get(Config::TEST_DIR) . '/phpunit/fixtures/';
        TestDataService::populate($fixtures . 'MenuItem.yaml', true);
        TestDataService::populate($fixtures . 'DataGroupPermission.yaml', true);
        $connection->executeStatement('DELETE FROM ohrm_api_permission WHERE api_name LIKE ?', ['OrangeHRM\\\\EsslDevice\\\\%']);
        foreach (['attendance', 'admin'] as $group) {
            if ($connection->fetchOne('SELECT id FROM ohrm_i18n_group WHERE name = ?', [$group]) === false) {
                $connection->insert('ohrm_i18n_group', ['name' => $group, 'title' => ucfirst($group)]);
            }
        }
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        // The settings page the step adds: leftover rows would collide with ids other suites reuse
        $connection->executeStatement("DELETE FROM ohrm_menu_item WHERE menu_title = 'eSSL Device' AND level = 3");
        $connection->executeStatement("DELETE FROM ohrm_screen WHERE action_url = 'viewEsslDeviceSettings'");
        $connection->executeStatement("DELETE FROM ohrm_api_permission WHERE api_name LIKE 'OrangeHRM\\\\\\\\EsslDevice\\\\\\\\%'");
        $connection->executeStatement("DELETE FROM ohrm_data_group WHERE name = 'apiv2_essl_device_settings'");
    }

    private function snapshot(): array
    {
        $connection = $this->getEntityManager()->getConnection();
        return [
            $connection->fetchFirstColumn('SELECT source_key FROM ohrm_attendance_source ORDER BY id'),
            $connection->fetchFirstColumn("SELECT CONCAT(name, '=', status) FROM ohrm_module WHERE name IN ('essl_device', 'teams_bot') ORDER BY name"),
            $connection->fetchFirstColumn("SELECT CONCAT(name, '=', value) FROM hs_hr_config WHERE name IN ('essl_device.oauth_client_ids', 'teams_bot.oauth_client_ids', 'attendance.sources_recorded_since') ORDER BY name"),
            $connection->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_source_status_log'),
            $connection->fetchOne('SELECT COUNT(*) FROM ohrm_attendance_record_source'),
        ];
    }

    private function runSetup(): CommandTester
    {
        $tester = new CommandTester(new AttendanceSourcesSetupCommand());
        $tester->execute([]);
        return $tester;
    }

    public function testRunsAllStepsThenChangesNothing(): void
    {
        $this->assertEquals(Command::SUCCESS, $this->runSetup()->getStatusCode());
        $before = $this->snapshot();
        $this->assertEquals(['web', 'app', 'api', 'unknown', 'essl', 'teams'], array_values(array_intersect(
            $before[0],
            ['web', 'app', 'api', 'unknown', 'essl', 'teams']
        )));

        $tester = $this->runSetup();
        $this->assertEquals(Command::SUCCESS, $tester->getStatusCode());
        $this->assertEquals($before, $this->snapshot());
        foreach (['Attendance sources', 'eSSL device', 'Teams bot'] as $step) {
            $this->assertStringContainsString($step, $tester->getDisplay());
        }
    }
}
