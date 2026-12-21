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

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\DriverManager;
use OrangeHRM\Attendance\Source\PunchOrigin;
use OrangeHRM\Config\Config;
use OrangeHRM\EsslDevice\Api\DeviceImportAPI;
use OrangeHRM\EsslDevice\Command\EsslDeviceCloseDaysCommand;
use OrangeHRM\EsslDevice\Service\DeviceImportService;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group Command
 */
class EsslDeviceCloseDaysCommandTest extends KernelTestCase
{
    private string $today;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmEsslDevicePlugin/test/fixtures/DeviceImportService.yaml'
        );
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name LIKE 'essl_device.%'");
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => 1, 'display_name' => 'eSSL Device']);
        $this->today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        // An early leaver today: punched in 09:40, last seen 16:10 (the times are in the past or not: only the dates matter)
        (new DeviceImportService())->import(
            [['empCode' => '1123', 'timestamp' => $this->today . 'T09:40:00'], ['empCode' => '1123', 'timestamp' => $this->today . 'T16:10:00']],
            new DateTimeZone('Asia/Kolkata'),
            '00:00',
            new PunchOrigin('essl', 77)
        );
        $this->getEntityManager()->clear();
    }

    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement('DELETE FROM ohrm_attendance_device_presence');
        $connection->executeStatement('DELETE FROM ohrm_attendance_record_source');
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name LIKE 'essl_device.%'");
    }

    private function runCommand(?EsslDeviceCloseDaysCommand $command = null): CommandTester
    {
        $tester = new CommandTester($command ?? new EsslDeviceCloseDaysCommand());
        $tester->execute([]);
        return $tester;
    }

    private function getPunchOut(): ?string
    {
        $value = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT punch_out_user_time FROM ohrm_attendance_record WHERE employee_id = 1 AND DATE(punch_in_user_time) = ?',
            [$this->today]
        );
        return $value === false ? null : $value;
    }

    public function testClosesTheOpenRecordsAndPrintsASummary(): void
    {
        $this->assertNull($this->getPunchOut());

        $tester = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame($this->today . ' 16:10:00', $this->getPunchOut());
        $this->assertStringContainsString('1 employee-days looked at, 1 records closed, 0 left open', $tester->getDisplay());
    }

    public function testSummaryIsLoggedAsAWarning(): void
    {
        $logger = new \OrangeHRM\Tests\Util\Mock\MockLogger();
        $command = new class ($logger) extends EsslDeviceCloseDaysCommand {
            private $logger;

            public function __construct($logger)
            {
                parent::__construct();
                $this->logger = $logger;
            }

            protected function getLogger(): \OrangeHRM\Framework\Logger\Logger
            {
                return $this->logger;
            }
        };

        $this->runCommand($command);

        $this->assertTrue($logger->getTestHandler()->hasWarningThatContains('1 records closed'));
    }

    public function testReleasesTheImportLock(): void
    {
        $this->runCommand();

        $this->assertEquals(1, $this->getEntityManager()->getConnection()->fetchOne('SELECT IS_FREE_LOCK(?)', [DeviceImportAPI::LOCK_NAME]));
    }

    public function testTakesTheImportLock(): void
    {
        $other = DriverManager::getConnection($this->getEntityManager()->getConnection()->getParams());
        $this->assertEquals(1, $other->fetchOne('SELECT GET_LOCK(?, 0)', [DeviceImportAPI::LOCK_NAME]));
        try {
            $command = new class () extends EsslDeviceCloseDaysCommand {
                protected function getLockTimeoutSeconds(): int
                {
                    return 0;
                }
            };
            $tester = $this->runCommand($command);

            $this->assertSame(Command::FAILURE, $tester->getStatusCode());
            $this->assertNull($this->getPunchOut());
        } finally {
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [DeviceImportAPI::LOCK_NAME]);
            $other->close();
        }
    }

    public function testDoesNothingWhileTheModuleIsOff(): void
    {
        $this->getEntityManager()->getConnection()->update('ohrm_module', ['status' => 0], ['name' => 'essl_device']);

        $tester = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertNull($this->getPunchOut());
    }

    public function testHasItsOwnName(): void
    {
        $this->assertSame('orangehrm:essl-device:close-days', (new EsslDeviceCloseDaysCommand())->getCommandName());
    }
}
