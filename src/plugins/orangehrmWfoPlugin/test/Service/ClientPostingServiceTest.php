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
}
