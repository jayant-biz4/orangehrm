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

namespace OrangeHRM\Tests\Wfo\Authorization;

use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Authorization\Dto\ResourcePermission;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Helper\ClassHelper;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoClientPosting;
use OrangeHRM\Entity\WfoPolicy;
use OrangeHRM\Entity\WfoPolicyVersion;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Service\ProjectService;
use OrangeHRM\Wfo\Api\WfoAssignmentAPI;
use OrangeHRM\Wfo\Api\WfoAssignmentRuleAPI;
use OrangeHRM\Wfo\Api\WfoAssignmentRuleApplyAPI;
use OrangeHRM\Wfo\Api\WfoBulkAssignmentAPI;
use OrangeHRM\Wfo\Api\WfoDailyReportAPI;
use OrangeHRM\Wfo\Api\WfoDefaultPolicyAPI;
use OrangeHRM\Wfo\Api\WfoNeedsSetupAPI;
use OrangeHRM\Wfo\Api\WfoScheduleUploadAPI;
use OrangeHRM\Wfo\Api\WfoClientPostingAPI;
use OrangeHRM\Wfo\Api\WfoEmployeeLookupAPI;
use OrangeHRM\Wfo\Api\WfoExceptionAPI;
use OrangeHRM\Wfo\Api\WfoExceptionAttachmentAPI;
use OrangeHRM\Wfo\Api\WfoHometownAttachmentAPI;
use OrangeHRM\Wfo\Api\WfoHometownPreviewAPI;
use OrangeHRM\Wfo\Api\WfoHometownRequestAPI;
use OrangeHRM\Wfo\Api\WfoLookupAPI;
use OrangeHRM\Wfo\Api\WfoMyExceptionAPI;
use OrangeHRM\Wfo\Api\WfoMyExceptionAttachmentAPI;
use OrangeHRM\Wfo\Api\WfoMyHometownAttachmentAPI;
use OrangeHRM\Wfo\Api\WfoMyHometownPreviewAPI;
use OrangeHRM\Wfo\Api\WfoMyHometownRequestAPI;
use OrangeHRM\Wfo\Api\WfoPolicyAPI;
use OrangeHRM\Wfo\Api\WfoRoleRuleAPI;
use OrangeHRM\Wfo\Api\WfoScheduleAPI;
use OrangeHRM\Wfo\Api\WfoClientPostingUploadAPI;
use OrangeHRM\Wfo\Api\WfoScheduleBulkAPI;
use OrangeHRM\Wfo\Api\WfoScheduleEmployeeAPI;
use OrangeHRM\Wfo\Api\WfoScheduleTodayAPI;

/**
 * Review Focus 1: API access comes from the seeded data groups (installer/Migration/Fork/Wfo/permission/api.yaml),
 * so an OrangeHRM Admin who isn't WFO HR can't set up employees.
 * Users (WfoEmployeeSetup.yaml): 1 WFO HR, 5 Admin not in HR, 7 plain ESS.
 *
 * @group Wfo
 * @group Authorization
 */
class WfoApiPermissionTest extends KernelTestCase
{
    protected function setUp(): void
    {
        // a fresh container: SchemaUpdate clears the menu cache of an auth user left by an earlier test
        $this->createKernel();
        // first, so the core fixtures below replace its roles with the ones the data groups refer to
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoEmployeeSetup.yaml',
            true
        );
        $fixtures = Config::get(Config::TEST_DIR) . '/phpunit/fixtures/';
        TestDataService::populate($fixtures . 'MenuItem.yaml', true);
        TestDataService::populate($fixtures . 'DataGroupPermission.yaml', true);
        $connection = $this->getEntityManager()->getConnection();
        // left over from an earlier run whose data groups were just truncated
        $connection->executeStatement(
            "DELETE FROM ohrm_api_permission WHERE api_name LIKE 'OrangeHRM\\\\\\\\Wfo\\\\\\\\%'"
        );
        (new SchemaUpdate($connection))->apply();
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            WfoClientPosting::class,
            WfoAssignment::class,
            WfoPolicyVersion::class,
            WfoPolicy::class,
            WfoRoleRule::class,
            User::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitle::class,
        ]);
        parent::tearDown();
    }

    private function getPermissions(int $userId, string $apiClass): ResourcePermission
    {
        $this->createKernelWithMockServices([
            Services::CLASS_HELPER => new ClassHelper(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::PROJECT_SERVICE => new ProjectService(),
        ]);
        $manager = new BasicUserRoleManager();
        $manager->setUser($this->getEntityManager()->find(User::class, $userId));
        return $manager->getApiPermissions($apiClass);
    }

    public function testAdminWithoutWfoHrCannotCreateAssignments(): void
    {
        $permissions = $this->getPermissions(5, WfoAssignmentAPI::class);
        $this->assertFalse($permissions->canCreate());
        $this->assertFalse($permissions->canRead());
    }

    public function testAdminWithoutWfoHrCannotChangeSchedulesOrPostings(): void
    {
        $this->assertFalse($this->getPermissions(5, WfoScheduleAPI::class)->canCreate());
        $this->assertFalse($this->getPermissions(5, WfoClientPostingAPI::class)->canCreate());
        $this->assertFalse($this->getPermissions(5, WfoClientPostingAPI::class)->canUpdate());
        $this->assertFalse($this->getPermissions(5, WfoClientPostingAPI::class)->canDelete());
    }

    public function testHrCanCreateAssignments(): void
    {
        $permissions = $this->getPermissions(1, WfoAssignmentAPI::class);
        $this->assertTrue($permissions->canCreate());
        $this->assertTrue($permissions->canRead());
        $this->assertTrue($this->getPermissions(1, WfoScheduleAPI::class)->canCreate());
        $this->assertTrue($this->getPermissions(1, WfoClientPostingAPI::class)->canUpdate());
    }

    public function testPlainEssCannotRead(): void
    {
        $this->assertFalse($this->getPermissions(7, WfoAssignmentAPI::class)->canRead());
        $this->assertFalse($this->getPermissions(7, WfoScheduleAPI::class)->canRead());
        $this->assertFalse($this->getPermissions(7, WfoClientPostingAPI::class)->canRead());
        // carried over from the Task 7 review
        $this->assertFalse($this->getPermissions(7, WfoRoleRuleAPI::class)->canRead());
    }

    public function testHrReadsLookupsEmployeesAndPoliciesButCannotChangePolicies(): void
    {
        $this->assertTrue($this->getPermissions(1, WfoLookupAPI::class)->canRead());
        $this->assertTrue($this->getPermissions(1, WfoEmployeeLookupAPI::class)->canRead());
        $policies = $this->getPermissions(1, WfoPolicyAPI::class);
        $this->assertTrue($policies->canRead());
        $this->assertFalse($policies->canCreate());
        $this->assertFalse($policies->canUpdate());
        $this->assertFalse($policies->canDelete());
        $this->assertFalse($this->getPermissions(1, WfoLookupAPI::class)->canCreate());
    }

    public function testAdminReadsLookupsAndEmployeesAndManagesPolicies(): void
    {
        $this->assertTrue($this->getPermissions(5, WfoLookupAPI::class)->canRead());
        $this->assertTrue($this->getPermissions(5, WfoEmployeeLookupAPI::class)->canRead());
        $this->assertTrue($this->getPermissions(5, WfoPolicyAPI::class)->canCreate());
    }

    public function testPlainEssCannotReadLookupsEmployeesOrPolicies(): void
    {
        $this->assertFalse($this->getPermissions(7, WfoLookupAPI::class)->canRead());
        $this->assertFalse($this->getPermissions(7, WfoEmployeeLookupAPI::class)->canRead());
        $this->assertFalse($this->getPermissions(7, WfoPolicyAPI::class)->canRead());
    }

    /**
     * @return bool[] read, create, update, delete
     */
    private function getCrud(int $userId, string $apiClass): array
    {
        $permissions = $this->getPermissions($userId, $apiClass);
        return [$permissions->canRead(), $permissions->canCreate(), $permissions->canUpdate(), $permissions->canDelete()];
    }

    private function makePlanner(int $userId): void
    {
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => 'PLANNER', 'rule_type' => 'USER', 'ref_id' => $userId, 'created_at' => '2026-12-28 00:00:00',
        ]);
    }

    public function testPlannerGrants(): void
    {
        $this->makePlanner(7);
        $expected = [
            WfoAssignmentRuleAPI::class => [true, true, true, true],
            WfoDefaultPolicyAPI::class => [true, false, true, false],
            WfoAssignmentRuleApplyAPI::class => [true, true, false, false],
            WfoBulkAssignmentAPI::class => [true, false, false, false],
            WfoScheduleUploadAPI::class => [true, true, true, false],
            WfoScheduleAPI::class => [true, false, false, false],
            WfoScheduleEmployeeAPI::class => [true, false, false, false],
            WfoScheduleTodayAPI::class => [true, false, false, false],
            WfoLookupAPI::class => [true, false, false, false],
            WfoEmployeeLookupAPI::class => [true, false, false, false],
            WfoPolicyAPI::class => [true, false, false, false],
            // HR's alone
            WfoScheduleBulkAPI::class => [false, false, false, false],
            WfoAssignmentAPI::class => [false, false, false, false],
            WfoClientPostingAPI::class => [false, false, false, false],
            WfoExceptionAPI::class => [false, false, false, false],
            WfoNeedsSetupAPI::class => [false, false, false, false],
            WfoDailyReportAPI::class => [false, false, false, false],
            WfoRoleRuleAPI::class => [false, false, false, false],
        ];
        foreach ($expected as $apiClass => $crud) {
            $this->assertSame($crud, $this->getCrud(7, $apiClass), $apiClass);
        }
    }

    public function testAdminCannotWriteAssignmentRules(): void
    {
        $this->assertSame([false, false, false, false], $this->getCrud(5, WfoAssignmentRuleAPI::class));
    }

    public function testAdminCannotUpdateDefaultPolicy(): void
    {
        // WFO Policies (Admin) still reads it to mark the default policy
        $this->assertSame([true, false, false, false], $this->getCrud(5, WfoDefaultPolicyAPI::class));
    }

    public function testExceptionDataGroups(): void
    {
        // the Admin (user 5) is also a WFO viewer
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_VIEWER,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => 5,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        // WfoHr decides and raises; the viewer only reads
        $this->assertSame([true, true, true, false], $this->getCrud(1, WfoExceptionAPI::class));
        $this->assertSame([true, true, false, true], $this->getCrud(1, WfoExceptionAttachmentAPI::class));
        $this->assertSame([true, false, false, false], $this->getCrud(5, WfoExceptionAPI::class));
        $this->assertSame([true, false, false, false], $this->getCrud(5, WfoExceptionAttachmentAPI::class));
        // a plain ESS user has only the /my endpoints
        $this->assertSame([false, false, false, false], $this->getCrud(7, WfoExceptionAPI::class));
        $this->assertSame([false, false, false, false], $this->getCrud(7, WfoExceptionAttachmentAPI::class));
        $this->assertSame([true, true, true, false], $this->getCrud(7, WfoMyExceptionAPI::class));
        $this->assertSame([true, true, false, true], $this->getCrud(7, WfoMyExceptionAttachmentAPI::class));
    }

    public function testSetScheduleEndpointsAreForWfoHrOnly(): void
    {
        // the Admin (user 5) is also a WFO viewer, who may read schedules but not use the Set schedule tab
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_VIEWER,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => 5,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->assertSame([true, false, false, false], $this->getCrud(1, WfoScheduleEmployeeAPI::class));
        $this->assertSame([false, true, false, false], $this->getCrud(1, WfoScheduleBulkAPI::class));
        $this->assertTrue($this->getPermissions(5, WfoScheduleAPI::class)->canRead());
        $none = [false, false, false, false];
        $this->assertSame($none, $this->getCrud(5, WfoScheduleEmployeeAPI::class));
        $this->assertSame($none, $this->getCrud(5, WfoScheduleBulkAPI::class));
        $this->assertSame($none, $this->getCrud(7, WfoScheduleEmployeeAPI::class));
        $this->assertSame($none, $this->getCrud(7, WfoScheduleBulkAPI::class));
    }

    public function testTodaysScheduleIsForWfoHrAndPlanner(): void
    {
        // the Admin (user 5) is a WFO viewer; 7 is a planner
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_VIEWER,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => 5,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->makePlanner(7);
        $readOnly = [true, false, false, false];
        $this->assertSame($readOnly, $this->getCrud(1, WfoScheduleTodayAPI::class));
        $this->assertSame($readOnly, $this->getCrud(7, WfoScheduleTodayAPI::class));
        $this->assertSame([false, false, false, false], $this->getCrud(5, WfoScheduleTodayAPI::class));
    }

    public function testClientPostingUploadsAreForWfoHrOnly(): void
    {
        $this->assertSame([false, true, true, false], $this->getCrud(1, WfoClientPostingUploadAPI::class));
        $none = [false, false, false, false];
        // Admin (5) and a plain employee (7)
        $this->assertSame($none, $this->getCrud(5, WfoClientPostingUploadAPI::class));
        $this->assertSame($none, $this->getCrud(7, WfoClientPostingUploadAPI::class));
    }

    /**
     * Home-town requests: only WfoHr records and decides (PUT) and previews; the viewer reads (a PUT from them is
     * refused with 403 by the data group); a plain ESS user has the /my endpoints and their own preview
     */
    public function testViewerCannotDecide(): void
    {
        // the Admin (user 5) is also a WFO viewer
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_VIEWER,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => 5,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $none = [false, false, false, false];
        $this->assertSame([true, true, true, false], $this->getCrud(1, WfoHometownRequestAPI::class));
        $this->assertSame([true, true, false, true], $this->getCrud(1, WfoHometownAttachmentAPI::class));
        $this->assertSame([true, false, false, false], $this->getCrud(1, WfoHometownPreviewAPI::class));
        $this->assertSame([true, false, false, false], $this->getCrud(5, WfoHometownRequestAPI::class));
        $this->assertSame([true, false, false, false], $this->getCrud(5, WfoHometownAttachmentAPI::class));
        $this->assertSame($none, $this->getCrud(5, WfoHometownPreviewAPI::class));
        $this->assertSame($none, $this->getCrud(7, WfoHometownRequestAPI::class));
        $this->assertSame($none, $this->getCrud(7, WfoHometownAttachmentAPI::class));
        $this->assertSame($none, $this->getCrud(7, WfoHometownPreviewAPI::class));
        $this->assertSame([true, true, true, false], $this->getCrud(7, WfoMyHometownRequestAPI::class));
        $this->assertSame([true, true, false, true], $this->getCrud(7, WfoMyHometownAttachmentAPI::class));
        $this->assertSame([true, false, false, false], $this->getCrud(7, WfoMyHometownPreviewAPI::class));
    }
}
