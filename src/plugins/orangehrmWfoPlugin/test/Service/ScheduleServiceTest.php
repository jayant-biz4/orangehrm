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
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoScheduleUpload;
use OrangeHRM\Wfo\Service\ScheduleService;

/**
 * Employee 7 on Standard (FIXED 2), 4 on Managers (FIXED 3), 2 on Monthly flex, 3 has no assignment.
 * Work week: Mon-Thu full, Fri half, Sat and Sun off.
 *
 * @group Wfo
 * @group Service
 */
class ScheduleServiceTest extends AbstractWfoEmployeeSetupTestCase
{
    private function save(int $empNumber, array $weekdays, string $from)
    {
        return (new ScheduleService())->save($empNumber, $weekdays, new DateTime($from));
    }

    public function testSaveSchedule(): void
    {
        $schedule = $this->save(7, ['Thu', 'Tue'], '2026-12-14');
        $this->assertNotNull($schedule->getId());
        $this->assertEquals(['Tue', 'Thu'], $schedule->getWeekdayNames());
        $this->assertEquals(1, $schedule->getCreatedBy()->getId());
        $this->assertEquals(1, $this->historyCount(ScheduleService::HISTORY_ENTITY, WfoHistory::ACTION_CREATE));

        // same date again replaces it
        $again = $this->save(7, ['Mon', 'Wed'], '2026-12-14');
        $this->assertEquals($schedule->getId(), $again->getId());
        $this->assertEquals(['Mon', 'Wed'], $again->getWeekdayNames());
        $this->assertEquals(1, $this->historyCount(ScheduleService::HISTORY_ENTITY, WfoHistory::ACTION_UPDATE));
    }

    public function testScheduleDateMustBeMonday(): void
    {
        $this->assertInvalid(fn () => $this->save(7, ['Tue', 'Thu'], '2026-12-15'), 'effectiveFrom');
    }

    public function testScheduleCountMustMatchVersion(): void
    {
        $this->assertInvalid(fn () => $this->save(4, ['Mon', 'Wed'], '2026-12-14'), 'weekdays');
        // a repeated day counts once
        $this->assertInvalid(fn () => $this->save(4, ['Mon', 'Wed', 'Wed'], '2026-12-14'), 'weekdays');
        $this->assertEquals(
            ['Mon', 'Wed', 'Thu'],
            $this->save(4, ['Mon', 'Wed', 'Thu'], '2026-12-14')->getWeekdayNames()
        );
    }

    public function testScheduleWeekdayMustBeWorkingDay(): void
    {
        $this->assertInvalid(fn () => $this->save(7, ['Tue', 'Sat'], '2026-12-14'), 'weekdays');
        // half day is not a full working day
        $this->assertInvalid(fn () => $this->save(7, ['Mon', 'Fri'], '2026-12-14'), 'weekdays');
        $this->assertInvalid(fn () => $this->save(7, ['Mon', 'Xyz'], '2026-12-14'), 'weekdays');
    }

    public function testScheduleNeedsFixedAssignment(): void
    {
        $this->assertInvalid(fn () => $this->save(2, ['Tue', 'Thu'], '2026-12-14'), 'effectiveFrom');
        $this->assertInvalid(fn () => $this->save(3, ['Tue', 'Thu'], '2026-12-14'), 'effectiveFrom');
        $this->assertInvalid(fn () => $this->save(99, ['Tue', 'Thu'], '2026-12-14'), 'empNumber');
    }

    public function testHrCannotChangeOwnRecords(): void
    {
        $this->assertForbidden(fn () => $this->save(1, ['Tue', 'Thu'], '2026-12-14'));
        $this->assertEquals(0, $this->historyCount(ScheduleService::HISTORY_ENTITY, WfoHistory::ACTION_CREATE));

        $this->actAs(2, 2);
        $this->assertEquals(['Tue', 'Thu'], $this->save(1, ['Tue', 'Thu'], '2026-12-14')->getWeekdayNames());
    }

    private function makeUpload(): WfoScheduleUpload
    {
        $em = $this->getEntityManager();
        $em->getConnection()->executeStatement(
            "INSERT IGNORE INTO hs_hr_country (cou_code, name, cou_name, iso3, numcode) VALUES ('IN', 'INDIA', 'India', 'IND', 356)"
        );
        $em->getConnection()->executeStatement(
            "INSERT IGNORE INTO ohrm_location (id, name, country_code) VALUES (1, 'Pune', 'IN')"
        );
        $upload = new WfoScheduleUpload();
        $upload->setLocation($em->getReference(Location::class, 1));
        $upload->setSubunit($em->getReference(Subunit::class, 1));
        $upload->setEffectiveFrom(new DateTime('2026-12-14'));
        $upload->setFileName('f.xlsx');
        $upload->setStoredName('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $upload->setRowCount(0);
        $upload->setSavedCount(0);
        $upload->setFailedCount(0);
        $upload->setRows([]);
        $upload->setCreatedAt(new DateTime('2026-12-12 10:00:00'));
        $em->persist($upload);
        $em->flush();
        return $upload;
    }

    public function testSaveStoresRemarkAndUploadAndReplacesThemOnSameDate(): void
    {
        $service = new ScheduleService();
        $schedule = $service->save(7, ['Tue', 'Thu'], new DateTime('2026-12-14'), '  Team move  ');
        $this->assertSame('Team move', $schedule->getRemark());
        $this->assertNull($schedule->getUpload());

        $upload = $this->makeUpload();
        $again = $service->save(7, ['Mon', 'Wed'], new DateTime('2026-12-14'), null, $upload);
        $this->assertSame($schedule->getId(), $again->getId());
        $this->assertNull($again->getRemark());
        $this->assertSame($upload->getId(), $again->getUpload()->getId());

        $third = $service->save(7, ['Mon', 'Wed'], new DateTime('2026-12-14'), '   ');
        $this->assertNull($third->getRemark());
        $this->assertNull($third->getUpload());
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE ohrm_wfo_schedule SET upload_id = NULL');
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_wfo_schedule_upload');
    }

    public function testRemarkLongerThan255IsRejected(): void
    {
        $this->assertInvalid(
            fn () => (new ScheduleService())->save(7, ['Tue', 'Thu'], new DateTime('2026-12-14'), str_repeat('x', 256)),
            'remark'
        );
        $schedule = (new ScheduleService())->save(7, ['Tue', 'Thu'], new DateTime('2026-12-14'), str_repeat('x', 255));
        $this->assertSame(255, strlen($schedule->getRemark()));
    }

    public function testHistorySnapshotHasRemarkAndUploadId(): void
    {
        (new ScheduleService())->save(7, ['Tue', 'Thu'], new DateTime('2026-12-14'), 'Because');
        $history = $this->getEntityManager()->getRepository(WfoHistory::class)
            ->findOneBy(['entity' => ScheduleService::HISTORY_ENTITY]);
        $new = $history->getNewValue();
        $this->assertSame('Because', $new['remark']);
        $this->assertArrayHasKey('uploadId', $new);
        $this->assertNull($new['uploadId']);
    }

    public function testCheckWeekdaysReturnsMessageForWrongCount(): void
    {
        $this->assertSame(
            'Choose exactly 2 weekdays',
            (new ScheduleService())->checkWeekdays(7, ['Mon'], new DateTime('2026-12-14'))
        );
    }

    public function testCheckWeekdaysReturnsMessageForNonFixedPolicy(): void
    {
        $this->assertSame(
            'The employee is not on a fixed-weekdays policy on this date (Flexible)',
            (new ScheduleService())->checkWeekdays(2, ['Mon', 'Tue'], new DateTime('2026-12-14'))
        );
    }

    public function testNonFixedMessageNamesTheTypeExemptBlockAndNoPolicy(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $service = new ScheduleService();
        $message = function (int $emp) use ($service) {
            $this->getEntityManager()->clear();
            return $service->checkWeekdays($emp, ['Mon', 'Tue'], new DateTime('2026-12-14'));
        };
        $base = 'The employee is not on a fixed-weekdays policy on this date';

        $connection->executeStatement('UPDATE ohrm_wfo_assignment SET policy_id = NULL WHERE emp_number = 7');
        $this->assertSame("$base (Exempt)", $message(7));
        $connection->executeStatement('UPDATE ohrm_wfo_assignment SET policy_id = 1 WHERE emp_number = 7');
        $connection->executeStatement("UPDATE ohrm_wfo_policy_version SET schedule_type = 'BLOCK' WHERE id = 1");
        $this->assertSame("$base (Block)", $message(7));
        $this->assertSame("$base (No policy)", $message(3));
    }

    public function testCheckWeekdaysReturnsMessageForUnknownWeekday(): void
    {
        $this->assertSame(
            "Unknown weekday 'Xyz'",
            (new ScheduleService())->checkWeekdays(7, ['Mon', 'Xyz'], new DateTime('2026-12-14'))
        );
    }

    public function testCheckWeekdaysNullWhenValid(): void
    {
        $this->assertNull((new ScheduleService())->checkWeekdays(7, ['Tue', 'Thu'], new DateTime('2026-12-14')));
    }
}
