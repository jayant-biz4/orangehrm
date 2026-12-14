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

namespace OrangeHRM\Attendance\Service;

use OrangeHRM\Attendance\Dao\AttendanceSourceDao;
use OrangeHRM\Attendance\Exception\AttendanceSourceInactiveException;
use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Attendance\Source\AttendanceSourceRegistry;
use OrangeHRM\Attendance\Source\AttendanceSourceView;
use OrangeHRM\Attendance\Source\SourceStatusChange;
use OrangeHRM\Entity\AttendanceSource;

/**
 * Fork patch (attendance sources): which sources exist and are active. Other plugins use this service, never the
 * source tables. See docs/fork-attendance-sources.md
 */
class AttendanceSourceService
{
    public const DEFAULT_DAY_START = '00:00';

    private ?AttendanceSourceDao $attendanceSourceDao = null;
    private ?AttendanceSourceRegistry $registry = null;

    public function getAttendanceSourceDao(): AttendanceSourceDao
    {
        return $this->attendanceSourceDao ??= new AttendanceSourceDao();
    }

    public function getRegistry(): AttendanceSourceRegistry
    {
        return $this->registry ??= new AttendanceSourceRegistry();
    }

    /**
     * @return AttendanceSourceView[] in id order
     */
    public function getSources(bool $activeOnly = true, bool $officePresenceOnly = false): array
    {
        $enabledModules = $this->getAttendanceSourceDao()->getEnabledModuleNames();
        $views = [];
        foreach ($this->getAttendanceSourceDao()->getSources() as $source) {
            $active = $this->isSourceActive($source, $enabledModules);
            if (($activeOnly && !$active) || ($officePresenceOnly && !$source->isOfficePresence())) {
                continue;
            }
            $views[] = new AttendanceSourceView(
                $source->getSourceKey(),
                $source->isOfficePresence(),
                $active,
                $this->getDayStart($source->getSourceKey())
            );
        }
        return $views;
    }

    /**
     * Active: its row exists, its code is present, and its plugin's module (if any) is enabled
     */
    public function isActive(string $key): bool
    {
        $source = $this->getAttendanceSourceDao()->getSourceByKey($key);
        return $source instanceof AttendanceSource
            && $this->isSourceActive($source, $this->getAttendanceSourceDao()->getEnabledModuleNames());
    }

    /**
     * @throws AttendanceSourceInactiveException
     */
    public function assertActive(string $key): void
    {
        if (!$this->isActive($key)) {
            throw new AttendanceSourceInactiveException($key);
        }
    }

    /**
     * @return string H:i
     */
    public function getDayStart(string $key): string
    {
        $definition = $this->getRegistry()->get($key);
        return $definition instanceof AttendanceSourceDefinition && $definition->getDayStart() !== null
            ? $definition->getDayStart()
            : self::DEFAULT_DAY_START;
    }

    /**
     * A plugin source that proves office presence (e.g. the eSSL device): its punches must come only through the
     * plugin, never through the generic punch endpoints
     */
    public function isPluginOfficePresenceSource(string $key): bool
    {
        $source = $this->getAttendanceSourceDao()->getSourceByKey($key);
        return $source instanceof AttendanceSource && $source->getModuleName() !== null && $source->isOfficePresence();
    }

    public function getSourceIdByKey(string $key): ?int
    {
        $source = $this->getAttendanceSourceDao()->getSourceByKey($key);
        return $source instanceof AttendanceSource ? $source->getId() : null;
    }

    /**
     * @return AttendanceSourceDefinition[]
     */
    public function getDefinitions(): array
    {
        return $this->getRegistry()->all();
    }

    /**
     * @return SourceStatusChange[] oldest first
     */
    public function getStatusChanges(string $key): array
    {
        $changes = [];
        foreach ($this->getAttendanceSourceDao()->getStatusLogs($key) as $log) {
            $changes[] = new SourceStatusChange($log->isEnabled(), $log->getChangedAt());
        }
        return $changes;
    }

    public function logStatus(string $key, bool $enabled): void
    {
        $this->getAttendanceSourceDao()->logStatus($key, $enabled);
    }

    /**
     * @param string[] $enabledModules
     */
    private function isSourceActive(AttendanceSource $source, array $enabledModules): bool
    {
        $definition = $this->getRegistry()->get($source->getSourceKey());
        if (!$definition instanceof AttendanceSourceDefinition) {
            return false;
        }
        return $source->getModuleName() === null || in_array($source->getModuleName(), $enabledModules, true);
    }
}
