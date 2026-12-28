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

namespace OrangeHRM\Tests\Leave\config;

use OrangeHRM\Config\Config;
use OrangeHRM\Framework\Console\Console;
use OrangeHRM\Tests\Util\TestCase;

/**
 * Fork patch (leave policy rules)
 *
 * @group Leave
 */
class LeavePluginConfigurationTest extends TestCase
{
    public function testLapseCommandIsNotRegisteredWhileOnHold(): void
    {
        require_once Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/config/LeavePluginConfiguration.php';
        $console = new Console();
        (new \LeavePluginConfiguration())->registerCommands($console);

        $this->assertTrue($console->has('orangehrm:leave:leave-policy-schema'));
        $this->assertFalse($console->has('orangehrm:leave:lapse-dated-leave'));
    }
}
