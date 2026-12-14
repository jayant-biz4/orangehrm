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

namespace OrangeHRM\Attendance\Source;

use OrangeHRM\Config\Config;

/**
 * Fork patch (attendance sources): the built-in sources plus those of plugins implementing
 * AttendanceSourceProviderInterface. Plugins are collected on first use, so it works the same for web requests,
 * console commands and tests, whatever order plugins are initialised in.
 */
class AttendanceSourceRegistry
{
    public const BUILT_IN_KEYS = ['web', 'app', 'api', 'unknown'];

    /**
     * @var array<string, AttendanceSourceDefinition>|null
     */
    private ?array $definitions = null;

    /**
     * @var array<string, array{filepath: string, classname: string}>|null
     */
    private ?array $pluginConfigs;

    /**
     * @param array<string, array{filepath: string, classname: string}>|null $pluginConfigs default: all plugins
     */
    public function __construct(?array $pluginConfigs = null)
    {
        $this->pluginConfigs = $pluginConfigs;
    }

    /**
     * @return AttendanceSourceDefinition[]
     */
    public function all(): array
    {
        return array_values($this->getDefinitions());
    }

    public function get(string $key): ?AttendanceSourceDefinition
    {
        return $this->getDefinitions()[$key] ?? null;
    }

    /**
     * For tests: add or replace a definition
     */
    public function register(AttendanceSourceDefinition $definition): void
    {
        $this->getDefinitions();
        $this->definitions[$definition->getKey()] = $definition;
    }

    /**
     * @return array<string, AttendanceSourceDefinition>
     */
    private function getDefinitions(): array
    {
        if ($this->definitions === null) {
            $this->definitions = [];
            foreach (self::BUILT_IN_KEYS as $key) {
                $this->definitions[$key] = new AttendanceSourceDefinition($key, null, null, null);
            }
            $pluginConfigs = $this->pluginConfigs ?? Config::get(Config::PLUGIN_CONFIGS) ?? [];
            foreach ($pluginConfigs as $pluginConfig) {
                require_once $pluginConfig['filepath'];
                if (!is_subclass_of($pluginConfig['classname'], AttendanceSourceProviderInterface::class)) {
                    continue;
                }
                /** @var AttendanceSourceProviderInterface $provider */
                $provider = new $pluginConfig['classname']();
                foreach ($provider->getAttendanceSourceDefinitions() as $definition) {
                    $this->definitions[$definition->getKey()] = $definition;
                }
            }
        }
        return $this->definitions;
    }
}
