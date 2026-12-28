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

namespace OrangeHRM\Tests\Wfo\Menu;

use DateTime;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Authorization\Manager\UserRoleManagerFactory;
use OrangeHRM\Core\Dto\AttributeBag;
use OrangeHRM\Core\Helper\ModuleScreenHelper;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Core\Service\MenuService;
use OrangeHRM\Entity\I18NLangString;
use OrangeHRM\Entity\I18NLanguage;
use OrangeHRM\Entity\I18NTranslation;
use OrangeHRM\Entity\WfoAssignment;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\RequestStack;
use OrangeHRM\Framework\Services;
use OrangeHRM\I18N\Service\I18NHelper;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Wfo
 * @group Menu
 *
 * Needs the menu fixtures: users 1 (Admin), 2 (ESS, made WfoHr by a USER rule here) and 3 (plain ESS, employee 2).
 * ESS users see the WFO side panel item only with a policy (WfoVisibilityService)
 */
class WfoMenuTest extends KernelTestCase
{
    private const ADMIN = 1;
    private const HR = 2;
    private const ESS = 3;

    public static function setUpBeforeClass(): void
    {
        TestDataService::populate(Config::get(Config::TEST_DIR) . '/phpunit/fixtures/MenuItem.yaml', true);
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmCorePlugin/test/fixtures/MenuService.yaml',
            true
        );
        TestDataService::truncateSpecificTables([I18NTranslation::class, I18NLangString::class, I18NLanguage::class]);
    }

    protected function setUp(): void
    {
        Config::set(Config::I18N_ENABLED, false);
        TestDataService::truncateSpecificTables([WfoRoleRule::class]);
        $this->getEntityManager()->getConnection()->insert('ohrm_wfo_role_rule', [
            'role' => WfoRoleRule::ROLE_HR,
            'rule_type' => WfoRoleRule::RULE_TYPE_USER,
            'ref_id' => self::HR,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->setModuleStatus(true);
    }

    protected function tearDown(): void
    {
        $this->setModuleStatus(false);
        TestDataService::truncateSpecificTables([WfoRoleRule::class, WfoAssignment::class]);
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_wfo_policy WHERE id = 1');
        Config::set(Config::I18N_ENABLED, true);
        // Drops the mock auth user from the container
        parent::tearDown();
    }

    private function setModuleStatus(bool $enabled): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE ohrm_module SET status = ? WHERE name = ?',
            [(int)$enabled, 'wfo']
        );
        $this->getEntityManager()->clear();
    }

    /**
     * @return array{0: array[], 1: array[]} side panel and top menu items
     */
    private function getMenuItems(int $userId, string $path): array
    {
        ModuleScreenHelper::resetCurrentModuleAndScreen();
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('http://example.com' . $path));

        $attributeBag = new AttributeBag();
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'setAttribute', 'getAttribute', 'hasAttribute'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn($userId);
        $authUser->method('setAttribute')->willReturnCallback(
            function (string $name, $value) use ($attributeBag) {
                $attributeBag->set($name, $value);
            }
        );
        $authUser->method('getAttribute')->willReturnCallback(
            fn (string $name, $default = null) => $attributeBag->get($name, $default)
        );
        $authUser->method('hasAttribute')->willReturnCallback(
            fn (string $name) => $attributeBag->has($name)
        );

        $dateTimeHelper = $this->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $dateTimeHelper->method('getNow')->willReturnCallback(fn () => new DateTime());

        $this->createKernelWithMockServices([
            Services::DATETIME_HELPER_SERVICE => $dateTimeHelper,
            Services::REQUEST_STACK => $requestStack,
            Services::AUTH_USER => $authUser,
            Services::CONFIG_SERVICE => new ConfigService(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::I18N_HELPER => new I18NHelper(),
        ]);
        $this->getContainer()->register(Services::USER_ROLE_MANAGER)
            ->setFactory([UserRoleManagerFactory::class, 'getNewUserRoleManager']);

        return (new MenuService())->getMenuItems('');
    }

    /**
     * @param array[] $items
     * @return string[]
     */
    private function names(array $items): array
    {
        return array_column($items, 'name');
    }

    /**
     * @param array[] $topMenuItems
     * @return array|null the top menu item with the title
     */
    private function find(array $topMenuItems, string $title): ?array
    {
        foreach ($topMenuItems as $item) {
            if ($item['name'] === $title) {
                return $item;
            }
        }
        return null;
    }

    public function testAdminSeesPoliciesAndSettingsUnderAdminConfiguration(): void
    {
        [$sidePanel, $top] = $this->getMenuItems(self::ADMIN, '/wfo/viewWfoPolicies');

        $configuration = $this->find($top, 'Configuration');
        $this->assertNotNull($configuration);
        $children = $configuration['children'];
        $this->assertContains('WFO Policies', $this->names($children));
        $this->assertContains('WFO Settings', $this->names($children));
        $this->assertSame('/wfo/viewWfoPolicies', $this->find($children, 'WFO Policies')['url']);
        $this->assertSame('/wfo/viewWfoSettings', $this->find($children, 'WFO Settings')['url']);

        // The pages highlight under Admin > Configuration, not under WFO
        $this->assertTrue($configuration['active']);
        $this->assertTrue($this->find($children, 'WFO Policies')['active']);
        $this->assertArrayNotHasKey('active', $this->find($children, 'WFO Settings'));
        $activeSidePanel = array_values(array_filter($sidePanel, fn (array $item) => !empty($item['active'])));
        $this->assertSame(['Admin'], $this->names($activeSidePanel));
    }

    public function testSettingsPageHighlightsSettingsUnderAdminConfiguration(): void
    {
        [, $top] = $this->getMenuItems(self::ADMIN, '/wfo/viewWfoSettings');
        $children = $this->find($top, 'Configuration')['children'];
        $this->assertTrue($this->find($children, 'WFO Settings')['active']);
        $this->assertArrayNotHasKey('active', $this->find($children, 'WFO Policies'));
    }

    public function testWfoHrSeesTheFullWfoMenu(): void
    {
        [$sidePanel, $top] = $this->getMenuItems(self::HR, '/wfo/viewSchedules');

        $this->assertContains('WFO', $this->names($sidePanel));
        $this->assertTrue($this->find($sidePanel, 'WFO')['active']);
        $this->assertSame(
            [
                'My WFO',
                'WFO Exceptions',
                'Requests',
                'Daily Report',
                'Compliance Report',
                'Employee Policies',
                'Bulk Assignments',
                'Schedules',
                'Needs Setup',
                'HR Team',
            ],
            $this->names($top)
        );
        $this->assertTrue($this->find($top, 'Schedules')['active']);
        $this->assertArrayNotHasKey('active', $this->find($top, 'Employee Policies'));
        $this->assertSame('/wfo/viewHrTeam', $this->find($top, 'HR Team')['url']);
    }

    public function testPolicyAssignmentsPageHighlightsItsMenuItem(): void
    {
        [, $top] = $this->getMenuItems(self::HR, '/wfo/viewPolicyAssignments');
        $this->assertTrue($this->find($top, 'Employee Policies')['active']);
        $this->assertSame('/wfo/viewPolicyAssignments', $this->find($top, 'Employee Policies')['url']);
    }

    private function givePolicy(int $empNumber, ?int $policyId = 1, string $from = '2020-01-06'): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_wfo_policy (id, name, is_active, created_at) VALUES (1, 'Standard', 1, '2026-12-01 00:00:00')"
        );
        // An employee sees WFO once their policy has started: it needs a version in force
        $connection->executeStatement(
            "INSERT IGNORE INTO ohrm_wfo_policy_version (id, policy_id, effective_from, period, schedule_type, required_days, created_at)
             VALUES (1, 1, '2020-01-06', 'W', 'FIXED', 2, '2026-12-01 00:00:00')"
        );
        $connection->insert('ohrm_wfo_assignment', [
            'emp_number' => $empNumber,
            'policy_id' => $policyId,
            'effective_from' => $from,
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $this->getEntityManager()->clear();
    }

    public function testEssUserWithAPolicySeesOnlyMyWfoAndWfoExceptions(): void
    {
        $this->givePolicy(2);

        [$sidePanel, $top] = $this->getMenuItems(self::ESS, '/wfo/viewMyWfo');

        $this->assertContains('WFO', $this->names($sidePanel));
        $this->assertSame(['My WFO', 'WFO Exceptions'], $this->names($top));
        $this->assertTrue($this->find($top, 'My WFO')['active']);
    }

    public function testEssUserWithoutAPolicyHasNoWfoItem(): void
    {
        [$sidePanel] = $this->getMenuItems(self::ESS, '/admin/viewSystemUsers');

        $this->assertNotContains('WFO', $this->names($sidePanel));
    }

    public function testExemptOnlyEssUserHasNoWfoItem(): void
    {
        $this->givePolicy(2, null);

        [$sidePanel] = $this->getMenuItems(self::ESS, '/admin/viewSystemUsers');

        $this->assertNotContains('WFO', $this->names($sidePanel));
    }

    public function testAdminAndHrKeepTheWfoItem(): void
    {
        [$adminPanel] = $this->getMenuItems(self::ADMIN, '/admin/viewSystemUsers');
        [$hrPanel] = $this->getMenuItems(self::HR, '/admin/viewSystemUsers');

        $this->assertContains('WFO', $this->names($adminPanel));
        $this->assertContains('WFO', $this->names($hrPanel));
    }

    /**
     * @dataProvider userProvider
     */
    public function testNoWfoItemsWhileModuleIsDisabled(int $userId): void
    {
        $this->setModuleStatus(false);

        [$sidePanel, $top] = $this->getMenuItems($userId, '/admin/viewSystemUsers');

        $this->assertNotContains('WFO', $this->names($sidePanel));
        $labels = $this->names($top);
        foreach ($top as $item) {
            $labels = array_merge($labels, $this->names($item['children'] ?? []));
        }
        $titles = [
            'My WFO',
            'WFO Exceptions',
            'Requests',
            'Compliance Report',
            'Employee Policies',
            'Bulk Assignments',
            'Schedules',
            'Needs Setup',
            'HR Team',
            'WFO Policies',
            'WFO Settings',
        ];
        foreach ($titles as $title) {
            $this->assertNotContains($title, $labels);
        }
    }

    public function userProvider(): array
    {
        return [
            'admin' => [self::ADMIN],
            'wfo hr' => [self::HR],
            'ess' => [self::ESS],
        ];
    }
}
