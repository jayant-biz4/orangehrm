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

namespace OrangeHRM\Wfo\Dao;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\WfoSetting;

class WfoSettingDao extends BaseDao
{
    /**
     * The row with the greatest effective_from on or before the date
     */
    public function getSettingOn(string $name, DateTimeInterface $date): ?WfoSetting
    {
        $q = $this->createQueryBuilder(WfoSetting::class, 'setting')
            ->andWhere('setting.name = :name')
            ->setParameter('name', $name)
            ->andWhere('setting.effectiveFrom <= :date')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->addOrderBy('setting.effectiveFrom', 'DESC')
            ->setMaxResults(1);
        return $q->getQuery()->getOneOrNullResult();
    }

    /**
     * Fork patch (WFO evaluation): every evaluation setting row, by name then effective_from
     * @return WfoSetting[]
     */
    public function getSettingHistory(): array
    {
        return $this->createQueryBuilder(WfoSetting::class, 'setting')
            ->addOrderBy('setting.name', 'ASC')
            ->addOrderBy('setting.effectiveFrom', 'ASC')
            ->getQuery()
            ->execute();
    }

    public function getSettingAt(string $name, DateTimeInterface $effectiveFrom): ?WfoSetting
    {
        $q = $this->createQueryBuilder(WfoSetting::class, 'setting')
            ->andWhere('setting.name = :name')
            ->setParameter('name', $name)
            ->andWhere('setting.effectiveFrom = :date')
            ->setParameter('date', $effectiveFrom, Types::DATE_MUTABLE);
        return $q->getQuery()->getOneOrNullResult();
    }

    public function saveSetting(WfoSetting $setting): WfoSetting
    {
        $this->persist($setting);
        return $setting;
    }
}
