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

namespace OrangeHRM\Tests\EsslDevice\Api;

use DateTime;
use DateTimeZone;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Api\EsslDeviceSettingsAPI;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;
use OrangeHRM\Tests\Util\EndpointTestCase;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group APIv2
 */
class EsslDeviceSettingsAPITest extends EndpointTestCase
{
    use EntityManagerHelperTrait;

    protected function setUp(): void
    {
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            "DELETE FROM hs_hr_config WHERE name IN ('essl_device.day_start', 'essl_device.punch_out_from', 'essl_device.last_import_at', 'essl_device.oauth_client_ids')"
        );
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
    }

    private function getApi(array $body = []): EsslDeviceSettingsAPI
    {
        return new EsslDeviceSettingsAPI($this->getRequest([], $body));
    }

    public function testGetOneReturnsTheDefaults(): void
    {
        $this->getEntityManager()->getConnection()
            ->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);

        $data = $this->getApi()->getOne()->normalize();

        $this->assertSame('00:00', $data['dayStart']);
        $this->assertSame('18:00', $data['punchOutFrom']);
        $this->assertSame([], $data['clients']);
        $this->assertNull($data['lastImportAt']);
        $this->assertTrue($data['moduleEnabled']);
        $this->assertTrue($data['syncStale'] === true || $data['syncStale'] === false);
    }

    public function testGetOneShowsTheLastImportInUtc(): void
    {
        (new EsslDeviceSettingsService())->recordImport(new DateTime('2026-12-21 10:15:30', new DateTimeZone('UTC')));

        $this->assertSame('2026-12-21T10:15:30Z', $this->getApi()->getOne()->normalize()['lastImportAt']);
    }

    public function testModuleOffOrAbsent(): void
    {
        $this->assertFalse($this->getApi()->getOne()->normalize()['moduleEnabled']);
        $this->getEntityManager()->getConnection()
            ->insert('ohrm_module', ['name' => 'essl_device', 'status' => 0, 'display_name' => 'eSSL Device']);
        $this->assertFalse($this->getApi()->getOne()->normalize()['moduleEnabled']);
    }

    public function testUpdateSavesAndReturnsTheSettings(): void
    {
        $data = $this->getApi(['dayStart' => '05:30', 'punchOutFrom' => '17:00'])->update()->normalize();

        $this->assertSame('05:30', $data['dayStart']);
        $this->assertSame('17:00', $data['punchOutFrom']);
        $this->assertSame('17:00', (new EsslDeviceSettingsService())->getPunchOutFrom());
    }

    public function testUpdateValidation(): void
    {
        $rules = $this->getApi()->getValidationRuleForUpdate();
        $valid = ['dayStart' => '00:00', 'punchOutFrom' => '18:00'];
        $this->assertTrue($this->validate($valid, $rules));

        foreach (['8:00', '24:00', '18:00:00', '', 'noon', '1800'] as $bad) {
            foreach (['dayStart', 'punchOutFrom'] as $field) {
                $this->assertInvalidParamException(
                    fn () => $this->validate([$field => $bad] + $valid, $rules),
                    [$field]
                );
            }
        }
        $this->assertInvalidParamException(
            fn () => $this->validate(['dayStart' => '00:00'], $rules),
            ['punchOutFrom']
        );
    }
}
