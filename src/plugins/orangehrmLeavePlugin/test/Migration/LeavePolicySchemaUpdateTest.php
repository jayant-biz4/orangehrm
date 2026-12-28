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

namespace OrangeHRM\Tests\Leave\Migration;

use Doctrine\DBAL\Connection;
use OrangeHRM\Config\Config;
use OrangeHRM\Installer\Migration\Fork\LeavePolicy\SchemaUpdate;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (leave policy rules): the one-off move of marriage dates out of the licence field.
 *
 * @group Leave
 */
class LeavePolicySchemaUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmLeavePlugin/test/fixtures/LeavePolicySchemaUpdate.yml'
        );
        $this->getConnection()->executeStatement(
            'DELETE FROM hs_hr_config WHERE name = ?',
            [SchemaUpdate::ANNIVERSARY_COPIED_KEY]
        );
        $this->getConnection()->executeStatement('DROP TABLE IF EXISTS ' . SchemaUpdate::ANNIVERSARY_BACKUP_TABLE);
    }

    protected function tearDown(): void
    {
        $this->getConnection()->executeStatement('DROP TABLE IF EXISTS ' . SchemaUpdate::ANNIVERSARY_BACKUP_TABLE);
        parent::tearDown();
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /**
     * @return array<int, array{0: string|null, 1: string|null}> emp_number => [licence, anniversary]
     */
    private function getDates(): array
    {
        $dates = [];
        foreach ($this->getConnection()->fetchAllAssociative(
            'SELECT emp_number, emp_dri_lice_exp_date, emp_marriage_anniversary FROM hs_hr_employee ORDER BY emp_number'
        ) as $row) {
            $dates[(int)$row['emp_number']] = [$row['emp_dri_lice_exp_date'], $row['emp_marriage_anniversary']];
        }
        return $dates;
    }

    private function getBackupRows(): array
    {
        return $this->getConnection()->fetchAllNumeric(
            'SELECT emp_number, emp_dri_lice_exp_date, moved_on FROM ' . SchemaUpdate::ANNIVERSARY_BACKUP_TABLE
            . ' ORDER BY emp_number'
        );
    }

    public function testMovesOnlyMarriedWithLicenceDateAndNoAnniversary(): void
    {
        (new SchemaUpdate($this->getConnection()))->addMarriageAnniversary();

        $this->assertSame([
            1 => [null, '2010-05-01'],
            2 => ['2011-06-02', '2012-01-01'],
            3 => ['2013-03-03', null],
            4 => [null, null],
        ], $this->getDates());
        $this->assertSame(
            date('Y-m-d'),
            $this->getConnection()->fetchOne(
                'SELECT value FROM hs_hr_config WHERE name = ?',
                [SchemaUpdate::ANNIVERSARY_COPIED_KEY]
            )
        );
    }

    public function testMovedRowsAreBackedUp(): void
    {
        (new SchemaUpdate($this->getConnection()))->addMarriageAnniversary();

        $this->assertEquals([[1, '2010-05-01', date('Y-m-d')]], $this->getBackupRows());
    }

    public function testMarkerPreventsSecondMove(): void
    {
        (new SchemaUpdate($this->getConnection()))->addMarriageAnniversary();
        // After go-live: HR marries employee 3 and enters a real licence expiry for employee 4
        $this->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET emp_marital_status = 'Married' WHERE emp_number = 3"
        );
        $this->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET emp_dri_lice_exp_date = '2030-01-01' WHERE emp_number = 4"
        );

        (new SchemaUpdate($this->getConnection()))->addMarriageAnniversary();

        $this->assertSame([
            1 => [null, '2010-05-01'],
            2 => ['2011-06-02', '2012-01-01'],
            3 => ['2013-03-03', null],
            4 => ['2030-01-01', null],
        ], $this->getDates());
        $this->assertEquals([[1, '2010-05-01', date('Y-m-d')]], $this->getBackupRows());
    }

    public function testRerunWithBackupTableAlreadyThereIsSafe(): void
    {
        // A run that created the backup table and then failed before the move
        (new SchemaUpdate($this->getConnection()))->addMarriageAnniversary();
        $this->getConnection()->executeStatement(
            'DELETE FROM hs_hr_config WHERE name = ?',
            [SchemaUpdate::ANNIVERSARY_COPIED_KEY]
        );
        $this->getConnection()->executeStatement('DELETE FROM ' . SchemaUpdate::ANNIVERSARY_BACKUP_TABLE);
        $this->getConnection()->executeStatement(
            "UPDATE hs_hr_employee SET emp_dri_lice_exp_date = '2010-05-01', emp_marriage_anniversary = NULL
             WHERE emp_number = 1"
        );

        (new SchemaUpdate($this->getConnection()))->addMarriageAnniversary();

        $this->assertSame([null, '2010-05-01'], $this->getDates()[1]);
        $this->assertEquals([[1, '2010-05-01', date('Y-m-d')]], $this->getBackupRows());
    }

    public function testApplySeedsPicksDataGroupOnceForThreeRoles(): void
    {
        $name = SchemaUpdate::PICKS_API_DATA_GROUP;
        $this->getConnection()->executeStatement(
            'DELETE FROM ohrm_api_permission WHERE api_name = ?',
            ['OrangeHRM\\Leave\\Api\\OptionalHolidayPickAPI']
        );
        $this->getConnection()->executeStatement(
            'DELETE FROM ohrm_user_role_data_group
             WHERE data_group_id IN (SELECT id FROM ohrm_data_group WHERE name = ?)',
            [$name]
        );
        $this->getConnection()->executeStatement('DELETE FROM ohrm_data_group WHERE name = ?', [$name]);

        (new SchemaUpdate($this->getConnection()))->apply();
        (new SchemaUpdate($this->getConnection()))->apply();

        $this->assertSame(
            1,
            (int)$this->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_data_group WHERE name = ?', [$name])
        );
        $rows = $this->getConnection()->fetchAllAssociative(
            'SELECT role.name AS role, permission.can_read, permission.can_create, permission.can_update,
                    permission.can_delete
             FROM ohrm_user_role_data_group permission
             INNER JOIN ohrm_data_group dataGroup ON dataGroup.id = permission.data_group_id
             INNER JOIN ohrm_user_role role ON role.id = permission.user_role_id
             WHERE dataGroup.name = ? ORDER BY role.name',
            [$name]
        );
        $this->assertEquals(
            [
                ['role' => 'Admin', 'can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0],
                ['role' => 'ESS', 'can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0],
                ['role' => 'Supervisor', 'can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0],
            ],
            $rows
        );
    }
}
