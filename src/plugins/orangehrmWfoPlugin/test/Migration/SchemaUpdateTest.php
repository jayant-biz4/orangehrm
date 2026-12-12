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

namespace OrangeHRM\Tests\Wfo\Migration;

use Doctrine\DBAL\Connection;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * @group Wfo
 * @group Migration
 */
class SchemaUpdateTest extends KernelTestCase
{
    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function apply(): void
    {
        (new SchemaUpdate($this->connection()))->apply();
    }

    private function countRows(string $sql, array $params = []): int
    {
        return (int)$this->connection()->fetchOne($sql, $params);
    }

    public function testApplyTwiceIsIdempotent(): void
    {
        $this->apply();
        $this->apply();

        $this->assertEquals(1, $this->countRows("SELECT COUNT(*) FROM ohrm_module WHERE name = 'wfo'"));
        $this->assertEquals(
            2,
            $this->countRows("SELECT COUNT(*) FROM ohrm_user_role WHERE name IN ('WfoHr', 'WfoViewer')")
        );
        $this->assertEquals(1, $this->countRows("SELECT COUNT(*) FROM ohrm_i18n_group WHERE name = 'wfo'"));
        $this->assertEquals(3, $this->countRows('SELECT COUNT(*) FROM ohrm_wfo_policy'));
    }

    public function testModuleStartsDisabled(): void
    {
        $this->apply();

        $this->assertEquals(0, $this->countRows("SELECT status FROM ohrm_module WHERE name = 'wfo'"));
    }

    public function testAdminConfigurationMenuItemsExist(): void
    {
        $this->apply();

        foreach (['WFO Policies', 'WFO Settings'] as $title) {
            $this->assertEquals(
                1,
                $this->countRows(
                    'SELECT COUNT(*) FROM ohrm_menu_item item'
                    . ' JOIN ohrm_menu_item configuration ON configuration.id = item.parent_id'
                    . ' JOIN ohrm_menu_item admin ON admin.id = configuration.parent_id'
                    . " WHERE item.menu_title = :title AND configuration.menu_title = 'Configuration'"
                    . " AND admin.menu_title = 'Admin' AND admin.level = 1",
                    ['title' => $title]
                ),
                $title
            );
        }
    }

    public function testUserForeignKeysSetNullOnDelete(): void
    {
        $this->apply();

        $foreignKeys = $this->connection()->createSchemaManager()->listTableForeignKeys('ohrm_wfo_policy');
        $createdBy = null;
        foreach ($foreignKeys as $foreignKey) {
            if ($foreignKey->getLocalColumns() === ['created_by']) {
                $createdBy = $foreignKey;
            }
        }
        $this->assertNotNull($createdBy, 'created_by has no foreign key');
        $this->assertEquals('ohrm_user', $createdBy->getForeignTableName());
        $this->assertEquals('SET NULL', $createdBy->getOption('onDelete'));
    }
}
