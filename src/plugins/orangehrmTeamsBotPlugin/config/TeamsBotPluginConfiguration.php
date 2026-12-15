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
use OrangeHRM\Framework\Console\Console;
use OrangeHRM\Framework\Console\ConsoleConfigurationInterface;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\PluginConfigurationInterface;
use OrangeHRM\TeamsBot\Command\TeamsBotSchemaCommand;

/**
 * Fork patch (Teams bot), see docs/fork-attendance-sources.md. No endpoint: the bot punches through the
 * proxy punch API with a client listed in `teams_bot.oauth_client_ids`, which records source `teams`.
 */
class TeamsBotPluginConfiguration implements
    PluginConfigurationInterface,
    ConsoleConfigurationInterface,
    AttendanceSourceProviderInterface
{
    public const SOURCE_KEY = 'teams';
    public const MODULE_NAME = 'teams_bot';
    public const CONFIG_CLIENT_IDS = 'teams_bot.oauth_client_ids';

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
        $console->add(new TeamsBotSchemaCommand());
    }

    /**
     * @inheritDoc
     */
    public function getAttendanceSourceDefinitions(): array
    {
        return [new AttendanceSourceDefinition(self::SOURCE_KEY, self::MODULE_NAME, null, self::CONFIG_CLIENT_IDS)];
    }
}
