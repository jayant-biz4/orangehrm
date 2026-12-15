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

namespace OrangeHRM\Tests\EsslDevice\Command;

use OrangeHRM\EsslDevice\Command\EsslDeviceClientsCommand;
use OrangeHRM\Tests\Util\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group Command
 */
class EsslDeviceClientsCommandTest extends KernelTestCase
{
    private array $ids = [];

    protected function setUp(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_oauth2_client WHERE client_id LIKE 'essl-sync-%'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'");
        foreach (['essl-sync-pune', 'essl-sync-mumbai'] as $clientId) {
            $connection->insert('ohrm_oauth2_client', [
                'name' => $clientId, 'client_id' => $clientId, 'client_secret' => 'x', 'redirect_uri' => '',
                'is_confidential' => 1, 'enabled' => 1,
            ]);
            $this->ids[$clientId] = (int)$connection->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_oauth2_client WHERE client_id LIKE 'essl-sync-%'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'");
    }

    private function runCommand(array $input): CommandTester
    {
        $tester = new CommandTester(new EsslDeviceClientsCommand());
        $tester->execute($input);
        return $tester;
    }

    private function getSetting(): ?string
    {
        $value = $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'essl_device.oauth_client_ids'"
        );
        return $value === false ? null : $value;
    }

    public function testAddCreatesTheSetting(): void
    {
        $tester = $this->runCommand(['--add' => 'essl-sync-pune']);

        $this->assertEquals(Command::SUCCESS, $tester->getStatusCode());
        $this->assertEquals(json_encode([$this->ids['essl-sync-pune']]), $this->getSetting());
        $this->assertStringContainsString('essl-sync-pune', $tester->getDisplay());
    }

    public function testAddTwiceKeepsOne(): void
    {
        $this->runCommand(['--add' => 'essl-sync-pune']);
        $this->runCommand(['--add' => 'essl-sync-mumbai']);
        $this->runCommand(['--add' => 'essl-sync-pune']);

        $this->assertEquals(json_encode([$this->ids['essl-sync-pune'], $this->ids['essl-sync-mumbai']]), $this->getSetting());
    }

    public function testRemove(): void
    {
        $this->runCommand(['--add' => 'essl-sync-pune']);
        $this->runCommand(['--add' => 'essl-sync-mumbai']);
        $this->runCommand(['--remove' => 'essl-sync-pune']);

        $this->assertEquals(json_encode([$this->ids['essl-sync-mumbai']]), $this->getSetting());
    }

    public function testList(): void
    {
        $this->runCommand(['--add' => 'essl-sync-mumbai']);
        $display = $this->runCommand(['--list' => true])->getDisplay();

        $this->assertStringContainsString('essl-sync-mumbai', $display);
        $this->assertStringNotContainsString('essl-sync-pune', $display);
    }

    public function testUnknownClientFails(): void
    {
        $tester = $this->runCommand(['--add' => 'nope']);

        $this->assertEquals(Command::FAILURE, $tester->getStatusCode());
        $this->assertNull($this->getSetting());
    }
}
