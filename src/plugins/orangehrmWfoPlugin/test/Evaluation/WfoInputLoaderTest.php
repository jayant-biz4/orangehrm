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

namespace OrangeHRM\Tests\Wfo\Evaluation;

use DateTime;
use DateTimeZone;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Source\SourceStatusChange;
use OrangeHRM\Config\Config;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Dao\WfoInputDaoTest;
use OrangeHRM\Wfo\Evaluation\EmployeeInputs;
use OrangeHRM\Wfo\Evaluation\WfoInputLoader;

/**
 * Fixture: WfoInputDao.yaml (go-live 2027-01-04). Today is Tue 2027-01-12, so inputs run to 2027-02-09.
 * @group Wfo
 * @group Evaluation
 */
class WfoInputLoaderTest extends KernelTestCase
{
    private const TODAY = '2027-01-12';

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoInputDao.yaml'
        );
        WfoInputDaoTest::insertRecordSources($this->getEntityManager()->getConnection(), [
            1 => ['essl', null],
            5 => ['web', 'web'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_record_source');
        parent::tearDown();
    }

    /**
     * @param SourceStatusChange[] $esslChanges
     */
    private function loader(bool $esslActive = true, array $esslChanges = []): WfoInputLoader
    {
        $sources = $this->getMockBuilder(AttendanceSourceService::class)
            ->onlyMethods(['getDayStart', 'isActive', 'getStatusChanges'])
            ->getMock();
        $sources->method('getDayStart')->willReturnCallback(fn (string $key) => $key === 'essl' ? '08:00' : '00:00');
        $sources->method('isActive')->willReturnCallback(fn (string $key) => $key === 'essl' && $esslActive);
        $sources->method('getStatusChanges')
            ->willReturnCallback(fn (string $key) => $key === 'essl' ? $esslChanges : []);
        $loader = new WfoInputLoader();
        $loader->setAttendanceSourceService($sources);
        return $loader;
    }

    public function testOnlyEmployeesWithAnAssignment(): void
    {
        $inputs = $this->loader()->load([1, 2, 3, 4, 5], self::TODAY);

        $this->assertSame([1, 2, 3, 5], array_keys($inputs));
        $this->assertContainsOnlyInstancesOf(EmployeeInputs::class, $inputs);
    }

    public function testNothingBeforeGoLiveIsSet(): void
    {
        $this->getEntityManager()->getConnection()
            ->update('hs_hr_config', ['value' => ''], ['name' => 'wfo.go_live_date']);

        $this->assertSame([], $this->loader()->load([1, 2, 3, 5], self::TODAY));
    }

    public function testInputsOfOneEmployee(): void
    {
        $in = $this->loader()->load([1], self::TODAY)[1];

        $this->assertSame(1, $in->empNumber);
        $this->assertSame('2020-05-01', $in->joinedDate);
        $this->assertSame('2027-01-04', $in->goLiveDate);
        $this->assertSame([['from' => '2026-09-01', 'to' => '2026-10-01']], $in->gaps);
        $this->assertSame([['from' => '2027-01-04', 'policyId' => 1]], $in->assignments);
        $this->assertSame([1 => [
            ['from' => '2027-01-04', 'id' => 10, 'period' => 'W', 'scheduleType' => 'FIXED', 'requiredDays' => 2],
            ['from' => '2027-02-01', 'id' => 11, 'period' => 'W', 'scheduleType' => 'FIXED', 'requiredDays' => 3],
        ]], $in->versions);
        $this->assertSame([['from' => '2027-01-04', 'weekdays' => 10], ['from' => '2027-02-01', 'weekdays' => 21]], $in->schedules);
        $this->assertSame([
            ['from' => '2027-01-18', 'to' => '2027-01-22', 'clientName' => 'Globex'],
            ['from' => '2027-03-01', 'to' => null, 'clientName' => 'Acme'],
        ], $in->postings);
        $this->assertSame([1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 4, 6 => 8, 7 => 8], $in->workWeek);
        // Pune (location 1) from go-live to today + 28
        $this->assertSame(['2027-01-14' => 4, '2027-01-26' => 0], $in->holidays);
        $this->assertSame('FULL', $in->leave['2027-01-05']);
        $this->assertSame(['in' => '09:00:00', 'out' => null, 'webOnly' => false], $in->presence['2027-01-05']);
        $this->assertSame(['in' => null, 'out' => null, 'webOnly' => true], $in->presence['2027-01-08']);
        $this->assertSame(['2027-01-05' => true, '2027-01-07' => false], $in->corrections);
        $this->assertNull($in->noPresenceSourceSince);
    }

    public function testRangeLimitsOnlyDatedInputs(): void
    {
        $in = $this->loader()->load([1], self::TODAY, '2027-01-08', '2027-01-08')[1];

        $this->assertSame('2027-01-04', $in->goLiveDate);
        $this->assertSame([['from' => '2026-09-01', 'to' => '2026-10-01']], $in->gaps);
        $this->assertSame([['from' => '2027-01-04', 'policyId' => 1]], $in->assignments);
        $this->assertCount(2, $in->versions[1]);
        $this->assertCount(2, $in->schedules);
        $this->assertCount(2, $in->postings);
        $this->assertCount(3, $in->moduleSwitches);
        $this->assertSame([], $in->holidays);
        $this->assertSame(['2027-01-08' => 'HALF'], $in->leave);
        $this->assertSame([], $in->corrections);
        $this->assertSame(['2027-01-08'], array_keys($in->presence));
        // Dated 7 Jan, outside the range, but it names 8 Jan as its make-up date
        $this->assertSame([
            '2027-01-07' => ['status' => 'APPROVED_MAKEUP', 'makeupDate' => '2027-01-08', 'decidedOn' => '2027-01-07'],
        ], $in->exceptions);

        $this->assertSame(['2027-01-14' => 4], $this->loader()->load([1], self::TODAY, '2027-01-14', '2027-01-14')[1]->holidays);
        $this->assertSame(['2027-01-05' => 'FULL'], $this->loader()->load([1], self::TODAY, '2027-01-05', '2027-01-05')[1]->leave);
    }

    public function testExemptAssignmentAndUnknownJoinedDate(): void
    {
        $in = $this->loader()->load([2], self::TODAY)[2];

        $this->assertNull($in->joinedDate);
        $this->assertSame(
            [['from' => '2027-01-04', 'policyId' => 1], ['from' => '2027-02-01', 'policyId' => null]],
            $in->assignments
        );
        // Mumbai: its own holiday is outside the range
        $this->assertSame(['2027-01-14' => 4, '2027-01-26' => 0], $in->holidays);
    }

    public function testTerminatedWithoutGapRowGetsAnOpenGap(): void
    {
        $this->assertSame(
            [['from' => '2027-01-20', 'to' => null]],
            $this->loader()->load([3], self::TODAY)[3]->gaps
        );
    }

    public function testSettingsHistoryOrdered(): void
    {
        $settings = $this->loader()->load([1], self::TODAY)[1]->settings;

        $this->assertSame([
            ['from' => '1970-01-01', 'value' => '2'],
            ['from' => '2027-02-01', 'value' => '3'],
        ], $settings['makeup_weeks']);
        $this->assertSame([['from' => '1970-01-01', 'value' => '2']], $settings['settling_work_days']);
    }

    public function testActiveExceptionsInTheRangeWithTheLocalDecisionDate(): void
    {
        $inputs = $this->loader()->load([1, 2, 5], self::TODAY);

        $this->assertSame([
            '2027-01-07' => ['status' => 'APPROVED_MAKEUP', 'makeupDate' => '2027-01-08', 'decidedOn' => '2027-01-07'],
            '2027-01-12' => ['status' => 'PENDING', 'makeupDate' => null, 'decidedOn' => null],
        ], $inputs[1]->exceptions);
        $this->assertSame([
            '2027-01-14' => ['status' => 'APPROVED_WAIVED', 'makeupDate' => null, 'decidedOn' => '2027-01-13'],
        ], $inputs[2]->exceptions);
        $this->assertSame([], $inputs[5]->exceptions);
    }

    public function testModuleSwitchesInLocalDates(): void
    {
        $this->assertSame([
            ['date' => '2027-01-01', 'on' => true],
            ['date' => '2027-01-10', 'on' => false],
            ['date' => '2027-01-18', 'on' => true],
        ], $this->loader()->load([1], self::TODAY)[1]->moduleSwitches);
    }

    public function testNoPresenceSourceSince(): void
    {
        $utc = new DateTimeZone('UTC');
        $changes = [
            new SourceStatusChange(false, new DateTime('2027-01-02 10:00:00', $utc)),
            new SourceStatusChange(true, new DateTime('2027-01-03 10:00:00', $utc)),
            // 2027-01-11 01:30 in India
            new SourceStatusChange(false, new DateTime('2027-01-10 20:00:00', $utc)),
        ];

        $this->assertNull($this->loader(true, $changes)->load([1], self::TODAY)[1]->noPresenceSourceSince);
        $this->assertSame(
            '2027-01-11',
            $this->loader(false, $changes)->load([1], self::TODAY)[1]->noPresenceSourceSince
        );
        $this->assertSame('1970-01-01', $this->loader(false)->load([1], self::TODAY)[1]->noPresenceSourceSince);
    }
}
