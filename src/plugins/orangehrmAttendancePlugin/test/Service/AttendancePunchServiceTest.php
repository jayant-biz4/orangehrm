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

namespace OrangeHRM\Tests\Attendance\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Attendance\Dao\AttendanceRecordSourceDao;
use OrangeHRM\Attendance\Dto\PunchData;
use OrangeHRM\Attendance\Service\AttendancePunchService;
use OrangeHRM\Attendance\Service\AttendanceQueryService;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\Config\Config;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 * @group Service
 */
class AttendancePunchServiceTest extends TestCase
{
    private AttendancePunchService $punchService;
    private AttendanceQueryService $queryService;
    private DateTimeZone $kolkata;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmAttendancePlugin/test/fixtures/AttendancePunchService.yml'
        );
        $this->punchService = new AttendancePunchService();
        $this->queryService = new AttendanceQueryService();
        $this->kolkata = new DateTimeZone('Asia/Kolkata');
    }

    private function punch(int $empNumber, string $time, ?string $note = null): PunchData
    {
        return new PunchData($empNumber, new DateTime($time, $this->kolkata), $this->kolkata, $note);
    }

    private function record(int $id): AttendanceRecord
    {
        $this->getEntityManager()->clear();
        return $this->getEntityManager()->getRepository(AttendanceRecord::class)->find($id);
    }

    private function sources(int $id): array
    {
        return (new AttendanceRecordSourceDao())->getSourceKeys([$id])[$id];
    }

    public function testCreateRecordPunchedIn(): void
    {
        $id = $this->punchService->createRecord(
            $this->punch(2, '2026-12-03 09:15:00', 'in'),
            null,
            new PunchOrigin('api', 7)
        );
        $record = $this->record($id);
        $this->assertEquals(AttendanceRecord::STATE_PUNCHED_IN, $record->getState());
        $this->assertEquals('2026-12-03 09:15:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertEquals('2026-12-03 03:45:00', $record->getPunchInUtcTime()->format('Y-m-d H:i:s'));
        $this->assertEquals('5.5', $record->getPunchInTimeOffset());
        $this->assertEquals('Asia/Kolkata', $record->getPunchInTimezoneName());
        $this->assertEquals('in', $record->getPunchInNote());
        $this->assertEquals(['punchIn' => 'api', 'punchOut' => null], $this->sources($id));
    }

    public function testCreateRecordPunchedOut(): void
    {
        $id = $this->punchService->createRecord(
            $this->punch(2, '2026-12-03 09:15:00'),
            $this->punch(2, '2026-12-03 18:00:00'),
            new PunchOrigin('api')
        );
        $record = $this->record($id);
        $this->assertEquals(AttendanceRecord::STATE_PUNCHED_OUT, $record->getState());
        $this->assertEquals('2026-12-03 12:30:00', $record->getPunchOutUtcTime()->format('Y-m-d H:i:s'));
        $this->assertEquals(['punchIn' => 'api', 'punchOut' => 'api'], $this->sources($id));
    }

    public function testReplacePunchesKeepsOutSourceAndNotes(): void
    {
        $this->punchService->setPunchOut(5, $this->punch(2, '2026-12-01 18:00:00', 'web out'), new PunchOrigin('web'));
        $this->punchService->replacePunches(
            5,
            $this->punch(2, '2026-12-01 08:30:00'),
            $this->punch(2, '2026-12-01 18:00:00'),
            null
        );
        $record = $this->record(5);
        $this->assertEquals('2026-12-01 08:30:00', $record->getPunchInUserTime()->format('Y-m-d H:i:s'));
        $this->assertNull($record->getPunchInNote());
        $this->assertEquals('web out', $record->getPunchOutNote());
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'web'], $this->sources(5));
    }

    public function testReplacePunchesNullNoteKeepsHrNote(): void
    {
        $this->punchService->replacePunches(
            2,
            $this->punch(1, '2026-12-01 08:00:00'),
            $this->punch(1, '2026-12-01 19:00:00'),
            new PunchOrigin('api')
        );
        $record = $this->record(2);
        $this->assertEquals('HR note', $record->getPunchInNote());
        $this->assertEquals('out note', $record->getPunchOutNote());
        $this->assertEquals('2026-12-01 19:00:00', $record->getPunchOutUserTime()->format('Y-m-d H:i:s'));
        $this->assertEquals('api', $this->sources(2)['punchOut']);
    }

    public function testReplacePunchesClearsPunchOut(): void
    {
        $this->punchService->replacePunches(2, $this->punch(1, '2026-12-01 08:00:00'), null, null);
        $record = $this->record(2);
        $this->assertEquals(AttendanceRecord::STATE_PUNCHED_IN, $record->getState());
        $this->assertNull($record->getPunchOutUserTime());
        $this->assertNull($record->getPunchOutUtcTime());
    }

    public function testSetPunchOut(): void
    {
        $this->punchService->setPunchOut(1, $this->punch(1, '2026-12-01 17:00:00', 'bye'), new PunchOrigin('api', 3));
        $record = $this->record(1);
        $this->assertEquals(AttendanceRecord::STATE_PUNCHED_OUT, $record->getState());
        $this->assertEquals('bye', $record->getPunchOutNote());
        $this->assertEquals('early', $record->getPunchInNote());
        $this->assertEquals(['punchIn' => 'unknown', 'punchOut' => 'api'], $this->sources(1));
    }

    public function testRecordsInWorkDay(): void
    {
        $views = $this->queryService->getRecordsInWorkDay(1, '2026-12-01 08:00:00', '2026-12-02 08:00:00');
        $this->assertEquals([2, 3], array_map(fn ($view) => $view->getId(), $views));
        $this->assertEquals('unknown', $views[0]->getInSource());
        $this->assertEquals('unknown', $views[0]->getOutSource());
        $this->assertNull($views[1]->getOutSource());
        $this->assertEquals('HR note', $views[0]->getPunchInNote());
        $this->assertEquals(1, $views[0]->getEmpNumber());
    }

    public function testViewsAreCopies(): void
    {
        $view = $this->queryService->getRecordsInWorkDay(1, '2026-12-01 08:00:00', '2026-12-02 08:00:00')[0];
        $view->getPunchInUserTime()->modify('+1 day');
        $this->assertEquals('2026-12-01 08:00:00', $view->getPunchInUserTime()->format('Y-m-d H:i:s'));
    }
}
