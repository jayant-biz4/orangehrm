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

use OrangeHRM\Attendance\Command\AttendanceSourcesSchemaCommand;
use OrangeHRM\Attendance\Command\DeviceImportSchemaCommand;
use OrangeHRM\Attendance\Service\AttendanceService;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Subscriber\AttendanceSourceModuleStatusSubscriber;
use OrangeHRM\Core\Traits\EventDispatcherTrait;
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Framework\Console\Console;
use OrangeHRM\Framework\Console\ConsoleConfigurationInterface;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\PluginConfigurationInterface;
use OrangeHRM\Framework\Services;

class AttendancePluginConfiguration implements PluginConfigurationInterface, ConsoleConfigurationInterface
{
    use ServiceContainerTrait;
    use EventDispatcherTrait;

    /**
     * @inheritDoc
     */
    public function initialize(Request $request): void
    {
        $this->getContainer()->register(Services::ATTENDANCE_SERVICE, AttendanceService::class);
        // Fork patch (attendance sources)
        $this->getContainer()->register(Services::ATTENDANCE_SOURCE_SERVICE, AttendanceSourceService::class);
        $this->getEventDispatcher()->addSubscriber(new AttendanceSourceModuleStatusSubscriber());
    }

    /**
     * Fork patch (eSSL device import)
     * @inheritDoc
     */
    public function registerCommands(Console $console): void
    {
        $console->add(new DeviceImportSchemaCommand());
        // Fork patch (attendance sources)
        $console->add(new AttendanceSourcesSchemaCommand());
    }
}
