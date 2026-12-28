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

namespace OrangeHRM\Tests\Wfo\Api;

use DateTime;
use DateTimeZone;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\AttendanceRecord;
use OrangeHRM\Entity\Country;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoSchedule;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoNeedsSetupAPI;

/**
 * WfoNeedsSetup.yaml: today is 2026-12-12 (UTC 10:00)
 * @group Wfo
 * @group APIv2
 */
class WfoNeedsSetupAPITest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoNeedsSetup.yaml'
        );
        $connection = $this->getEntityManager()->getConnection();
        foreach (AttendanceSourcesSchemaUpdate::BUILT_IN_SOURCES as $key) {
            AttendanceSourcesSchemaUpdate::insertSource($connection, $key, null, false);
        }
        AttendanceSourcesSchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $this->setEsslModuleStatus(true);
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.presence_sources'");
        $connection->insert('hs_hr_config', ['name' => 'wfo.presence_sources', 'value' => '["essl"]']);

        // The fixture's records noted 'eSSL device' came from the essl source; the rest from the web
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $records = $connection->fetchAllAssociative(
            'SELECT id, punch_in_note, punch_out_note, punch_out_utc_time FROM ohrm_attendance_record'
        );
        foreach ($records as $record) {
            $source = fn (?string $note) => $this->getSourceId($note === 'eSSL device' ? 'essl' : 'web');
            $connection->insert('ohrm_attendance_record_source', [
                'attendance_record_id' => $record['id'],
                'punch_in_source_id' => $source($record['punch_in_note']),
                'punch_out_source_id' => $record['punch_out_utc_time'] === null
                    ? null : $source($record['punch_out_note']),
            ]);
        }
    }

    private function getSourceId(string $key): int
    {
        return (int)$this->getEntityManager()->getConnection()
            ->fetchOne('SELECT id FROM ohrm_attendance_source WHERE source_key = ?', [$key]);
    }

    /**
     * Update in place: rows of other tables may point at the module
     */
    private function setEsslModuleStatus(bool $enabled): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->fetchOne("SELECT id FROM ohrm_module WHERE name = 'essl_device'") === false) {
            $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 0, 'display_name' => 'eSSL Device']);
        }
        $connection->update('ohrm_module', ['status' => $enabled ? 1 : 0], ['name' => 'essl_device']);
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_record_source');
        TestDataService::truncateSpecificTables([
            AttendanceRecord::class,
            WfoClientPosting::class,
            WfoSchedule::class,
            WfoAssignment::class,
            WfoAssignmentRule::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoHistory::class,
            User::class,
            Location::class,
            Country::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
        parent::tearDown();
    }

    private function getAll(array $query): array
    {
        $helper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $this->createKernelWithMockServices([Services::DATETIME_HELPER_SERVICE => $helper]);
        $api = new WfoNeedsSetupAPI(new Request(new HttpRequest($query)));
        $result = $api->getAll();
        return [$result->normalize(), $result->getMeta()->all()];
    }

    public function testPagingIsAppliedAfterTheReasonFilter(): void
    {
        [$data, $meta] = $this->getAll(['reason' => 'NO_VALID_SCHEDULE', 'limit' => 1, 'offset' => 1]);
        $this->assertEquals(
            [[
                'empNumber' => 10,
                'name' => 'Fay Future',
                'employeeId' => 'E010',
                'reasons' => ['NO_VALID_SCHEDULE', 'NOT_SEEN_ON_DEVICE'],
                'policyName' => 'Standard',
                'exempt' => false,
                'effectiveFrom' => '2027-01-04',
                'rulesGive' => null,
            ]],
            $data
        );
        $this->assertEquals(['total' => 3, 'presenceSourceActive' => true], $meta);
    }

    public function testLimitZeroReturnsEverything(): void
    {
        $this->addRule(1, 1, 'ONLY', [1]);
        [$data, $meta] = $this->getAll(['limit' => 0]);
        $this->assertCount(9, $data);
        $this->assertEquals(['total' => 9, 'presenceSourceActive' => true], $meta);
    }

    private function getReasons(array $data): array
    {
        return array_column($data, 'reasons', 'empNumber');
    }

    public function testNoteWithoutPresenceSourceIsNotSeen(): void
    {
        // Employee 21's record keeps its 'eSSL device' note but came from the web
        $this->getEntityManager()->getConnection()->update(
            'ohrm_attendance_record_source',
            ['punch_in_source_id' => $this->getSourceId('web')],
            ['attendance_record_id' => 9]
        );
        [$data] = $this->getAll(['limit' => 0]);
        $this->assertEquals(['NOT_SEEN_ON_DEVICE'], $this->getReasons($data)[21]);
    }

    public function testNeedsSetupNotSeenClearedByPresenceRow(): void
    {
        // Employee 21's record came from the web, but the device has punched them in
        $connection = $this->getEntityManager()->getConnection();
        $connection->update(
            'ohrm_attendance_record_source',
            ['punch_in_source_id' => $this->getSourceId('web')],
            ['attendance_record_id' => 9]
        );
        $presence = [
            'emp_number' => 21, 'work_date' => '2026-12-07',
            'first_utc' => '2026-12-07 04:05:00', 'last_utc' => '2026-12-07 04:05:00',
            'first_user_time' => '2026-12-07 09:35:00', 'last_user_time' => '2026-12-07 09:35:00',
            'timezone_offset' => '5.5', 'timezone_name' => 'Asia/Kolkata', 'updated_at' => '2026-12-07 04:10:00',
        ];
        // a row of a source that is not a presence source does not count
        $connection->insert('ohrm_attendance_device_presence', $presence + ['source_id' => $this->getSourceId('web')]);
        [$data] = $this->getAll(['limit' => 0]);
        $this->assertEquals(['NOT_SEEN_ON_DEVICE'], $this->getReasons($data)[21]);

        $connection->insert('ohrm_attendance_device_presence', array_merge($presence, ['source_id' => $this->getSourceId('essl'), 'work_date' => '2026-12-08']));
        [$data] = $this->getAll(['limit' => 0]);
        $this->assertArrayNotHasKey(21, $this->getReasons($data));
    }

    public function testPunchOutFromPresenceSourceIsSeen(): void
    {
        // Employee 13: punched in on the web, out on the device
        [$data] = $this->getAll(['limit' => 0]);
        $this->assertEquals(['NO_VALID_SCHEDULE'], $this->getReasons($data)[13]);
    }

    public function testNoActivePresenceSourceGivesNoNotSeenReason(): void
    {
        $this->setEsslModuleStatus(false);
        [$data, $meta] = $this->getAll(['limit' => 0]);
        $reasons = $this->getReasons($data);

        $this->assertArrayNotHasKey(17, $reasons);
        $this->assertEquals(['NO_VALID_SCHEDULE'], $reasons[10]);
        $this->assertFalse($meta['presenceSourceActive']);
    }

    private function addRule(int $sortOrder, ?int $policyId, string $mode, array $jobTitleIds): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_assignment_rule', [
            'sort_order' => $sortOrder,
            'policy_id' => $policyId,
            'subunit_ids' => '[]',
            'include_children' => 1,
            'job_title_mode' => $mode,
            'job_title_ids' => json_encode($jobTitleIds),
            'location_ids' => '[]',
            'emp_status_ids' => '[]',
            'created_at' => '2026-12-01 00:00:00',
        ]);
    }

    private function getDiffering(): array
    {
        [$data] = $this->getAll(['reason' => 'DIFFERS_FROM_RULES', 'limit' => 0]);
        return array_column($data, 'empNumber');
    }

    public function testPolicyThatDiffersFromTheRulesIsListed(): void
    {
        // Engineers (title 1) -> Standard: 15 has Monthly flex, 20 is Exempt, 18 has Standard
        $this->addRule(1, 1, 'ONLY', [1]);
        $this->assertEqualsCanonicalizing([15, 20], $this->getDiffering());
        [$data] = $this->getAll(['limit' => 0]);
        $this->assertEquals(['DIFFERS_FROM_RULES'], $this->getReasons($data)[15]);
    }

    public function testRulesGivingNothingNeverDiffer(): void
    {
        // No rule matches anyone and no default policy is set
        $this->addRule(1, 1, 'ONLY', [99]);
        $this->assertSame([], $this->getDiffering());
    }

    public function testNoRulesAtAllNeverDiffer(): void
    {
        $this->assertSame([], $this->getDiffering());
    }

    public function testExemptRuleIsAValue(): void
    {
        // Engineers are Exempt: 20 matches, 15 and 18 differ
        $this->addRule(1, null, 'ONLY', [1]);
        $this->assertEqualsCanonicalizing([15, 18], $this->getDiffering());
    }

    public function testEveryoneElseDefaultPolicyDecidesWhenNoRuleMatches(): void
    {
        $this->getEntityManager()->getConnection()->insert('hs_hr_config', [
            'name' => 'wfo.default_policy',
            'value' => 'exempt',
        ]);
        // Everyone is Exempt by default: those with a policy differ, 20 and 22 do not
        $differing = $this->getDiffering();
        $this->assertContains(15, $differing);
        $this->assertNotContains(20, $differing);
        $this->assertNotContains(22, $differing);
        $this->getEntityManager()->getConnection()->delete('hs_hr_config', ['name' => 'wfo.default_policy']);
    }

    /**
     * What the assignment rules give each listed employee: a rule's policy (with its number), the "Everyone else"
     * default (rule null), or null when nothing decides
     */
    public function testRulesGiveColumn(): void
    {
        $this->addRule(1, 1, 'ONLY', [1]);
        [$data] = $this->getAll(['limit' => 0]);
        $byEmp = array_column($data, 'rulesGive', 'empNumber');
        $this->assertSame(['policyName' => 'Standard', 'exempt' => false, 'rule' => 1], $byEmp[15]);
        $this->assertNull($byEmp[23]);

        $this->getEntityManager()->getConnection()->insert('hs_hr_config', [
            'name' => 'wfo.default_policy',
            'value' => 'exempt',
        ]);
        [$data] = $this->getAll(['limit' => 0]);
        $byEmp = array_column($data, 'rulesGive', 'empNumber');
        $this->assertSame(['policyName' => null, 'exempt' => true, 'rule' => null], $byEmp[23]);
        $this->assertSame(1, $byEmp[15]['rule']);
        $this->getEntityManager()->getConnection()->delete('hs_hr_config', ['name' => 'wfo.default_policy']);
    }
}
