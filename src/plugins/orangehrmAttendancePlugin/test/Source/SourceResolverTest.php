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

namespace OrangeHRM\Tests\Attendance\Source;

use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Attendance\Source\SourceResolver;
use OrangeHRM\Core\Dao\ConfigDao;
use OrangeHRM\OAuth\Service\OAuthService;
use OrangeHRM\Tests\Util\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 */
class SourceResolverTest extends TestCase
{
    private SourceResolver $resolver;

    protected function setUp(): void
    {
        $sourceService = new AttendanceSourceService();
        $sourceService->getRegistry()->register(
            new AttendanceSourceDefinition('essl', 'essl_device', '08:00', 'test.essl_client_ids')
        );
        (new ConfigDao())->setValue('test.essl_client_ids', '[41, 42]');
        $this->resolver = new SourceResolver($sourceService);
    }

    private function requestWithClient(?int $clientId): Request
    {
        $request = Request::create('/api/v2/attendance/records', 'POST');
        if ($clientId !== null) {
            $request->attributes->set(SourceResolver::CLIENT_ID_ATTRIBUTE, $clientId);
        }
        return $request;
    }

    public function testBrowserSessionIsWeb(): void
    {
        $origin = $this->resolver->resolve($this->requestWithClient(null));
        $this->assertEquals('web', $origin->getSourceKey());
        $this->assertNull($origin->getClientId());
    }

    public function testMobileClientIsApp(): void
    {
        // Other suites may empty ohrm_oauth2_client
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->fetchOne("SELECT id FROM ohrm_oauth2_client WHERE client_id = 'orangehrm_mobile_app'") === false) {
            $connection->insert('ohrm_oauth2_client', [
                'name' => 'OrangeHRM Mobile App', 'client_id' => 'orangehrm_mobile_app', 'client_secret' => null,
                'redirect_uri' => 'com.orangehrm.opensource://oauthredirect', 'is_confidential' => 0, 'enabled' => 0,
            ]);
        }
        $mobileClientId = (new OAuthService())->getMobileClientId();
        $this->assertNotNull($mobileClientId);
        $origin = $this->resolver->resolve($this->requestWithClient($mobileClientId));
        $this->assertEquals('app', $origin->getSourceKey());
        $this->assertEquals($mobileClientId, $origin->getClientId());
    }

    public function testClaimedClientIsItsSource(): void
    {
        $origin = $this->resolver->resolve($this->requestWithClient(42));
        $this->assertEquals('essl', $origin->getSourceKey());
        $this->assertEquals(42, $origin->getClientId());
    }

    public function testOtherClientIsApi(): void
    {
        $origin = $this->resolver->resolve($this->requestWithClient(99));
        $this->assertEquals('api', $origin->getSourceKey());
        $this->assertEquals(99, $origin->getClientId());
    }

    public function testInvalidConfigIsIgnored(): void
    {
        (new ConfigDao())->setValue('test.essl_client_ids', 'not json');
        $this->assertEquals('api', $this->resolver->resolve($this->requestWithClient(42))->getSourceKey());
    }
}
