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

namespace OrangeHRM\Tests\EsslDevice\config;

use OrangeHRM\Config\Config;
use OrangeHRM\Framework\Console\Console;
use OrangeHRM\Framework\Console\Scheduling\Schedule;
use OrangeHRM\Tests\Util\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 */
class EsslDevicePluginConfigurationTest extends TestCase
{
    public function testDayEndJobIsScheduledAt2355IndiaTime(): void
    {
        require_once Config::get(Config::PLUGINS_DIR) . '/orangehrmEsslDevicePlugin/config/EsslDevicePluginConfiguration.php';
        $configuration = new \EsslDevicePluginConfiguration();
        $console = new Console();
        $configuration->registerCommands($console);
        $schedule = new Schedule($console, new NullOutput());
        $configuration->schedule($schedule);

        $tasks = array_values($schedule->getTasks());
        $this->assertCount(1, $tasks);
        $this->assertSame('orangehrm:essl-device:close-days', $tasks[0]->getCommand()->getCommand());
        $this->assertSame('55 23 * * *', $tasks[0]->getExpression());
        $timezone = new ReflectionProperty($tasks[0], 'timezone');
        $timezone->setAccessible(true);
        $this->assertSame('Asia/Kolkata', $timezone->getValue($tasks[0]));
    }
}
