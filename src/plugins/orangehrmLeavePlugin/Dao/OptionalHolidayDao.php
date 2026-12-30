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
use Doctrine\ORM\QueryBuilder;
use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\OptionalHoliday;
use OrangeHRM\Leave\Dto\HolidaySearchFilterParams;
use OrangeHRM\Leave\Dto\OptionalHolidaySearchFilterParams;
use OrangeHRM\Leave\Service\HolidayGroup;
use OrangeHRM\ORM\Paginator;
use Throwable;

/**
 * Fork patch (leave policy), see docs/fork-leave-policy.md
 */
class OptionalHolidayDao extends BaseDao
{
    /**
     * @param OptionalHoliday $optionalHoliday
     * @return OptionalHoliday
     */
    public function saveOptionalHoliday(OptionalHoliday $optionalHoliday): OptionalHoliday
    {
        $this->persist($optionalHoliday);
        return $optionalHoliday;
    }

    /**
     * @param int $id
     * @return OptionalHoliday|null
     */
    public function getOptionalHolidayById(int $id): ?OptionalHoliday
    {
        return $this->getRepository(OptionalHoliday::class)->find($id);
    }

    /**
     * @param int[] $ids
     * @return int[]
     */
    public function getExistingOptionalHolidayIds(array $ids): array
    {
        $q = $this->createQueryBuilder(OptionalHoliday::class, 'optionalHoliday');
        $q->select('optionalHoliday.id')
            ->andWhere($q->expr()->in('optionalHoliday.id', ':ids'))
            ->setParameter('ids', $ids);
        return $q->getQuery()->getSingleColumnResult();
    }

    /**
     * @param int[] $ids
     * @return int
     */
    public function deleteOptionalHolidays(array $ids): int
    {
        $q = $this->createQueryBuilder(OptionalHoliday::class, 'optionalHoliday');
        $q->delete()
            ->andWhere($q->expr()->in('optionalHoliday.id', ':ids'))
            ->setParameter('ids', $ids);
        return $q->getQuery()->execute();
    }

    /**
     * @param OptionalHolidaySearchFilterParams $filterParams
     * @return OptionalHoliday[]
     */
    public function searchOptionalHolidays(OptionalHolidaySearchFilterParams $filterParams): array
    {
        return $this->getSearchPaginator($filterParams)->getQuery()->execute();
    }

    /**
     * @param OptionalHolidaySearchFilterParams $filterParams
     * @return int
     */
    public function getSearchOptionalHolidaysCount(OptionalHolidaySearchFilterParams $filterParams): int
    {
        return $this->getSearchPaginator($filterParams)->count();
    }

    /**
     * @param OptionalHolidaySearchFilterParams $filterParams
     * @return Paginator
     */
    private function getSearchPaginator(OptionalHolidaySearchFilterParams $filterParams): Paginator
    {
        $q = $this->createQueryBuilder(OptionalHoliday::class, 'optionalHoliday');
        $q->leftJoin('optionalHoliday.location', 'location')->addSelect('location');
        $this->setSortingAndPaginationParams($q, $filterParams);
        if ($filterParams->getFromDate() !== null) {
            $q->andWhere('optionalHoliday.date >= :fromDate')
                ->setParameter('fromDate', $filterParams->getFromDate());
        }
        if ($filterParams->getToDate() !== null) {
            $q->andWhere('optionalHoliday.date <= :toDate')
                ->setParameter('toDate', $filterParams->getToDate());
        }
        switch ($filterParams->getLocationFilter()) {
            case HolidaySearchFilterParams::LOCATION_FILTER_LOCATION:
                $q->andWhere('optionalHoliday.location = :locationId')
                    ->setParameter('locationId', $filterParams->getLocationId());
                break;
            case HolidaySearchFilterParams::LOCATION_FILTER_ORG_WIDE:
                $q->andWhere($q->expr()->isNull('optionalHoliday.location'));
                break;
            case HolidaySearchFilterParams::LOCATION_FILTER_EFFECTIVE:
                $q->andWhere(
                    $q->expr()->orX(
                        $q->expr()->isNull('optionalHoliday.location'),
                        $q->expr()->eq('optionalHoliday.location', ':locationId')
                    )
                )->setParameter('locationId', $filterParams->getLocationId());
                break;
        }
        return $this->getPaginator($q);
    }

    /**
     * Optional holidays on the given date (any location), other than the excluded one(s).
     *
     * @param DateTime $date
     * @param int|int[]|null $exclude one id or an id list to leave out
     * @return OptionalHoliday[]
     */
    public function getSameDateOptionalHolidays(DateTime $date, int|array|null $exclude): array
    {
        $q = $this->createQueryBuilder(OptionalHoliday::class, 'optionalHoliday');
        $q->leftJoin('optionalHoliday.location', 'location')->addSelect('location');
        $q->andWhere('optionalHoliday.date = :date')
            ->setParameter('date', $date);
        if (is_array($exclude)) {
            if (!empty($exclude)) {
                $q->andWhere($q->expr()->notIn('optionalHoliday.id', ':excludeIds'))
                    ->setParameter('excludeIds', $exclude);
            }
        } elseif ($exclude !== null) {
            $q->andWhere('optionalHoliday.id != :excludeId')
                ->setParameter('excludeId', $exclude);
        }
        return $q->getQuery()->execute();
    }

    /**
     * Rows sharing the optional holiday's group key (name, date), ascending id.
     * @param OptionalHoliday $optionalHoliday
     * @return OptionalHoliday[]
     */
    public function getGroupOf(OptionalHoliday $optionalHoliday): array
    {
        $q = $this->createQueryBuilder(OptionalHoliday::class, 'optionalHoliday');
        $q->leftJoin('optionalHoliday.location', 'location')->addSelect('location');
        $q->andWhere('optionalHoliday.name = :name')
            ->setParameter('name', $optionalHoliday->getName());
        $q->andWhere('optionalHoliday.date = :date')
            ->setParameter('date', $optionalHoliday->getDate()->format('Y-m-d'));
        $q->addOrderBy('optionalHoliday.id');

        // The SQL collation may match names case-insensitively; the key is exact
        $key = HolidayGroup::optionalKey($optionalHoliday);
        return array_values(array_filter(
            $q->getQuery()->execute(),
            fn (OptionalHoliday $row) => HolidayGroup::optionalKey($row) === $key
        ));
    }

    /**
     * Saves and deletes an optional holiday group's rows in one transaction.
     * @param OptionalHoliday[] $save
     * @param int[] $deleteIds
     */
    public function writeOptionalHolidayGroup(array $save, array $deleteIds): void
    {
        $this->beginTransaction();
        try {
            foreach ($save as $optionalHoliday) {
                $this->persist($optionalHoliday);
            }
            if (!empty($deleteIds)) {
                $this->deleteOptionalHolidays($deleteIds);
            }
            $this->commitTransaction();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    /**
     * Dates (Y-m-d) between $fromDate and $toDate holding an optional holiday that applies to the
     * location: org-wide ones plus the location's own (only org-wide when $locationId is null).
     *
     * @param DateTime $fromDate
     * @param DateTime $toDate
     * @param int|null $locationId
     * @return string[]
     */
    public function getEffectiveOptionalHolidayDates(DateTime $fromDate, DateTime $toDate, ?int $locationId): array
    {
        $q = $this->getEffectiveOptionalHolidaysQuery($fromDate, $toDate, $locationId);
        $q->select('optionalHoliday.date');
        return array_map(
            static fn (array $row) => $row['date']->format('Y-m-d'),
            $q->getQuery()->getArrayResult()
        );
    }

    /**
     * Same selection as getEffectiveOptionalHolidayDates, with id and name, ordered by date.
     *
     * @param DateTime $fromDate
     * @param DateTime $toDate
     * @param int|null $locationId
     * @return array<array{id: int, date: DateTime, name: string}>
     */
    public function getEffectiveOptionalHolidays(DateTime $fromDate, DateTime $toDate, ?int $locationId): array
    {
        $q = $this->getEffectiveOptionalHolidaysQuery($fromDate, $toDate, $locationId);
        $q->select('optionalHoliday.id', 'optionalHoliday.date', 'optionalHoliday.name')
            ->orderBy('optionalHoliday.date');
        return $q->getQuery()->getArrayResult();
    }

    private function getEffectiveOptionalHolidaysQuery(DateTime $fromDate, DateTime $toDate, ?int $locationId): QueryBuilder
    {
        $q = $this->createQueryBuilder(OptionalHoliday::class, 'optionalHoliday');
        $q->andWhere($q->expr()->between('optionalHoliday.date', ':fromDate', ':toDate'))
            ->setParameter('fromDate', $fromDate)
            ->setParameter('toDate', $toDate);
        if ($locationId === null) {
            $q->andWhere($q->expr()->isNull('optionalHoliday.location'));
        } else {
            $q->andWhere(
                $q->expr()->orX(
                    $q->expr()->isNull('optionalHoliday.location'),
                    $q->expr()->eq('optionalHoliday.location', ':locationId')
                )
            )->setParameter('locationId', $locationId);
        }
        return $q;
    }
}
