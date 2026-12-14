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

namespace OrangeHRM\Tests\Attendance\Source;

use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Attendance\Source\AttendanceSourceRegistry;
use OrangeHRM\Tests\Util\TestCase;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 */
class AttendanceSourceRegistryTest extends TestCase
{
    public function testBuiltInsWithoutPlugins(): void
    {
        $registry = new AttendanceSourceRegistry([]);
        $keys = array_map(fn (AttendanceSourceDefinition $d) => $d->getKey(), $registry->all());
        $this->assertEquals(['web', 'app', 'api', 'unknown'], $keys);
        $this->assertNull($registry->get('web')->getModuleName());
        $this->assertNull($registry->get('essl'));
    }

    public function testRegister(): void
    {
        $registry = new AttendanceSourceRegistry([]);
        $registry->register(new AttendanceSourceDefinition('essl', 'essl_device', '08:00', 'essl_device.oauth_client_ids'));
        $this->assertEquals('08:00', $registry->get('essl')->getDayStart());
        $this->assertEquals('essl_device.oauth_client_ids', $registry->get('essl')->getOauthClientIdsConfigKey());
    }

    public function testCollectsFromPluginConfigs(): void
    {
        $registry = new AttendanceSourceRegistry([
            'testPlugin' => [
                'filepath' => __FILE__,
                'classname' => TestAttendanceSourceProvider::class,
            ],
        ]);
        $this->assertEquals('teams_bot', $registry->get('teams')->getModuleName());
    }
}
