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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Wfo\Service\ScheduleUploadStatus;
use ReflectionProperty;

/**
 * @group Wfo
 * @group Service
 */
class ScheduleUploadStatusTest extends TestCase
{
    private function upload(int $id, int $location, int $subunit, string $effectiveFrom): WfoScheduleUpload
    {
        $locationEntity = new Location();
        $locationEntity->setId($location);
        $subunitEntity = new Subunit();
        $subunitEntity->setId($subunit);
        $upload = (new WfoScheduleUpload())
            ->setLocation($locationEntity)
            ->setSubunit($subunitEntity)
            ->setEffectiveFrom(new DateTime($effectiveFrom));
        (new ReflectionProperty(WfoScheduleUpload::class, 'id'))->setValue($upload, $id);
        return $upload;
    }

    public function testCurrentUpcomingReplacedPerScope(): void
    {
        $uploads = [
            $this->upload(1, 1, 1, '2026-11-30'),
            $this->upload(2, 1, 1, '2026-12-07'),
            $this->upload(3, 1, 1, '2026-12-21'),
            // another scope: one upload, in force
            $this->upload(4, 1, 3, '2026-12-07'),
            // another location, same sub-unit: only upcoming
            $this->upload(5, 2, 1, '2026-12-14'),
            // same scope and date as 2: the later id wins
            $this->upload(6, 1, 1, '2026-12-07'),
        ];
        $statuses = (new ScheduleUploadStatus())->statuses($uploads, new DateTime('2026-12-12'));
        ksort($statuses);

        $this->assertSame(
            [1 => 'REPLACED', 2 => 'REPLACED', 3 => 'UPCOMING', 4 => 'CURRENT', 5 => 'UPCOMING', 6 => 'CURRENT'],
            array_map(fn ($status) => $status['status'], $statuses)
        );
        $this->assertNull($statuses[6]['replacedOn']);
        $this->assertNull($statuses[3]['replacedOn']);
    }

    public function testReplacedOnIsNextEffectiveDate(): void
    {
        $uploads = [
            $this->upload(3, 1, 1, '2026-12-14'),
            $this->upload(1, 1, 1, '2026-11-30'),
            $this->upload(2, 1, 1, '2026-12-07'),
        ];
        $statuses = (new ScheduleUploadStatus())->statuses($uploads, new DateTime('2026-12-20'));

        $this->assertSame(['REPLACED', '2026-12-07'], [$statuses[1]['status'], $statuses[1]['replacedOn']]);
        $this->assertSame(['REPLACED', '2026-12-14'], [$statuses[2]['status'], $statuses[2]['replacedOn']]);
        $this->assertSame(['CURRENT', null], [$statuses[3]['status'], $statuses[3]['replacedOn']]);
    }

    public function testACurrentUploadFollowedByAnUpcomingOneIsNotReplacedYet(): void
    {
        $uploads = [$this->upload(1, 1, 1, '2026-12-07'), $this->upload(2, 1, 1, '2026-12-21')];
        $statuses = (new ScheduleUploadStatus())->statuses($uploads, new DateTime('2026-12-12'));
        $this->assertSame(['CURRENT', 'UPCOMING'], [$statuses[1]['status'], $statuses[2]['status']]);
    }

    public function testStatusesOfScalarRows(): void
    {
        $rows = [
            ['id' => 1, 'locationId' => 1, 'subunitId' => 1, 'effectiveFrom' => '2026-12-07'],
            ['id' => 2, 'locationId' => 1, 'subunitId' => 1, 'effectiveFrom' => '2026-12-14'],
        ];
        $statuses = (new ScheduleUploadStatus())->statusesOfRows($rows, new DateTime('2026-12-20'));
        $this->assertSame(['REPLACED', '2026-12-14'], [$statuses[1]['status'], $statuses[1]['replacedOn']]);
        $this->assertSame('CURRENT', $statuses[2]['status']);
    }
}
