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

namespace OrangeHRM\Tests\Admin\Api;

use OrangeHRM\Admin\Api\ModulesAPI;
use OrangeHRM\Core\Service\MenuService;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Service\OAuthService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (WFO)
 *
 * @group Admin
 * @group APIv2
 */
class ModulesAPIWfoTest extends EndpointIntegrationTestCase
{
    private const BASE_BODY = [
        'admin' => true,
        'pim' => true,
        'leave' => false,
        'time' => false,
        'recruitment' => false,
        'performance' => false,
        'maintenance' => false,
        'mobile' => false,
        'directory' => false,
    ];

    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([OAuthClient::class]);
    }

    public function testUpdateWithoutWfoKeepsEnabledStatus(): void
    {
        $this->assertSame(true, $this->updateModules(true, self::BASE_BODY)['wfo']);
        $this->assertSame(1, $this->getWfoStatusFromDb());
    }

    public function testUpdateWithoutWfoKeepsDisabledStatus(): void
    {
        $this->assertSame(false, $this->updateModules(false, self::BASE_BODY)['wfo']);
        $this->assertSame(0, $this->getWfoStatusFromDb());
    }

    public function testUpdateWfoTrueEnables(): void
    {
        $result = $this->updateModules(false, self::BASE_BODY + ['wfo' => true]);

        $this->assertSame(true, $result['wfo']);
        $this->assertSame(1, $this->getWfoStatusFromDb());
    }

    public function testUpdateWfoFalseDisables(): void
    {
        $result = $this->updateModules(true, self::BASE_BODY + ['wfo' => false]);

        $this->assertSame(false, $result['wfo']);
        $this->assertSame(0, $this->getWfoStatusFromDb());
    }

    private function updateModules(bool $wfoStatus, array $body): array
    {
        $this->populateFixtures('ModulesAPI.yaml');
        $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO ohrm_module (id, name, status, display_name) VALUES (11, 'wfo', ?, 'WFO')",
            [(int)$wfoStatus]
        );
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber', 'removeAttribute', 'getAttribute'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getAttribute')->willReturn([]);
        $this->createKernelWithMockServices([Services::AUTH_USER => $authUser]);
        $this->getContainer()->register(Services::MENU_SERVICE, MenuService::class);
        $this->getContainer()->register(Services::OAUTH_SERVICE, OAuthService::class);

        $api = new ModulesAPI($this->getRequest([], $body));
        return $api->update()->normalize();
    }

    private function getWfoStatusFromDb(): int
    {
        return (int)$this->getEntityManager()->getConnection()
            ->fetchOne("SELECT status FROM ohrm_module WHERE name = 'wfo'");
    }
}
