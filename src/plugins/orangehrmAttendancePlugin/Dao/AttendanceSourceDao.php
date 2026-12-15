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

namespace OrangeHRM\Attendance\Dao;

use DateTime;
use DateTimeZone;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\AttendanceSource;
use OrangeHRM\Entity\AttendanceSourceStatusLog;
use OrangeHRM\Entity\Module;

/**
 * Fork patch (attendance sources)
 */
class AttendanceSourceDao extends BaseDao
{
    /**
     * @return AttendanceSource[] by id
     */
    public function getSources(): array
    {
        return $this->createQueryBuilder(AttendanceSource::class, 'source')
            ->orderBy('source.id')
            ->getQuery()
            ->execute();
    }

    public function getSourceByKey(string $key): ?AttendanceSource
    {
        return $this->getRepository(AttendanceSource::class)->findOneBy(['sourceKey' => $key]);
    }

    /**
     * @return string[] names of enabled modules
     */
    public function getEnabledModuleNames(): array
    {
        $rows = $this->createQueryBuilder(Module::class, 'module')
            ->select('module.name')
            ->andWhere('module.status = :status')
            ->setParameter('status', true)
            ->getQuery()
            ->getArrayResult();
        return array_column($rows, 'name');
    }

    public function logStatus(string $key, bool $enabled): void
    {
        $log = new AttendanceSourceStatusLog();
        $log->setSourceKey($key);
        $log->setEnabled($enabled);
        $log->setChangedAt(new DateTime('now', new DateTimeZone('UTC')));
        $this->persist($log);
    }

    /**
     * @return AttendanceSourceStatusLog[] oldest first
     */
    public function getStatusLogs(string $key): array
    {
        return $this->createQueryBuilder(AttendanceSourceStatusLog::class, 'log')
            ->andWhere('log.sourceKey = :key')
            ->setParameter('key', $key)
            ->orderBy('log.changedAt')
            ->addOrderBy('log.id')
            ->getQuery()
            ->execute();
    }
}
