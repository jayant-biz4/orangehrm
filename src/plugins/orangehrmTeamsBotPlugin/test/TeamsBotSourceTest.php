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

namespace OrangeHRM\Tests\TeamsBot;

use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Source\SourceResolver;
use OrangeHRM\Installer\Migration\Fork\TeamsBot\SchemaUpdate;
use OrangeHRM\Tests\Util\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fork patch (Teams bot)
 * @group TeamsBot
 */
class TeamsBotSourceTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_attendance_source WHERE source_key = 'teams'");
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'teams_bot'");
        $connection->executeStatement("DELETE FROM ohrm_attendance_source_status_log WHERE source_key = 'teams'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'teams_bot.oauth_client_ids'");
    }

    private function apply(): void
    {
        (new SchemaUpdate($this->getEntityManager()->getConnection()))->apply();
    }

    public function testTeamsIsAddedSwitchedOff(): void
    {
        $service = new AttendanceSourceService();
        $this->assertFalse($service->isActive('teams'));
        $this->apply();

        // The module is created off: an admin switches it on when the bot starts calling the API
        $this->assertFalse((new AttendanceSourceService())->isActive('teams'));
        $this->getEntityManager()->getConnection()->update('ohrm_module', ['status' => 1], ['name' => 'teams_bot']);
        $this->assertTrue((new AttendanceSourceService())->isActive('teams'));
        $this->assertEquals('00:00', (new AttendanceSourceService())->getDayStart('teams'));
    }

    public function testTeamsIsNotOfficePresence(): void
    {
        $this->apply();

        $this->assertEquals(
            ['module_name' => 'teams_bot', 'office_presence' => 0],
            $this->getEntityManager()->getConnection()->fetchAssociative(
                "SELECT module_name, office_presence FROM ohrm_attendance_source WHERE source_key = 'teams'"
            )
        );
    }

    public function testConfiguredClientResolvesToTeams(): void
    {
        $this->apply();
        $this->getEntityManager()->getConnection()->update(
            'hs_hr_config',
            ['value' => '[55]'],
            ['name' => 'teams_bot.oauth_client_ids']
        );
        $request = new Request();
        $request->attributes->set(SourceResolver::CLIENT_ID_ATTRIBUTE, 55);

        $origin = (new SourceResolver(new AttendanceSourceService()))->resolve($request);
        $this->assertEquals('teams', $origin->getSourceKey());
        $this->assertEquals(55, $origin->getClientId());
    }

    public function testApplyIsIdempotent(): void
    {
        $this->apply();
        $this->getEntityManager()->getConnection()->update('ohrm_module', ['status' => 1], ['name' => 'teams_bot']);
        $this->getEntityManager()->getConnection()->update('hs_hr_config', ['value' => '[55]'], ['name' => 'teams_bot.oauth_client_ids']);
        $this->apply();

        $connection = $this->getEntityManager()->getConnection();
        $this->assertEquals(1, $connection->fetchOne("SELECT COUNT(*) FROM ohrm_attendance_source WHERE source_key = 'teams'"));
        $this->assertEquals(1, $connection->fetchOne("SELECT status FROM ohrm_module WHERE name = 'teams_bot'"));
        $this->assertEquals('[55]', $connection->fetchOne("SELECT value FROM hs_hr_config WHERE name = 'teams_bot.oauth_client_ids'"));
        $this->assertEquals(1, $connection->fetchOne("SELECT COUNT(*) FROM ohrm_attendance_source_status_log WHERE source_key = 'teams'"));
        $this->assertEquals(0, $connection->fetchOne("SELECT enabled FROM ohrm_attendance_source_status_log WHERE source_key = 'teams'"));
    }
}
