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
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Wfo\Service\ClientPostingService;

/**
 * Postings: 1 employee 7 Acme 2026-12-14..2026-12-31; 2 employee 1 Globex from 2027-01-04 (open-ended)
 *
 * @group Wfo
 * @group Service
 */
class ClientPostingServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private function create(int $empNumber, string $from, ?string $to, string $client = 'Initech')
    {
        return (new ClientPostingService())->create(
            $empNumber,
            new DateTime($from),
            $to === null ? null : new DateTime($to),
            $client,
            'On site'
        );
    }

    private function find(int $id): ?WfoClientPosting
    {
        $this->getEntityManager()->clear();
        return $this->getEntityManager()->find(WfoClientPosting::class, $id);
    }

    public function testCreatePosting(): void
    {
        $posting = $this->create(4, '2026-12-14', '2026-12-20', '  Initech ');
        $this->assertNotNull($posting->getId());
        $this->assertEquals('Initech', $posting->getClientName());
        $this->assertEquals('On site', $posting->getNote());
        $this->assertEquals(1, $posting->getCreatedBy()->getId());
        $this->assertEquals(1, $this->historyCount(ClientPostingService::HISTORY_ENTITY, WfoHistory::ACTION_CREATE));
    }

    public function testToBeforeFromAndBlankClientRefused(): void
    {
        $this->assertInvalid(fn () => $this->create(4, '2026-12-14', '2026-12-13'), 'toDate');
        $this->assertInvalid(fn () => $this->create(4, '2026-12-14', null, '  '), 'clientName');
        $this->assertInvalid(fn () => $this->create(99, '2026-12-14', null), 'empNumber');
    }

    public function testPostingOverlapRefused(): void
    {
        $this->assertInvalid(fn () => $this->create(7, '2026-12-28', '2027-01-10'), 'fromDate');
        $this->assertInvalid(fn () => $this->create(7, '2026-12-01', null), 'fromDate');
        $this->assertInvalid(fn () => $this->create(7, '2026-12-01', '2026-12-14'), 'fromDate');
        // touching ranges don't overlap
        $this->assertNotNull($this->create(7, '2027-01-01', null)->getId());
    }

    public function testOpenEndedPostingThenEnd(): void
    {
        $posting = $this->create(4, '2027-01-04', null);
        $this->assertNull($posting->getToDate());

        $service = new ClientPostingService();
        $this->assertInvalid(fn () => $service->end($posting->getId(), new DateTime('2027-01-03')), 'toDate');
        $service->end($posting->getId(), new DateTime('2027-01-31'));
        $ended = $this->find($posting->getId());
        $this->assertEquals('2027-01-31', $ended->getToDate()->format('Y-m-d'));
        $this->assertEquals(1, $ended->getUpdatedBy()->getId());
        $this->assertEquals(1, $this->historyCount(ClientPostingService::HISTORY_ENTITY, WfoHistory::ACTION_UPDATE));

        // free again after the end
        $this->assertNotNull($this->create(4, '2027-02-01', null)->getId());
    }

    public function testEndCannotOverlapAnotherPosting(): void
    {
        $this->create(7, '2027-01-11', null);
        $this->assertInvalid(fn () => (new ClientPostingService())->end(1, new DateTime('2027-01-20')), 'toDate');
    }

    public function testDeletePosting(): void
    {
        (new ClientPostingService())->deletePostings([1]);
        $this->assertNull($this->find(1));
        $this->assertEquals(1, $this->historyCount(ClientPostingService::HISTORY_ENTITY, WfoHistory::ACTION_DELETE));

        $this->expectException(RecordNotFoundException::class);
        (new ClientPostingService())->delete(1);
    }

    public function testDeletePostingsAllOrNone(): void
    {
        $this->assertForbidden(fn () => (new ClientPostingService())->deletePostings([1, 2]));
        $this->assertNotNull($this->find(1));
    }

    public function testHrCannotChangeOwnRecords(): void
    {
        $service = new ClientPostingService();
        $this->assertForbidden(fn () => $this->create(1, '2026-12-14', '2026-12-20'));
        $this->assertForbidden(fn () => $service->end(2, new DateTime('2027-01-31')));
        $this->assertForbidden(fn () => $service->delete(2));
        $this->assertNull($this->find(2)->getToDate());

        $this->actAs(2, 2);
        $service = new ClientPostingService();
        $service->end(2, new DateTime('2027-01-31'));
        $this->assertEquals('2027-01-31', $this->find(2)->getToDate()->format('Y-m-d'));
        $service->delete(2);
        $this->assertNull($this->find(2));
    }

    /**
     * @return int[] posting ids in list order
     */
    private function listIds(?int $empNumber, string $status, int $limit = 50, int $offset = 0): array
    {
        return array_map(
            fn (WfoClientPosting $posting) => $posting->getId(),
            (new ClientPostingService())->getPostingList($empNumber, $status, $limit, $offset)
        );
    }

    public function testListAcrossEmployeesByStatus(): void
    {
        // today is 2026-12-12; fixtures: 1 upcoming (emp 7), 2 upcoming open-ended (emp 1)
        $started = $this->create(4, '2026-12-01', '2026-12-20')->getId();
        $openEnded = $this->create(5, '2026-12-01', null)->getId();
        $startsToday = $this->create(3, '2026-12-12', '2026-12-12')->getId();
        $endsToday = $this->create(2, '2026-12-01', '2026-12-12')->getId();
        $ended = $this->create(4, '2026-11-01', '2026-11-30')->getId();

        // newest from date first, the later id first on a tie
        $this->assertEquals([$startsToday, $endsToday, $openEnded, $started], $this->listIds(null, 'current'));
        $this->assertEquals([2, 1], $this->listIds(null, 'upcoming'));
        $this->assertEquals([$ended], $this->listIds(null, 'past'));
        $this->assertEquals(
            [2, 1, $startsToday, $endsToday, $openEnded, $started, $ended],
            $this->listIds(null, 'all')
        );
        $this->assertEquals(4, (new ClientPostingService())->countPostings(null, 'current'));
        $this->assertEquals(7, (new ClientPostingService())->countPostings(null, 'all'));

        // one employee, and paging
        $this->assertEquals([$started, $ended], $this->listIds(4, 'all'));
        $this->assertEquals([$started], $this->listIds(4, 'current'));
        $this->assertEquals([1], $this->listIds(null, 'all', 1, 1));
        $this->assertEquals(2, (new ClientPostingService())->countPostings(4, 'all'));
    }

    public function testOpenEndedStoredPostingStillListedAndEndable(): void
    {
        $this->assertContains(2, $this->listIds(null, 'upcoming'));
        $this->actAs(2, 2);
        $service = new ClientPostingService();
        $service->end(2, new DateTime('2027-01-31'));
        $this->assertContains(2, $this->listIds(null, 'upcoming'));
        $this->assertNotContains(2, $this->listIds(null, 'past'));
    }

    public function testEmployeeInRows(): void
    {
        $this->create(6, '2026-12-01', '2026-12-31');
        $postings = (new ClientPostingService())->getPostingList(6, 'all', 50, 0);
        $this->assertCount(1, $postings);
        $this->assertEquals('E006', $postings[0]->getEmployee()->getEmployeeId());
        $this->assertNotNull($postings[0]->getEmployee()->getEmployeeTerminationRecord());
    }

    private function postingsOf(int $empNumber): array
    {
        $this->getEntityManager()->clear();
        return array_map(
            fn (WfoClientPosting $p) => $p->getClientName() . ' ' . $p->getFromDate()->format('Y-m-d') . '..'
                . ($p->getToDate() === null ? 'open' : $p->getToDate()->format('Y-m-d')),
            $this->getEntityManager()->getRepository(WfoClientPosting::class)
                ->findBy(['employee' => $empNumber], ['fromDate' => 'ASC'])
        );
    }

    private function plan(array $existing, string $from, string $to): array
    {
        $postings = [];
        foreach ($existing as $i => [$pFrom, $pTo]) {
            $postings[] = (new WfoClientPosting())
                ->setClientName('P' . $i)
                ->setFromDate(new DateTime($pFrom))
                ->setToDate($pTo === null ? null : new DateTime($pTo));
        }
        return array_map(
            fn (array $step) => [$step['posting']->getClientName(), $step['action'], $step['endDate'], $step['startDate']],
            (new ClientPostingService())->planOverwrites($postings, $from, $to)
        );
    }

    /**
     * Review Focus 1: the five shapes, open-ended included; touching postings are left alone
     */
    public function testPlanOverwrites(): void
    {
        $this->assertSame([], $this->plan([['2027-01-01', '2027-01-03'], ['2027-02-01', null]], '2027-01-04', '2027-01-31'));
        $this->assertSame(
            [['P0', 'DELETE', null, null]],
            $this->plan([['2027-01-10', '2027-01-20']], '2027-01-04', '2027-01-31')
        );
        $this->assertSame(
            [['P0', 'END', '2027-01-03', null]],
            $this->plan([['2026-12-01', '2027-01-10']], '2027-01-04', '2027-01-31')
        );
        $this->assertSame(
            [['P0', 'START', null, '2027-02-01']],
            $this->plan([['2027-01-10', null]], '2027-01-04', '2027-01-31')
        );
        $this->assertSame(
            [['P0', 'SPLIT', '2027-01-03', '2027-02-01']],
            $this->plan([['2026-12-01', null]], '2027-01-04', '2027-01-31')
        );
    }

    public function testSaveUploadedPostingOverwritesByTrimming(): void
    {
        // Employee 1 is the caller: use 4, with an open-ended posting from 2026-12-01
        $this->create(4, '2026-12-01', null, 'Globex');
        $service = new ClientPostingService();
        $steps = $service->saveUploadedPosting(4, '2027-01-04', '2027-01-31', 'Acme', null);
        $this->assertSame(['SPLIT'], array_column($steps, 'action'));
        $this->assertSame(
            ['Globex 2026-12-01..2027-01-03', 'Acme 2027-01-04..2027-01-31', 'Globex 2027-02-01..open'],
            $this->postingsOf(4)
        );
        $created = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findBy(['entity' => ClientPostingService::HISTORY_ENTITY, 'action' => WfoHistory::ACTION_CREATE], ['id' => 'DESC'], 1);
        $this->assertSame('upload', $created[0]->getNewValue()['source']);

        $this->assertInvalid(fn () => $service->saveUploadedPosting(4, '2027-03-01', '2027-03-31', ' ', null), 'clientName');
        $this->expectException(\OrangeHRM\Core\Api\V2\Exception\ForbiddenException::class);
        $service->saveUploadedPosting(1, '2027-03-01', '2027-03-31', 'Acme', null);
    }
}
