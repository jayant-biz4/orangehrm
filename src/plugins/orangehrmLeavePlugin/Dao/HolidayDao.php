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

namespace OrangeHRM\Leave\Dao;

use DateTime;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\Holiday;
use OrangeHRM\Entity\Location;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Leave\Service\HolidayGroup;
use OrangeHRM\ORM\Paginator;
use Throwable;

class HolidayDao extends BaseDao
{
    /**
     * Add and Update Holiday
     * @param Holiday $holiday
     * @return Holiday
     */
    public function saveHoliday(Holiday $holiday): Holiday
    {
        $this->persist($holiday);
        return $holiday;
    }

    /**
     * @param int $holidayId
     * @return Holiday|null
     */
    public function getHolidayById(int $holidayId): ?Holiday
    {
        return $this->getRepository(Holiday::class)->find($holidayId);
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    public function getExistingHolidayIds(array $ids): array
    {
        $qb = $this->createQueryBuilder(Holiday::class, 'holiday');

        $qb->select('holiday.id')
            ->andWhere($qb->expr()->in('holiday.id', ':ids'))
            ->setParameter('ids', $ids);

        return $qb->getQuery()->getSingleColumnResult();
    }

    /**
     * @param HolidaySearchFilterParams $holidaySearchFilterParams
     * @return Holiday[]
     */
    public function searchHolidays(HolidaySearchFilterParams $holidaySearchFilterParams): array
    {
        return $this->getSearchHolidaysPaginator($holidaySearchFilterParams)->getQuery()->execute();
    }

    /**
     * @param HolidaySearchFilterParams $holidaySearchFilterParams
     * @return Paginator
     */
    private function getSearchHolidaysPaginator(
        HolidaySearchFilterParams $holidaySearchFilterParams
    ): Paginator {
        $q = $this->createQueryBuilder(Holiday::class, 'holiday');
        // Fetch-joined so cached (serialised) holidays carry an initialised location, not a proxy
        $q->leftJoin('holiday.location', 'location')->addSelect('location');
        $this->setSortingParams($q, $holidaySearchFilterParams);
        $q->andWhere($q->expr()->between('holiday.date', ':fromDate', ':toDate'))
            ->setParameter('fromDate', $holidaySearchFilterParams->getFromDate())
            ->setParameter('toDate', $holidaySearchFilterParams->getToDate());
        if ($holidaySearchFilterParams->isExcludeRecurring()) {
            $q->andWhere('holiday.recurring = :recurring')
                ->setParameter('recurring', false);
        } else {
            $q->orWhere('holiday.recurring = :recurring')
                ->setParameter('recurring', true);
        }

        // Must stay after the recurring orWhere so it yields `(A OR B) AND location`
        switch ($holidaySearchFilterParams->getLocationFilter()) {
            case HolidaySearchFilterParams::LOCATION_FILTER_LOCATION:
                $q->andWhere('holiday.location = :locationId')
                    ->setParameter('locationId', $holidaySearchFilterParams->getLocationId());
                break;
            case HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE:
                $q->andWhere($q->expr()->isNull('holiday.location'));
                break;
            case HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE:
                $q->andWhere(
                    $q->expr()->orX(
                        $q->expr()->isNull('holiday.location'),
                        $q->expr()->eq('holiday.location', ':locationId')
                    )
                )->setParameter('locationId', $holidaySearchFilterParams->getLocationId());
                break;
        }

        return $this->getPaginator($q);
    }

    /**
     * @param DateTime $date
     * @return Holiday|null
     */
    public function getHolidayByDate(DateTime $date): ?Holiday
    {
        $q = $this->createQueryBuilder(Holiday::class, 'holiday');
        $q->andWhere($q->expr()->eq($q->expr()->substring('holiday.date', 6), ':datePortion'))
            ->setParameter('datePortion', $date->format('m') . '-' . $date->format('d'));
        $q->andWhere('holiday.recurring = :recurring')
            ->setParameter('recurring', true);
        $q->orWhere('holiday.date = :date')
            ->setParameter('date', $date);

        return $this->fetchOne($q);
    }

    /**
     * Holiday applying to the given location: org-wide ones plus the location's own
     * (only org-wide when $locationId is null).
     * @param DateTime $date
     * @param int|null $locationId
     * @return Holiday|null
     */
    public function getHolidayForLocationByDate(DateTime $date, ?int $locationId): ?Holiday
    {
        $q = $this->createQueryBuilder(Holiday::class, 'holiday');
        $q->andWhere($q->expr()->eq($q->expr()->substring('holiday.date', 6), ':datePortion'))
            ->setParameter('datePortion', $date->format('m') . '-' . $date->format('d'));
        $q->andWhere('holiday.recurring = :recurring')
            ->setParameter('recurring', true);
        $q->orWhere('holiday.date = :date')
            ->setParameter('date', $date);

        // Must stay after the orWhere so it yields `(A OR B) AND location`
        if ($locationId === null) {
            $q->andWhere($q->expr()->isNull('holiday.location'));
        } else {
            $q->andWhere(
                $q->expr()->orX(
                    $q->expr()->isNull('holiday.location'),
                    $q->expr()->eq('holiday.location', ':locationId')
                )
            )->setParameter('locationId', $locationId);
        }

        return $this->fetchOne($q);
    }

    /**
     * Holidays (any location) colliding with the given date.
     * @param DateTime $date
     * @param bool $recurring
     * @param int|int[]|null $excludeHolidayId one id or an id list to leave out
     * @return Holiday[]
     */
    public function getSameDateHolidays(DateTime $date, bool $recurring, int|array|null $excludeHolidayId): array
    {
        $q = $this->createQueryBuilder(Holiday::class, 'holiday');
        $monthDay = $date->format('m-d');
        if ($recurring) {
            $q->andWhere($q->expr()->eq($q->expr()->substring('holiday.date', 6), ':monthDay'))
                ->setParameter('monthDay', $monthDay);
        } else {
            $q->andWhere(
                $q->expr()->orX(
                    $q->expr()->eq('holiday.date', ':date'),
                    $q->expr()->andX(
                        $q->expr()->eq($q->expr()->substring('holiday.date', 6), ':monthDay'),
                        $q->expr()->eq('holiday.recurring', ':recurring')
                    )
                )
            )
                ->setParameter('date', $date)
                ->setParameter('monthDay', $monthDay)
                ->setParameter('recurring', true);
        }
        if (is_array($excludeHolidayId)) {
            if (!empty($excludeHolidayId)) {
                $q->andWhere($q->expr()->notIn('holiday.id', ':excludeIds'))
                    ->setParameter('excludeIds', $excludeHolidayId);
            }
        } elseif ($excludeHolidayId !== null) {
            $q->andWhere('holiday.id != :excludeId')
                ->setParameter('excludeId', $excludeHolidayId);
        }
        $q->addOrderBy('holiday.id');

        return $q->getQuery()->execute();
    }

    /**
     * @return int
     */
    public function getLocationCount(): int
    {
        $q = $this->createQueryBuilder(Location::class, 'location');
        $q->select($q->expr()->count('location.id'));
        return (int)$q->getQuery()->getSingleScalarResult();
    }

    /**
     * @return int[]
     */
    public function getAllLocationIds(): array
    {
        $q = $this->createQueryBuilder(Location::class, 'location');
        $q->select('location.id')->addOrderBy('location.id');
        return array_map('intval', $q->getQuery()->getSingleColumnResult());
    }

    /**
     * Rows sharing the holiday's group key (recurring matched on month-day), ascending id.
     * @param Holiday $holiday
     * @return Holiday[]
     */
    public function getGroupOf(Holiday $holiday): array
    {
        $q = $this->createQueryBuilder(Holiday::class, 'holiday');
        $q->leftJoin('holiday.location', 'location')->addSelect('location');
        $q->andWhere('holiday.name = :name')
            ->setParameter('name', $holiday->getName());
        $q->andWhere('holiday.recurring = :recurring')
            ->setParameter('recurring', $holiday->isRecurring());
        $q->andWhere('holiday.length = :length')
            ->setParameter('length', $holiday->getLength());
        if ($holiday->isRecurring()) {
            $q->andWhere($q->expr()->eq($q->expr()->substring('holiday.date', 6), ':monthDay'))
                ->setParameter('monthDay', $holiday->getDate()->format('m-d'));
        } else {
            $q->andWhere('holiday.date = :date')
                ->setParameter('date', $holiday->getDate()->format('Y-m-d'));
        }
        $q->addOrderBy('holiday.id');

        // The SQL collation may match names case-insensitively; the key is exact
        $key = HolidayGroup::holidayKey($holiday);
        return array_values(array_filter(
            $q->getQuery()->execute(),
            fn (Holiday $row) => HolidayGroup::holidayKey($row) === $key
        ));
    }

    /**
     * Saves and deletes a holiday group's rows in one transaction.
     * @param Holiday[] $save
     * @param int[] $deleteIds
     */
    public function writeHolidayGroup(array $save, array $deleteIds): void
    {
        $this->beginTransaction();
        try {
            foreach ($save as $holiday) {
                $this->persist($holiday);
            }
            if (!empty($deleteIds)) {
                $this->deleteHolidays($deleteIds);
            }
            $this->commitTransaction();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    /**
     * @param array $toDeleteIds
     * @return int
     */
    public function deleteHolidays(array $toDeleteIds): int
    {
        $q = $this->createQueryBuilder(Holiday::class, 'holiday');
        $q->delete()
            ->andWhere($q->expr()->in('holiday.id', ':ids'))
            ->setParameter('ids', $toDeleteIds);
        return $q->getQuery()->execute();
    }
}
