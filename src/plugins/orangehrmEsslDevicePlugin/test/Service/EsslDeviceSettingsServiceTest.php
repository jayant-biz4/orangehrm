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

namespace OrangeHRM\Tests\EsslDevice\Service;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * Fork patch (eSSL device)
 * @group EsslDevice
 * @group Service
 */
class EsslDeviceSettingsServiceTest extends KernelTestCase
{
    use EntityManagerHelperTrait;

    private const KEYS = [
        'essl_device.day_start',
        'essl_device.punch_out_from',
        'essl_device.last_import_at',
        'essl_device.oauth_client_ids',
    ];

    private EsslDeviceSettingsService $service;

    protected function setUp(): void
    {
        $this->service = new EsslDeviceSettingsService();
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        $this->getEntityManager()->getConnection()->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
    }

    private function clean(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM hs_hr_config WHERE name IN (?, ?, ?, ?)',
            self::KEYS
        );
    }

    private function setModule(?bool $on): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_module WHERE name = 'essl_device'");
        if ($on !== null) {
            $connection->insert('ohrm_module', ['name' => 'essl_device', 'status' => (int)$on, 'display_name' => 'eSSL Device']);
        }
    }

    public function testDefaultsWhenNothingIsStored(): void
    {
        $this->assertSame('00:00', $this->service->getDayStart());
        $this->assertSame('18:00', $this->service->getPunchOutFrom());
        $this->assertNull($this->service->getLastImportAt());
        $this->assertSame([], $this->service->getClientNames());
    }

    public function testSaveStoresBothTimes(): void
    {
        $this->service->save('06:30', '17:45');

        $this->assertSame('06:30', $this->service->getDayStart());
        $this->assertSame('17:45', $this->service->getPunchOutFrom());
        $this->service->save('00:00', '18:00');
        $this->assertSame('18:00', $this->service->getPunchOutFrom());
    }

    /**
     * @dataProvider invalidTimes
     */
    public function testSaveRejectsABadTime(string $dayStart, string $punchOutFrom): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->save($dayStart, $punchOutFrom);
    }

    public function invalidTimes(): array
    {
        return [['08:00', '08:00'], ['09:00', '08:59'], ['00:00', '00:00'], ['8:00', '18:00'], ['00:00', '24:00'], ['00:00', '18:00:00'], ['', '18:00'], ['00:00', '1800']];
    }

    public function testRecordImportStoresTheUtcTime(): void
    {
        $this->service->recordImport(new DateTime('2026-12-21 10:15:30', new DateTimeZone('UTC')));
        $this->service->recordImport(new DateTime('2026-12-21 11:20:00', new DateTimeZone('UTC')));

        $this->assertSame('2026-12-21 11:20:00', $this->service->getLastImportAt()->format('Y-m-d H:i:s'));
    }

    public function testClientNamesFollowTheConfiguredIds(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM ohrm_oauth2_client WHERE client_id IN ('essl-a', 'essl-b')");
        $connection->insert('ohrm_oauth2_client', ['client_id' => 'essl-b', 'name' => 'Pune office', 'client_secret' => 'x', 'redirect_uri' => '', 'is_confidential' => 1, 'enabled' => 1]);
        $connection->insert('ohrm_oauth2_client', ['client_id' => 'essl-a', 'name' => 'Mumbai office', 'client_secret' => 'x', 'redirect_uri' => '', 'is_confidential' => 1, 'enabled' => 1]);
        $ids = $connection->fetchFirstColumn("SELECT id FROM ohrm_oauth2_client WHERE client_id IN ('essl-a', 'essl-b') ORDER BY name DESC");
        $connection->insert('hs_hr_config', ['name' => 'essl_device.oauth_client_ids', 'value' => json_encode(array_map('intval', $ids))]);

        $this->assertSame(['Mumbai office', 'Pune office'], $this->service->getClientNames());
        $connection->executeStatement("DELETE FROM ohrm_oauth2_client WHERE client_id IN ('essl-a', 'essl-b')");
    }

    /**
     * @dataProvider staleCases
     */
    public function testSyncIsStale(?string $lastImportUtc, string $nowLocal, bool $moduleOn, bool $expected): void
    {
        $this->setModule($moduleOn);
        if ($lastImportUtc !== null) {
            $this->service->recordImport(new DateTime($lastImportUtc, new DateTimeZone('UTC')));
        }
        $now = new DateTime($nowLocal, new DateTimeZone('Asia/Kolkata'));

        $this->assertSame($expected, $this->service->isSyncStale($now));
    }

    public function staleCases(): array
    {
        return [
            'recent sync' => ['2026-12-21 05:00:00', '2026-12-21 10:30:00', true, false], // 10:30 IST = 05:00 UTC
            'one hour exactly' => ['2026-12-21 04:00:00', '2026-12-21 10:30:00', true, false],
            'over an hour' => ['2026-12-21 03:59:00', '2026-12-21 10:30:00', true, true],
            'before 08:15 is quiet' => ['2026-12-20 12:00:00', '2026-12-21 08:14:00', true, false],
            'from 08:15' => ['2026-12-20 12:00:00', '2026-12-21 08:15:00', true, true],
            'until 23:30' => ['2026-12-21 12:00:00', '2026-12-21 23:30:00', true, true],
            'after 23:30 is quiet' => ['2026-12-21 12:00:00', '2026-12-21 23:31:00', true, false],
            'never synced' => [null, '2026-12-21 10:30:00', true, true],
            'module off' => ['2026-12-20 12:00:00', '2026-12-21 10:30:00', false, false],
        ];
    }

    public function testSourceDefinitionDayStartFollowsTheSetting(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        SchemaUpdate::insertSource($connection, 'essl', 'essl_device', true);
        $this->assertSame('00:00', (new AttendanceSourceService())->getDayStart('essl'));

        $this->service->save('06:00', '18:00');

        $this->assertSame('06:00', (new AttendanceSourceService())->getDayStart('essl'));
    }
}
