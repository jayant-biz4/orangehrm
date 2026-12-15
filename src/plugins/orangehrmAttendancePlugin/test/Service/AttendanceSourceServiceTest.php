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

namespace OrangeHRM\Tests\Attendance\Service;

use OrangeHRM\Attendance\Exception\AttendanceSourceInactiveException;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\TestCase;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 * @group Service
 */
class AttendanceSourceServiceTest extends TestCase
{
    private AttendanceSourceService $service;

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        foreach (SchemaUpdate::BUILT_IN_SOURCES as $key) {
            SchemaUpdate::insertSource($connection, $key, null, false);
        }
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        SchemaUpdate::insertSource($connection, 'orphan', null, false);
        $connection->delete('ohrm_module', ['name' => 'essl_device']);
        $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        $connection->executeStatement('DELETE FROM ohrm_attendance_source_status_log');
        // The test DB may hold the Teams bot step's rows: keep its source inactive here
        $connection->delete('ohrm_module', ['name' => 'teams_bot']);

        $this->service = new AttendanceSourceService();
        $this->service->getRegistry()->register(new AttendanceSourceDefinition('essl', 'essl_device', '08:00', null));
        $this->service->getRegistry()->register(new AttendanceSourceDefinition('norow', null, null, null));
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_attendance_source WHERE source_key IN ('essl', 'orphan')");
        $connection->delete('ohrm_module', ['name' => 'essl_device']);
    }

    private function setModuleStatus(bool $enabled): void
    {
        $this->getEntityManager()->getConnection()
            ->update('ohrm_module', ['status' => $enabled ? 1 : 0], ['name' => 'essl_device']);
    }

    public function testBuiltInIsActive(): void
    {
        $this->assertTrue($this->service->isActive('web'));
        $this->assertTrue($this->service->isActive('unknown'));
    }

    public function testPluginSourceFollowsModule(): void
    {
        $this->assertTrue($this->service->isActive('essl'));
        $this->setModuleStatus(false);
        $this->assertFalse($this->service->isActive('essl'));
    }

    public function testRowWithoutDefinitionIsInactive(): void
    {
        $this->assertFalse($this->service->isActive('orphan'));
    }

    public function testDefinitionWithoutRowIsInactive(): void
    {
        $this->assertFalse($this->service->isActive('norow'));
    }

    public function testAssertActiveThrowsWhenModuleOff(): void
    {
        $this->service->assertActive('essl');
        $this->setModuleStatus(false);
        $this->expectException(AttendanceSourceInactiveException::class);
        $this->service->assertActive('essl');
    }

    public function testGetSourcesOfficePresenceOnly(): void
    {
        $sources = $this->service->getSources(true, true);
        $this->assertCount(1, $sources);
        $this->assertEquals('essl', $sources[0]->getKey());
        $this->assertTrue($sources[0]->isOfficePresence());
        $this->assertTrue($sources[0]->isActive());
        $this->assertEquals('08:00', $sources[0]->getDayStart());

        $this->setModuleStatus(false);
        $this->assertCount(0, $this->service->getSources(true, true));
        $inactive = $this->service->getSources(false, true);
        $this->assertCount(1, $inactive);
        $this->assertFalse($inactive[0]->isActive());
    }

    public function testGetSourcesListsActiveBuiltIns(): void
    {
        $keys = array_map(fn ($view) => $view->getKey(), $this->service->getSources());
        $this->assertEquals(['web', 'app', 'api', 'unknown', 'essl'], $keys);
    }

    public function testGetDayStart(): void
    {
        $this->assertEquals('08:00', $this->service->getDayStart('essl'));
        $this->assertEquals('00:00', $this->service->getDayStart('web'));
    }

    public function testGetSourceIdByKey(): void
    {
        $this->assertIsInt($this->service->getSourceIdByKey('web'));
        $this->assertNull($this->service->getSourceIdByKey('nothing'));
    }

    public function testStatusLog(): void
    {
        $this->service->logStatus('essl', false);
        $this->service->logStatus('essl', true);
        $changes = $this->service->getStatusChanges('essl');
        $this->assertCount(2, $changes);
        $this->assertFalse($changes[0]->isEnabled());
        $this->assertTrue($changes[1]->isEnabled());
        $this->assertCount(0, $this->service->getStatusChanges('web'));
    }
}
