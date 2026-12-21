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
use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Attendance\Source\AttendanceSourceProviderInterface;
use OrangeHRM\EsslDevice\Command\EsslDeviceClientsCommand;
use OrangeHRM\EsslDevice\Command\EsslDeviceCloseDaysCommand;
use OrangeHRM\EsslDevice\Command\EsslDeviceSchemaCommand;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;
use OrangeHRM\Framework\Console\Console;
use OrangeHRM\Framework\Console\ConsoleConfigurationInterface;
use OrangeHRM\Framework\Console\Scheduling\CommandInfo;
use OrangeHRM\Framework\Console\Scheduling\Schedule;
use OrangeHRM\Framework\Console\Scheduling\SchedulerConfigurationInterface;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\PluginConfigurationInterface;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md
 */
class EsslDevicePluginConfiguration implements
    PluginConfigurationInterface,
    ConsoleConfigurationInterface,
    SchedulerConfigurationInterface,
    AttendanceSourceProviderInterface
{
    public const SOURCE_KEY = 'essl';
    public const MODULE_NAME = 'essl_device';
    public const CONFIG_CLIENT_IDS = 'essl_device.oauth_client_ids';

    /**
     * @inheritDoc
     */
    public function initialize(Request $request): void
    {
    }

    /**
     * @inheritDoc
     */
    public function registerCommands(Console $console): void
    {
        $console->add(new EsslDeviceSchemaCommand());
        $console->add(new EsslDeviceClientsCommand());
        $console->add(new EsslDeviceCloseDaysCommand());
    }

    /**
     * @inheritDoc
     */
    public function schedule(Schedule $schedule): void
    {
        // The day-end job, after the last sync of the day (23:15). WFO's 23:30 evaluation reads device presence, which it does not change
        $schedule->add(new CommandInfo('orangehrm:essl-device:close-days'))
            ->cron('55 23 * * *')
            ->timezone('Asia/Kolkata');
    }

    /**
     * @inheritDoc
     */
    public function getAttendanceSourceDefinitions(): array
    {
        // The day start is a setting (Admin > Configuration > eSSL Device), read when the definitions are built
        return [
            new AttendanceSourceDefinition(
                self::SOURCE_KEY,
                self::MODULE_NAME,
                (new EsslDeviceSettingsService())->getDayStart(),
                self::CONFIG_CLIENT_IDS
            ),
        ];
    }
}
