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
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHometownNote;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Dao\WfoHometownDao;
use OrangeHRM\Wfo\Dto\WfoHometownSearchFilterParams;

/**
 * Fork patch (WFO): home-town requests (FR-8)
 *
 * @group Wfo
 * @group Dao
 */
class WfoHometownDaoTest extends KernelTestCase
{
    private WfoHometownDao $dao;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoHometown.yaml'
        );
        $this->dao = new WfoHometownDao();
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([WfoHometownNote::class, WfoHometownRequest::class, User::class, Employee::class]);
        parent::tearDown();
    }

    private function ids(array $requests): array
    {
        return array_map(static fn (WfoHometownRequest $request) => $request->getId(), $requests);
    }

    public function testOverlapFindsPendingAndApprovedOnly(): void
    {
        // 2026-12-05..12-12 overlaps the pending #1; the rejected #3 (12-20..) and cancelled #4 never count
        $this->assertSame([1], $this->ids($this->dao->getActiveOverlapping(1, '2026-12-05', '2026-12-12', null)));
        $this->assertSame([], $this->ids($this->dao->getActiveOverlapping(1, '2026-12-20', '2026-12-31', null)));
        $this->assertSame([], $this->ids($this->dao->getActiveOverlapping(1, '2026-10-01', '2026-10-10', null)));
        // approved #2 (11-05..11-20)
        $this->assertSame([2], $this->ids($this->dao->getActiveOverlapping(1, '2026-11-20', '2026-11-25', null)));
        // another employee's request is not found
        $this->assertSame([5], $this->ids($this->dao->getActiveOverlapping(2, '2026-12-01', '2026-12-31', null)));
    }

    public function testOverlapHonoursExcludeIdAndTouchingRangesDoNotOverlap(): void
    {
        $this->assertSame([], $this->ids($this->dao->getActiveOverlapping(1, '2026-12-05', '2026-12-12', 1)));
        // ends the day before #1 starts, starts the day after #1 ends
        $this->assertSame([], $this->ids($this->dao->getActiveOverlapping(1, '2026-11-21', '2026-11-30', null)));
        $this->assertSame([], $this->ids($this->dao->getActiveOverlapping(1, '2026-12-11', '2026-12-19', null)));
    }

    public function testApprovedPeriodsOf(): void
    {
        $this->assertSame(
            [
                1 => [['from' => '2026-11-05', 'to' => '2026-11-20']],
                2 => [['from' => '2026-12-05', 'to' => '2026-12-15']],
            ],
            $this->dao->getApprovedPeriodsOf([1, 2, 3])
        );
        $this->assertSame([], $this->dao->getApprovedPeriodsOf([3]));
        $this->assertSame([], $this->dao->getApprovedPeriodsOf([]));
    }

    public function testApprovedPeriodsOverlappingARange(): void
    {
        $this->assertSame(
            [2 => [['from' => '2026-12-05', 'to' => '2026-12-15']]],
            $this->dao->getApprovedPeriodsOf([1, 2], '2026-12-15', '2026-12-15')
        );
        $this->assertSame(
            [1 => [['from' => '2026-11-05', 'to' => '2026-11-20']]],
            $this->dao->getApprovedPeriodsOf([1, 2], '2026-11-01', '2026-11-05')
        );
        $this->assertSame([], $this->dao->getApprovedPeriodsOf([1, 2], '2026-11-21', '2026-12-04'));
    }

    public function testScopeEmptyListReturnsNothing(): void
    {
        $filter = new WfoHometownSearchFilterParams();
        $filter->setEmpNumbers([]);
        $this->assertSame([], $this->dao->getRequests($filter));
        $this->assertSame(0, $this->dao->getRequestCount($filter));

        $filter->setEmpNumbers([2]);
        $this->assertSame([5], $this->ids($this->dao->getRequests($filter)));
        $this->assertSame(1, $this->dao->getRequestCount($filter));

        $filter->setEmpNumbers(null);
        $this->assertSame(5, $this->dao->getRequestCount($filter));
    }

    public function testFilterByRangeAndStatus(): void
    {
        $filter = new WfoHometownSearchFilterParams();
        $filter->setFromDate(new DateTime('2026-12-08'));
        $filter->setToDate(new DateTime('2026-12-21'));
        // overlap of range: #1, #3, #5; newest from_date first
        $this->assertSame([3, 5, 1], $this->ids($this->dao->getRequests($filter)));

        $filter->setStatus(WfoHometownRequest::STATUS_APPROVED);
        $this->assertSame([5], $this->ids($this->dao->getRequests($filter)));

        $filter = new WfoHometownSearchFilterParams();
        $filter->setEmpNumber(1);
        $this->assertSame([3, 1, 2, 4], $this->ids($this->dao->getRequests($filter)));
        $filter->setPendingFirst(true);
        $this->assertSame([1, 3, 2, 4], $this->ids($this->dao->getRequests($filter)));

        // a request needing information is open too: after the pending ones, before the closed ones
        $sentBack = $this->dao->find(4);
        $sentBack->setStatus(WfoHometownRequest::STATUS_INFO_REQUESTED);
        $this->dao->save($sentBack);
        $this->assertSame([1, 4, 3, 2], $this->ids($this->dao->getRequests($filter)));
    }

    public function testNotesAreOrderedByTimeThenId(): void
    {
        $notes = $this->dao->find(1)->getNotes();
        $this->assertSame([2, 3, 1], array_map(static fn (WfoHometownNote $note) => $note->getId(), $notes));
        $this->assertSame(WfoHometownNote::KIND_HR_NOTE, $notes[0]->getKind());
        $this->assertSame(3, $notes[0]->getAuthor()->getEmpNumber());
        $this->assertSame([], $this->dao->find(2)->getNotes());
    }

    public function testSaveAndFindRoundTripsConsulted(): void
    {
        $this->assertSame([5, 6], $this->dao->find(2)->getConsulted());
        $this->assertNull($this->dao->find(1)->getConsulted());
        $this->assertNull($this->dao->find(99));

        $request = new WfoHometownRequest();
        $request->setEmployee($this->getEntityManager()->getReference(Employee::class, 3));
        $request->setRequestedFrom(new DateTime('2027-01-04'));
        $request->setRequestedTo(new DateTime('2027-01-08'));
        $request->setFromDate(new DateTime('2027-01-04'));
        $request->setToDate(new DateTime('2027-01-08'));
        $request->setHomeTown('Nagpur');
        $request->setReason('Wedding');
        $request->setSource(WfoHometownRequest::SOURCE_HR);
        $request->setConsulted([7]);
        $request->setCreatedAt(new DateTime('2026-12-28 00:00:00'));
        $saved = $this->dao->save($request);
        $this->getEntityManager()->clear();

        $found = $this->dao->find($saved->getId());
        $this->assertSame(WfoHometownRequest::STATUS_PENDING, $found->getStatus());
        $this->assertSame([7], $found->getConsulted());
        $this->assertSame('2027-01-08', $found->getToDate()->format('Y-m-d'));
    }
}
