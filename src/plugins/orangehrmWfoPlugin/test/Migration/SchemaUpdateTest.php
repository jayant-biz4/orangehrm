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
use OrangeHRM\Config\Config;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * @group Wfo
 * @group Migration
 */
class SchemaUpdateTest extends KernelTestCase
{
    /**
     * Other suites' fixtures truncate the core rows the migration builds on (roles, modules, screens,
     * menu items, data groups), so restore them from the core fixtures first
     */
    protected function setUp(): void
    {
        $fixtures = Config::get(Config::TEST_DIR) . '/phpunit/fixtures/';
        TestDataService::populate($fixtures . 'MenuItem.yaml', true);
        TestDataService::populate($fixtures . 'DataGroupPermission.yaml', true);
        // Left over from an earlier run whose data groups were just truncated
        $this->connection()->executeStatement(
            "DELETE FROM ohrm_api_permission WHERE api_name LIKE 'OrangeHRM\\\\\\\\Wfo\\\\\\\\%'"
        );
    }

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

    public function testRenamedMenuItemIsRenamedNotAddedAgain(): void
    {
        $this->apply();
        $this->connection()->executeStatement(
            "UPDATE ohrm_menu_item SET menu_title = 'Policy Assignments' WHERE menu_title = 'Employee Policies'"
        );
        $this->apply();

        $titles = $this->connection()->fetchFirstColumn(
            'SELECT child.menu_title FROM ohrm_menu_item child'
            . ' JOIN ohrm_menu_item parent ON parent.id = child.parent_id'
            . " WHERE parent.menu_title = 'WFO' AND parent.level = 1 ORDER BY child.order_hint"
        );
        $this->assertSame(
            ['My WFO', 'Employee Policies', 'Bulk Assignments', 'Schedules', 'Needs Setup', 'HR Team'],
            $titles
        );
    }

    public function testBulkAssignmentTablesAndHistoryColumn(): void
    {
        $this->apply();
        $schemaManager = $this->connection()->createSchemaManager();
        $this->assertTrue($schemaManager->tablesExist(['ohrm_wfo_bulk_assignment', 'ohrm_wfo_bulk_assignment_skip']));
        $this->assertArrayHasKey('bulk_assignment_id', $schemaManager->listTableColumns('ohrm_wfo_history'));
        $this->assertEquals(
            '',
            $this->connection()->fetchOne("SELECT value FROM hs_hr_config WHERE name = 'wfo.default_policy'")
        );
    }

    public function testPresenceSourcesSeededAsEsslAndKept(): void
    {
        $this->connection()->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.presence_sources'");
        $this->apply();
        $value = fn () => $this->connection()->fetchOne(
            "SELECT value FROM hs_hr_config WHERE name = 'wfo.presence_sources'"
        );
        $this->assertSame('["essl"]', $value());

        $this->connection()->update('hs_hr_config', ['value' => '["teams"]'], ['name' => 'wfo.presence_sources']);
        $this->apply();
        $this->assertSame('["teams"]', $value());
    }

    public function testRenamedLangStringIsUpdatedNotAddedAgain(): void
    {
        $this->apply();
        $unit = "unit_id = 'reason_not_seen_on_device'
            AND group_id = (SELECT id FROM ohrm_i18n_group WHERE name = 'wfo')";
        // As an instance upgraded from the old label has it
        $this->connection()->executeStatement("UPDATE ohrm_i18n_lang_string SET value = 'Not seen on device' WHERE $unit");
        $this->apply();

        $this->assertSame(
            ['Not seen by an office presence source'],
            $this->connection()->fetchFirstColumn("SELECT value FROM ohrm_i18n_lang_string WHERE $unit")
        );
    }

    public function testDuplicateLangStringFromAnEarlierRenameIsRemoved(): void
    {
        $this->apply();
        $group = "(SELECT id FROM ohrm_i18n_group WHERE name = 'wfo')";
        $unit = "unit_id = 'reason_not_seen_on_device' AND group_id = $group";
        // As an instance upgraded before the fix has it: the old row plus a new one for the same unit
        $this->connection()->executeStatement("UPDATE ohrm_i18n_lang_string SET value = 'Not seen on device' WHERE $unit");
        $this->connection()->executeStatement(
            "INSERT INTO ohrm_i18n_lang_string (unit_id, group_id, value)
             SELECT 'reason_not_seen_on_device', id, 'Not seen by an office presence source'
             FROM ohrm_i18n_group WHERE name = 'wfo'"
        );
        $this->apply();

        $this->assertSame(
            ['Not seen by an office presence source'],
            $this->connection()->fetchFirstColumn("SELECT value FROM ohrm_i18n_lang_string WHERE $unit")
        );
    }

    public function testModuleStartsDisabled(): void
    {
        $this->apply();

        $status = $this->connection()->fetchOne("SELECT status FROM ohrm_module WHERE name = 'wfo'");
        $this->assertNotFalse($status, 'Module wfo is missing');
        $this->assertEquals(0, $status);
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

    public function testReapplyRestoresMissingDataGroupAndScreen(): void
    {
        $this->apply();
        $c = $this->connection();
        $c->executeStatement(
            'DELETE urdg FROM ohrm_user_role_data_group urdg'
            . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id WHERE dg.name = :name',
            ['name' => 'apiv2_wfo_schedules']
        );
        $c->executeStatement(
            'DELETE ap FROM ohrm_api_permission ap'
            . ' JOIN ohrm_data_group dg ON dg.id = ap.data_group_id WHERE dg.name = :name',
            ['name' => 'apiv2_wfo_schedules']
        );
        $c->executeStatement("DELETE FROM ohrm_data_group WHERE name = 'apiv2_wfo_schedules'");
        $c->executeStatement(
            'DELETE urs FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id'
            . " WHERE s.action_url = 'viewNeedsSetup'"
        );
        $c->executeStatement("DELETE FROM ohrm_screen WHERE action_url = 'viewNeedsSetup'");
        // Also a missing role permission on a data group that still exists
        $c->executeStatement(
            'DELETE urdg FROM ohrm_user_role_data_group urdg'
            . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
            . ' JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id'
            . " WHERE dg.name = 'apiv2_wfo_needs_setup' AND ur.name = 'WfoViewer'"
        );

        $this->apply();

        $this->assertEquals(
            2,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_user_role_data_group urdg'
                . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
                . " WHERE dg.name = 'apiv2_wfo_schedules'"
            )
        );
        $this->assertEquals(
            1,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_api_permission ap JOIN ohrm_data_group dg ON dg.id = ap.data_group_id'
                . " WHERE dg.name = 'apiv2_wfo_schedules'"
            )
        );
        $this->assertEquals(
            2,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id'
                . " WHERE s.action_url = 'viewNeedsSetup'"
            )
        );
        $this->assertEquals(
            2,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_user_role_data_group urdg'
                . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
                . " WHERE dg.name = 'apiv2_wfo_needs_setup'"
            )
        );
        $this->assertEquals(
            17,
            $this->countRows("SELECT COUNT(*) FROM ohrm_data_group WHERE name LIKE 'apiv2\\_wfo\\_%'")
        );
        $this->assertEquals(
            8,
            $this->countRows(
                "SELECT COUNT(*) FROM ohrm_screen s JOIN ohrm_module m ON m.id = s.module_id WHERE m.name = 'wfo'"
            )
        );
    }

    public function testEvaluationTablesExist(): void
    {
        $this->apply();
        $this->apply();
        $schemaManager = $this->connection()->createSchemaManager();

        $uniqueKeys = [
            'ohrm_wfo_day_result' => ['emp_number', 'date'],
            'ohrm_wfo_period_result' => ['emp_number', 'period_start'],
            'ohrm_wfo_correction' => ['emp_number', 'date'],
        ];
        foreach (['ohrm_wfo_day_result', 'ohrm_wfo_period_result', 'ohrm_wfo_correction', 'ohrm_wfo_employment_gap'] as $table) {
            $this->assertTrue($schemaManager->tablesExist([$table]), $table);
            $employeeKey = null;
            foreach ($schemaManager->listTableForeignKeys($table) as $foreignKey) {
                if ($foreignKey->getLocalColumns() === ['emp_number']) {
                    $employeeKey = $foreignKey;
                }
            }
            $this->assertNotNull($employeeKey, "$table has no emp_number foreign key");
            $this->assertEquals('CASCADE', $employeeKey->getOption('onDelete'), $table);
        }
        foreach ($uniqueKeys as $table => $columns) {
            $found = false;
            foreach ($schemaManager->listTableIndexes($table) as $index) {
                $found = $found || ($index->isUnique() && !$index->isPrimary() && $index->getColumns() === $columns);
            }
            $this->assertTrue($found, "$table has no unique key on " . implode(', ', $columns));
        }

        $dayColumns = $schemaManager->listTableColumns('ohrm_wfo_day_result');
        foreach (['location_id', 'subunit_id', 'job_title_id'] as $snapshot) {
            $this->assertArrayHasKey($snapshot, $dayColumns);
            foreach ($schemaManager->listTableForeignKeys('ohrm_wfo_day_result') as $foreignKey) {
                $this->assertNotContains($snapshot, $foreignKey->getLocalColumns());
            }
        }
        $indexed = array_map(
            fn ($index) => $index->getColumns(),
            array_values($schemaManager->listTableIndexes('ohrm_wfo_day_result'))
        );
        $this->assertContains(['date', 'status'], $indexed);
        $this->assertContains(['date', 'location_id'], $indexed);

        foreach (['apiv2_wfo_corrections', 'apiv2_wfo_evaluations'] as $dataGroup) {
            $this->assertEquals(
                1,
                $this->countRows(
                    'SELECT COUNT(*) FROM ohrm_user_role_data_group urdg'
                    . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
                    . ' JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id'
                    . " WHERE dg.name = :name AND ur.name = 'WfoHr'",
                    ['name' => $dataGroup]
                ),
                $dataGroup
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
