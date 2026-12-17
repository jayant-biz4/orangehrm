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

namespace OrangeHRM\Tests\Wfo\Dao;

use DateTime;
use OrangeHRM\Config\Config;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoScheduleUploadDao;

/**
 * WfoLookups.yaml sub-units: 1 Organization > (2 HR > 5 HR Operations), 3 Engineering. Locations 1 Pune, 2 Mumbai.
 *
 * @group Wfo
 * @group Dao
 */
class WfoScheduleUploadDaoTest extends KernelTestCase
{
    private WfoScheduleUploadDao $dao;

    protected function setUp(): void
    {
        $this->dao = new WfoScheduleUploadDao();
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoLookups.yaml'
        );
        TestDataService::truncateSpecificTables([WfoScheduleUpload::class]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([WfoScheduleUpload::class]);
        parent::tearDown();
    }

    private function upload(int $locationId, int $subunitId, string $from): WfoScheduleUpload
    {
        $upload = new WfoScheduleUpload();
        $upload->setLocation($this->getReference(Location::class, $locationId));
        $upload->setSubunit($this->getReference(Subunit::class, $subunitId));
        $upload->setEffectiveFrom(new DateTime($from));
        $upload->setFileName('f.xlsx');
        $upload->setStoredName('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $upload->setRowCount(1);
        $upload->setSavedCount(1);
        $upload->setFailedCount(0);
        $upload->setRows([['line' => 2, 'employeeId' => 'E1', 'empNumber' => 1, 'name' => 'A B',
            'weekdays' => ['Mon'], 'error' => null]]);
        $upload->setCreatedAt(new DateTime('2026-12-12 10:00:00'));
        return $this->dao->saveUpload($upload);
    }

    private function getReference(string $class, int $id): object
    {
        return $this->getEntityManager()->getReference($class, $id);
    }

    public function testSaveGetListAndCount(): void
    {
        $a = $this->upload(1, 2, '2026-12-14');
        $b = $this->upload(2, 3, '2026-12-21');
        $this->getEntityManager()->clear();

        $loaded = $this->dao->getUpload($a->getId());
        $this->assertSame('HR', $loaded->getSubunit()->getName());
        $this->assertSame('Mon', $loaded->getRows()[0]['weekdays'][0]);
        $this->assertNull($this->dao->getUpload(9999));
        $this->assertSame(2, $this->dao->countUploads());
        $this->assertSame(
            [$b->getId(), $a->getId()],
            array_map(fn ($u) => $u->getId(), $this->dao->getUploads(null, 10, 0))
        );
        $this->assertCount(1, $this->dao->getUploads(null, 1, 1));
    }

    public function testSummariesAreScalarNewestFirstAndUploadsLoadByIds(): void
    {
        $a = $this->upload(1, 2, '2026-12-14');
        $b = $this->upload(2, 3, '2026-12-21');
        $this->getEntityManager()->clear();

        $this->assertSame([
            ['id' => $b->getId(), 'locationId' => 2, 'subunitId' => 3, 'effectiveFrom' => '2026-12-21'],
            ['id' => $a->getId(), 'locationId' => 1, 'subunitId' => 2, 'effectiveFrom' => '2026-12-14'],
        ], $this->dao->getUploadSummaries());
        $this->assertSame([], $this->dao->getUploadsByIds([]));
        $this->assertSame(
            [$a->getId() => 'HR'],
            array_map(fn ($u) => $u->getSubunit()->getName(), $this->dao->getUploadsByIds([$a->getId()]))
        );
        $this->assertSame([], $this->dao->getUserDetails([]));
    }

    public function testGetNarrowerUploadsOnlyStrictDescendantsSameLocationOnOrBefore(): void
    {
        $this->upload(1, 5, '2026-12-14');      // Pune, HR Operations: strict descendant of HR, on time
        $this->upload(1, 2, '2026-12-14');      // Pune, HR itself: not strictly narrower
        $this->upload(2, 5, '2026-12-14');      // Mumbai: other location
        $this->upload(1, 5, '2026-12-28');      // too late
        $this->upload(1, 3, '2026-12-14');      // Engineering: not a descendant of HR

        $found = $this->dao->getNarrowerUploads(1, 2, new DateTime('2026-12-21'));

        $this->assertCount(1, $found);
        $this->assertSame(5, $found[0]->getSubunit()->getId());
        $this->assertSame(1, $found[0]->getLocation()->getId());
        $this->assertSame('2026-12-14', $found[0]->getEffectiveFrom()->format('Y-m-d'));

        // from the root, everything below it counts
        $this->assertCount(3, $this->dao->getNarrowerUploads(1, 1, new DateTime('2026-12-21')));
    }
}
