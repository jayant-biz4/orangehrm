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
use OrangeHRM\Entity\WfoDayResult;
use OrangeHRM\Entity\WfoPeriodResult;
use OrangeHRM\Installer\Migration\Fork\Wfo\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use ReflectionClass;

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
            3,
            $this->countRows("SELECT COUNT(*) FROM ohrm_user_role WHERE name IN ('WfoHr', 'WfoViewer', 'WfoPlanner')")
        );
        $this->assertEquals(1, $this->countRows("SELECT COUNT(*) FROM ohrm_i18n_group WHERE name = 'wfo'"));
        $this->assertEquals(3, $this->countRows('SELECT COUNT(*) FROM ohrm_wfo_policy'));
    }

    public function testRevocationIsIdempotent(): void
    {
        $this->apply();
        $c = $this->connection();
        $grant = 'UPDATE ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
            . " JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id SET urdg.can_create = 1, urdg.can_update = 1"
            . " WHERE ur.name = 'Admin' AND dg.name = 'apiv2_wfo_default_policy'";
        $c->executeStatement($grant);
        $c->executeStatement(
            "INSERT INTO ohrm_user_role_data_group (user_role_id, data_group_id, can_read, can_create, can_update, can_delete, self)"
            . " SELECT ur.id, dg.id, 1, 1, 1, 1, 0 FROM ohrm_user_role ur, ohrm_data_group dg"
            . " WHERE ur.name = 'Admin' AND dg.name = 'apiv2_wfo_assignment_rules'"
        );
        $this->apply();
        $rows = 'SELECT COUNT(*) FROM ohrm_user_role_data_group urdg JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
            . " JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id WHERE ur.name = 'Admin' AND dg.name = :name";
        $this->assertEquals(0, $this->countRows($rows, ['name' => 'apiv2_wfo_assignment_rules']));
        $this->assertEquals(1, $this->countRows($rows . ' AND urdg.can_read = 1 AND urdg.can_create = 0'
            . ' AND urdg.can_update = 0 AND urdg.can_delete = 0', ['name' => 'apiv2_wfo_default_policy']));
    }

    public function testPlannerScreens(): void
    {
        $this->apply();
        $planner = 'SELECT s.action_url FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id'
            . " JOIN ohrm_user_role ur ON ur.id = urs.user_role_id WHERE ur.name = 'WfoPlanner' AND urs.can_read = 1"
            . ' ORDER BY s.action_url';
        $this->assertSame(
            ['applyAssignmentRules', 'scheduleUpload', 'viewBulkAssignments', 'viewSchedules'],
            $this->connection()->fetchFirstColumn($planner)
        );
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

    public function testScheduleUploadTableAndScheduleSourceColumns(): void
    {
        $this->apply();
        $this->apply();
        $schemaManager = $this->connection()->createSchemaManager();
        $this->assertTrue($schemaManager->tablesExist(['ohrm_wfo_schedule_upload']));
        $columns = array_map(
            fn ($c) => $c->getName(),
            array_values($schemaManager->listTableColumns('ohrm_wfo_schedule_upload'))
        );
        foreach (['id', 'location_id', 'subunit_id', 'effective_from', 'file_name', 'stored_name', 'row_count',
            'saved_count', 'failed_count', 'rows', 'created_by', 'created_at', 'updated_by', 'updated_at'] as $name) {
            $this->assertContains($name, $columns);
        }
        $table = $schemaManager->introspectTable('ohrm_wfo_schedule_upload');
        $foreignKeys = [];
        foreach ($table->getForeignKeys() as $fk) {
            $foreignKeys[$fk->getForeignTableName()] = $fk->getOption('onDelete');
        }
        $this->assertArrayHasKey('ohrm_location', $foreignKeys);
        $this->assertArrayHasKey('ohrm_subunit', $foreignKeys);
        $this->assertSame('SET NULL', $foreignKeys['ohrm_location']);
        $this->assertSame('SET NULL', $foreignKeys['ohrm_subunit']);
        $uploadColumns = $schemaManager->listTableColumns('ohrm_wfo_schedule_upload');
        $this->assertFalse($uploadColumns['location_id']->getNotnull());
        $this->assertFalse($uploadColumns['subunit_id']->getNotnull());

        $scheduleColumns = $schemaManager->listTableColumns('ohrm_wfo_schedule');
        $this->assertArrayHasKey('upload_id', $scheduleColumns);
        $this->assertFalse($scheduleColumns['upload_id']->getNotnull());
        $this->assertArrayHasKey('remark', $scheduleColumns);
        $this->assertSame(255, $scheduleColumns['remark']->getLength());
        $uploadFk = null;
        foreach ($schemaManager->introspectTable('ohrm_wfo_schedule')->getForeignKeys() as $fk) {
            if ($fk->getForeignTableName() === 'ohrm_wfo_schedule_upload') {
                $uploadFk = $fk;
            }
        }
        $this->assertNotNull($uploadFk);
        $this->assertSame('SET NULL', $uploadFk->getOption('onDelete'));
    }

    public function testHometownManagerCommentsColumnAndNoteTableAdded(): void
    {
        $this->apply();
        $c = $this->connection();
        $c->executeStatement('ALTER TABLE ohrm_wfo_hometown_request DROP COLUMN manager_comments');
        $c->executeStatement('DROP TABLE ohrm_wfo_hometown_note');
        $this->apply();
        $this->apply();

        $schemaManager = $c->createSchemaManager();
        $columns = $schemaManager->listTableColumns('ohrm_wfo_hometown_request');
        $this->assertArrayHasKey('manager_comments', $columns);
        $this->assertFalse($columns['manager_comments']->getNotnull());
        $noteColumns = $schemaManager->listTableColumns('ohrm_wfo_hometown_note');
        foreach (['request_id', 'author_emp_number', 'kind', 'note', 'created_at'] as $name) {
            $this->assertArrayHasKey($name, $noteColumns);
        }
        $this->assertFalse($noteColumns['author_emp_number']->getNotnull());
        $foreignKeys = [];
        foreach ($schemaManager->listTableForeignKeys('ohrm_wfo_hometown_note') as $foreignKey) {
            $foreignKeys[$foreignKey->getForeignTableName()] = $foreignKey->getOption('onDelete');
        }
        ksort($foreignKeys);
        $this->assertSame(['hs_hr_employee' => 'SET NULL', 'ohrm_wfo_hometown_request' => 'CASCADE'], $foreignKeys);
    }

    public function testRuleEmpNumbersColumnAdded(): void
    {
        $this->apply();
        $this->connection()->executeStatement('ALTER TABLE ohrm_wfo_assignment_rule DROP COLUMN emp_numbers');
        $this->apply();
        $this->apply();
        $columns = $this->connection()->createSchemaManager()->listTableColumns('ohrm_wfo_assignment_rule');
        $this->assertArrayHasKey('emp_numbers', $columns);
        $this->assertFalse($columns['emp_numbers']->getNotnull());
    }

    public function testApplyRepairsAnUploadTableWithRestrictForeignKeys(): void
    {
        $this->apply();
        $connection = $this->connection();
        foreach (['location' => 'ohrm_location', 'subunit' => 'ohrm_subunit'] as $name => $table) {
            $connection->executeStatement("ALTER TABLE ohrm_wfo_schedule_upload DROP FOREIGN KEY wfo_schedule_upload_{$name}_id");
            $connection->executeStatement("ALTER TABLE ohrm_wfo_schedule_upload MODIFY {$name}_id INT NOT NULL");
            $connection->executeStatement(
                "ALTER TABLE ohrm_wfo_schedule_upload ADD CONSTRAINT wfo_schedule_upload_{$name}_id FOREIGN KEY ({$name}_id) REFERENCES $table (id)"
            );
        }

        $this->apply();

        $schemaManager = $connection->createSchemaManager();
        $columns = $schemaManager->listTableColumns('ohrm_wfo_schedule_upload');
        $this->assertFalse($columns['location_id']->getNotnull());
        $this->assertFalse($columns['subunit_id']->getNotnull());
        $actions = [];
        foreach ($schemaManager->introspectTable('ohrm_wfo_schedule_upload')->getForeignKeys() as $fk) {
            $actions[$fk->getName()] = $fk->getOption('onDelete');
        }
        $this->assertSame('SET NULL', $actions['wfo_schedule_upload_location_id']);
        $this->assertSame('SET NULL', $actions['wfo_schedule_upload_subunit_id']);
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

    public function testMenuItemRenamedToWfoExceptions(): void
    {
        $this->apply();
        $this->connection()->executeStatement(
            "UPDATE ohrm_menu_item SET menu_title = 'Apply for Exception' WHERE menu_title = 'WFO Exceptions'"
        );
        $this->apply();
        $this->apply();

        $this->assertEquals(
            1,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id'
                . " WHERE s.action_url = 'applyException' AND mi.menu_title = 'WFO Exceptions'"
            )
        );
        $this->assertEquals(
            0,
            $this->countRows("SELECT COUNT(*) FROM ohrm_menu_item WHERE menu_title = 'Apply for Exception'")
        );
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

    private function columnLength(string $table, string $column): int
    {
        return (int)$this->connection()->createSchemaManager()->listTableColumns($table)[$column]->getLength();
    }

    /**
     * Ruling E: result status and reason columns are 32 wide, on a fresh install and after upgrading from 16
     */
    public function testResultStatusAndReasonColumnsAre32Wide(): void
    {
        $columns = [['ohrm_wfo_day_result', 'status'], ['ohrm_wfo_day_result', 'reason'], ['ohrm_wfo_period_result', 'status']];
        $c = $this->connection();
        $c->executeStatement('DROP TABLE ohrm_wfo_day_result');
        $c->executeStatement('DROP TABLE ohrm_wfo_period_result');
        $this->apply();
        foreach ($columns as [$table, $column]) {
            $this->assertSame(32, $this->columnLength($table, $column), "fresh $table.$column");
        }

        $c->executeStatement('ALTER TABLE ohrm_wfo_day_result MODIFY status VARCHAR(16) NOT NULL, MODIFY reason VARCHAR(16) NULL DEFAULT NULL');
        $c->executeStatement('ALTER TABLE ohrm_wfo_period_result MODIFY status VARCHAR(16) NOT NULL');
        $this->apply();
        $this->apply();
        foreach ($columns as [$table, $column]) {
            $this->assertSame(32, $this->columnLength($table, $column), "upgraded $table.$column");
        }
        $dayColumns = $c->createSchemaManager()->listTableColumns('ohrm_wfo_day_result');
        $this->assertTrue($dayColumns['status']->getNotnull());
        $this->assertFalse($dayColumns['reason']->getNotnull());
    }

    /**
     * Step 3 tables: created when missing (with their keys), and a second run changes nothing
     */
    public function testExceptionAttachmentAndReminderTables(): void
    {
        $c = $this->connection();
        $c->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (['ohrm_wfo_attachment_access', 'ohrm_wfo_attachment', 'ohrm_wfo_exception', 'ohrm_wfo_reminder'] as $table) {
                $c->executeStatement("DROP TABLE IF EXISTS $table");
            }
        } finally {
            $c->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->apply();
        $this->apply();

        $schemaManager = $c->createSchemaManager();
        $foreignKeys = fn (string $table) => array_map(
            fn ($fk) => [$fk->getForeignTableName(), $fk->getOption('onDelete')],
            array_values($schemaManager->listTableForeignKeys($table))
        );
        $this->assertSame(32, $this->columnLength('ohrm_wfo_exception', 'status'));
        $this->assertSame(32, $this->columnLength('ohrm_wfo_exception', 'category'));
        $this->assertSame(1000, $this->columnLength('ohrm_wfo_exception', 'reason'));
        $this->assertContains(['hs_hr_employee', 'CASCADE'], $foreignKeys('ohrm_wfo_exception'));
        $this->assertContains(['ohrm_user', 'SET NULL'], $foreignKeys('ohrm_wfo_exception'));
        $this->assertCount(4, $foreignKeys('ohrm_wfo_exception'));
        $this->assertSame(
            'longblob',
            strtolower($c->fetchOne(
                "SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME = 'ohrm_wfo_attachment' AND COLUMN_NAME = 'content'"
            ))
        );
        $this->assertEqualsCanonicalizing(
            [['ohrm_wfo_attachment', 'CASCADE'], ['ohrm_user', 'SET NULL']],
            $foreignKeys('ohrm_wfo_attachment_access')
        );
        $reminderIndexes = $schemaManager->listTableIndexes('ohrm_wfo_reminder');
        $this->assertTrue($reminderIndexes['wfo_reminder_emp_miss_date']->isUnique());
        $this->assertSame(['emp_number', 'miss_date'], $reminderIndexes['wfo_reminder_emp_miss_date']->getColumns());
    }

    public function testEmailsTemplatesAndProcessorSeededOnce(): void
    {
        $this->apply();
        $this->apply();

        $names = [
            'wfo.exception.submitted',
            'wfo.exception.decided',
            'wfo.hometown.submitted',
            'wfo.hometown.decided',
            'wfo.hometown.sent_back',
            'wfo.hometown.resubmitted',
            'wfo.hometown.employee_cancelled',
            'wfo.hometown.manager',
            'wfo.makeup.reminder',
        ];
        foreach ($names as $name) {
            $this->assertEquals(1, $this->countRows('SELECT COUNT(*) FROM ohrm_email WHERE name = ?', [$name]));
            $this->assertEquals(1, $this->countRows(
                "SELECT COUNT(*) FROM ohrm_email_processor p JOIN ohrm_email e ON e.id = p.email_id
                 WHERE e.name = ? AND p.class_name = 'OrangeHRM\\\\Wfo\\\\Mail\\\\WfoMailProcessor'",
                [$name]
            ));
            $templates = $this->connection()->fetchAllAssociative(
                "SELECT t.* FROM ohrm_email_template t JOIN ohrm_email e ON e.id = t.email_id WHERE e.name = ?",
                [$name]
            );
            $this->assertCount(1, $templates);
            $this->assertSame('en_US', $templates[0]['locale']);
            $this->assertNull($templates[0]['performer_role']);
            foreach (['subject', 'body'] as $file) {
                $this->assertFileExists(Config::get(Config::PLUGINS_DIR) . $templates[0][$file]);
            }
        }
    }

    public function testHometownRequestTableAndPermissions(): void
    {
        $this->apply();
        $this->apply();

        $schemaManager = $this->connection()->createSchemaManager();
        $columns = $schemaManager->listTableColumns('ohrm_wfo_hometown_request');
        foreach (['emp_number', 'requested_from', 'requested_to', 'from_date', 'to_date', 'home_town', 'reason',
            'status', 'source', 'consulted', 'decision_comment', 'decided_by', 'decided_at', 'cancelled_by',
            'cancelled_at', 'created_by', 'created_at'] as $name) {
            $this->assertArrayHasKey($name, $columns);
        }
        $this->assertSame(100, $columns['home_town']->getLength());
        $this->assertTrue($columns['consulted']->getNotnull() === false);
        $foreignKeys = [];
        foreach ($schemaManager->listTableForeignKeys('ohrm_wfo_hometown_request') as $foreignKey) {
            $foreignKeys[] = [$foreignKey->getForeignTableName(), $foreignKey->getOption('onDelete')];
        }
        $this->assertContains(['hs_hr_employee', 'CASCADE'], $foreignKeys);
        $this->assertCount(5, $foreignKeys);

        $grant = fn (string $group, string $role) => $this->connection()->fetchAssociative(
            'SELECT urdg.can_read, urdg.can_create, urdg.can_update, urdg.can_delete FROM ohrm_user_role_data_group urdg'
            . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id'
            . ' WHERE dg.name = ? AND ur.name = ?',
            [$group, $role]
        );
        $this->assertEquals(['can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0], $grant('apiv2_wfo_hometown_requests', 'Supervisor'));
        $this->assertEquals(['can_read' => 1, 'can_create' => 1, 'can_update' => 1, 'can_delete' => 0], $grant('apiv2_wfo_hometown_requests', 'WfoHr'));
        $this->assertEquals(['can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0], $grant('apiv2_wfo_hometown_request_attachments', 'Supervisor'));
        $this->assertEquals(['can_read' => 1, 'can_create' => 1, 'can_update' => 1, 'can_delete' => 0], $grant('apiv2_wfo_my_hometown_requests', 'ESS'));
        $this->assertEquals(['can_read' => 1, 'can_create' => 1, 'can_update' => 0, 'can_delete' => 1], $grant('apiv2_wfo_my_hometown_request_attachments', 'ESS'));
        $this->assertFalse($grant('apiv2_wfo_hometown_requests', 'ESS'));
        $this->assertEquals(['can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0], $grant('apiv2_wfo_hometown_preview', 'WfoHr'));
        $this->assertFalse($grant('apiv2_wfo_hometown_preview', 'Supervisor'));
        $this->assertFalse($grant('apiv2_wfo_hometown_preview', 'WfoViewer'));
        $this->assertEquals(['can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0], $grant('apiv2_wfo_my_hometown_preview', 'ESS'));
        $this->assertEquals(
            1,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id'
                . " JOIN ohrm_user_role ur ON ur.id = urs.user_role_id WHERE s.action_url = 'viewRequests'"
                . " AND ur.name = 'Supervisor' AND urs.can_read = 1"
            )
        );
    }

    /**
     * Every result constant fits its column
     */
    public function testResultConstantsFitTheirColumns(): void
    {
        $this->apply();
        $prefixes = [
            [WfoDayResult::class, 'ohrm_wfo_day_result', ['STATUS_' => 'status', 'REASON_' => 'reason',
                'EXPECTED_' => 'expected', 'SOURCE_' => 'present_source']],
            [WfoPeriodResult::class, 'ohrm_wfo_period_result', ['STATUS_' => 'status', 'PACE_' => 'pace']],
        ];
        foreach ($prefixes as [$class, $table, $columns]) {
            foreach ((new ReflectionClass($class))->getConstants() as $name => $value) {
                foreach ($columns as $prefix => $column) {
                    if (str_starts_with($name, $prefix)) {
                        $this->assertLessThanOrEqual($this->columnLength($table, $column), strlen($value), "$class::$name");
                    }
                }
            }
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
            3,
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
            // + apiv2_wfo_client_posting_uploads, + 4 home-town request groups, + 2 home-town preview groups,
            // + apiv2_wfo_schedule_today
            37,
            $this->countRows("SELECT COUNT(*) FROM ohrm_data_group WHERE name LIKE 'apiv2\\_wfo\\_%'")
        );
        $this->assertEquals(
            14,
            $this->countRows(
                "SELECT COUNT(*) FROM ohrm_screen s JOIN ohrm_module m ON m.id = s.module_id WHERE m.name = 'wfo'"
            )
        );
    }

    public function testDailyReportMenuItemOnceAfterTwoRunsBeforeComplianceReport(): void
    {
        $this->apply();
        $this->apply();

        $this->assertEquals(
            1,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id'
                . " WHERE s.action_url = 'dailyReport' AND mi.menu_title = 'Daily Report'"
            )
        );
        $orders = $this->connection()->fetchAllKeyValue(
            'SELECT menu_title, order_hint FROM ohrm_menu_item'
            . " WHERE menu_title IN ('Daily Report', 'Compliance Report', 'Requests')"
        );
        $this->assertGreaterThan($orders['Requests'], $orders['Daily Report']);
        $this->assertLessThan($orders['Compliance Report'], $orders['Daily Report']);
    }

    public function testRequestsAndComplianceReportScreensForWfoHrAndViewer(): void
    {
        $this->apply();
        $this->apply();

        foreach (['viewRequests', 'complianceReport', 'dailyReport'] as $url) {
            // supervisors also open Requests (their direct reportees' home-town requests)
            $this->assertSame(
                $url === 'viewRequests' ? ['Supervisor', 'WfoHr', 'WfoViewer'] : ['WfoHr', 'WfoViewer'],
                $this->connection()->fetchFirstColumn(
                    'SELECT r.name FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id'
                    . ' JOIN ohrm_user_role r ON r.id = urs.user_role_id'
                    . ' WHERE s.action_url = ? AND urs.can_read = 1 ORDER BY r.name',
                    [$url]
                )
            );
        }
    }

    public function testApplyAssignmentRulesScreenForWfoHrWithoutMenuItem(): void
    {
        $this->apply();
        $this->apply();

        $this->assertEquals(
            1,
            $this->countRows("SELECT COUNT(*) FROM ohrm_screen WHERE action_url = 'applyAssignmentRules'")
        );
        $this->assertSame(
            ['WfoHr', 'WfoPlanner'],
            $this->connection()->fetchFirstColumn(
                'SELECT r.name FROM ohrm_user_role_screen urs JOIN ohrm_screen s ON s.id = urs.screen_id'
                . ' JOIN ohrm_user_role r ON r.id = urs.user_role_id'
                . " WHERE s.action_url = 'applyAssignmentRules' AND urs.can_read = 1 ORDER BY r.name"
            )
        );
        $this->assertEquals(
            0,
            $this->countRows(
                'SELECT COUNT(*) FROM ohrm_menu_item mi JOIN ohrm_screen s ON s.id = mi.screen_id'
                . " WHERE s.action_url = 'applyAssignmentRules'"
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

    public function testAssignmentRuleTableAndDataGroups(): void
    {
        $this->apply();
        $schemaManager = $this->connection()->createSchemaManager();
        $this->assertTrue($schemaManager->tablesExist(['ohrm_wfo_assignment_rule']));
        $columns = $schemaManager->listTableColumns('ohrm_wfo_assignment_rule');
        foreach (['sort_order', 'policy_id', 'subunit_ids', 'include_children', 'job_title_mode', 'job_title_ids',
                     'location_ids', 'emp_status_ids', 'created_by', 'created_at', 'updated_by', 'updated_at'] as $column) {
            $this->assertArrayHasKey($column, $columns);
        }
        $this->assertFalse($columns['policy_id']->getNotnull());
        $policyKey = null;
        foreach ($schemaManager->listTableForeignKeys('ohrm_wfo_assignment_rule') as $foreignKey) {
            if ($foreignKey->getLocalColumns() === ['policy_id']) {
                $policyKey = $foreignKey;
            }
        }
        $this->assertNotNull($policyKey, 'policy_id has no foreign key');
        $this->assertEquals('ohrm_wfo_policy', $policyKey->getForeignTableName());
        $this->assertContains($policyKey->getOption('onDelete'), [null, 'RESTRICT', 'NO ACTION']);

        $permissions = fn (string $dataGroup) => $this->connection()->fetchAllAssociative(
            'SELECT ur.name, urdg.can_read, urdg.can_create, urdg.can_update, urdg.can_delete'
            . ' FROM ohrm_user_role_data_group urdg'
            . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
            . ' JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id'
            . ' WHERE dg.name = :name ORDER BY ur.name',
            ['name' => $dataGroup]
        );
        $this->assertEquals(
            [
                ['name' => 'WfoHr', 'can_read' => 1, 'can_create' => 1, 'can_update' => 1, 'can_delete' => 1],
                ['name' => 'WfoPlanner', 'can_read' => 1, 'can_create' => 1, 'can_update' => 1, 'can_delete' => 1],
            ],
            $permissions('apiv2_wfo_assignment_rules')
        );
        $this->assertEquals(
            [
                ['name' => 'Admin', 'can_read' => 1, 'can_create' => 0, 'can_update' => 0, 'can_delete' => 0],
                ['name' => 'WfoHr', 'can_read' => 1, 'can_create' => 0, 'can_update' => 1, 'can_delete' => 0],
                ['name' => 'WfoPlanner', 'can_read' => 1, 'can_create' => 0, 'can_update' => 1, 'can_delete' => 0],
            ],
            $permissions('apiv2_wfo_default_policy')
        );
        $this->assertEquals(
            [
                ['name' => 'WfoHr', 'can_read' => 1, 'can_create' => 1, 'can_update' => 0, 'can_delete' => 0],
                ['name' => 'WfoPlanner', 'can_read' => 1, 'can_create' => 1, 'can_update' => 0, 'can_delete' => 0],
            ],
            $permissions('apiv2_wfo_assignment_rules_apply')
        );
    }

    /**
     * An installed system already has a WfoHr row for the default policy (read only) and may have one for the
     * rules: re-running grants what the yaml now gives, and keeps the row's other flags
     */
    public function testReapplyGrantsWfoHrTheRulesAndTheDefaultPolicyOnAnInstalledSystem(): void
    {
        $this->apply();
        $c = $this->connection();
        $roleRow = fn (string $dataGroup) => 'UPDATE ohrm_user_role_data_group urdg'
            . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
            . ' JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id'
            . " SET urdg.can_read = :read, urdg.can_create = 0, urdg.can_update = 0, urdg.can_delete = 0, urdg.self = 1"
            . " WHERE dg.name = '$dataGroup' AND ur.name = 'WfoHr'";
        $c->executeStatement($roleRow('apiv2_wfo_default_policy'), ['read' => 1]);
        $c->executeStatement($roleRow('apiv2_wfo_assignment_rules'), ['read' => 0]);

        $this->apply();

        $flags = fn (string $dataGroup) => $c->fetchAssociative(
            'SELECT urdg.can_read, urdg.can_create, urdg.can_update, urdg.can_delete, urdg.self'
            . ' FROM ohrm_user_role_data_group urdg'
            . ' JOIN ohrm_data_group dg ON dg.id = urdg.data_group_id'
            . ' JOIN ohrm_user_role ur ON ur.id = urdg.user_role_id'
            . " WHERE dg.name = :name AND ur.name = 'WfoHr'",
            ['name' => $dataGroup]
        );
        $this->assertEquals(
            ['can_read' => 1, 'can_create' => 0, 'can_update' => 1, 'can_delete' => 0, 'self' => 1],
            $flags('apiv2_wfo_default_policy')
        );
        $this->assertEquals(
            ['can_read' => 1, 'can_create' => 1, 'can_update' => 1, 'can_delete' => 1, 'self' => 1],
            $flags('apiv2_wfo_assignment_rules')
        );
    }

    /**
     * Review Focus 5: each policy's job-title defaults become one ONLY rule, in policy-name order, once
     */
    public function testJobTitleDefaultsAreConvertedToRulesOnce(): void
    {
        $this->apply();
        $c = $this->connection();
        $c->executeStatement('DELETE FROM ohrm_wfo_assignment_rule');
        $c->executeStatement('DELETE FROM ohrm_wfo_job_title_default');
        $c->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.assignment_rules_migrated'");
        $c->executeStatement('DELETE FROM ohrm_job_title WHERE id IN (901, 902, 903)');
        foreach ([901 => 'Engineer', 902 => 'Designer', 903 => 'Team Lead'] as $id => $title) {
            $c->insert('ohrm_job_title', ['id' => $id, 'job_title' => $title, 'is_deleted' => 0]);
        }
        $policyId = fn (string $name) => (int)$c->fetchOne('SELECT id FROM ohrm_wfo_policy WHERE name = ?', [$name]);
        $standard = $policyId('Standard');
        $managers = $policyId('Managers');
        $c->insert('ohrm_wfo_job_title_default', ['job_title_id' => 902, 'policy_id' => $standard]);
        $c->insert('ohrm_wfo_job_title_default', ['job_title_id' => 901, 'policy_id' => $standard]);
        $c->insert('ohrm_wfo_job_title_default', ['job_title_id' => 903, 'policy_id' => $managers]);

        try {
            $this->apply();
            $this->apply();

            $rules = $c->fetchAllAssociative(
                'SELECT sort_order, policy_id, subunit_ids, include_children, job_title_mode, job_title_ids,'
                . ' location_ids, emp_status_ids FROM ohrm_wfo_assignment_rule ORDER BY sort_order'
            );
            $this->assertCount(2, $rules);
            // "Managers" sorts before "Standard"
            $this->assertEquals($managers, $rules[0]['policy_id']);
            $this->assertSame([903], json_decode($rules[0]['job_title_ids'], true));
            $this->assertEquals($standard, $rules[1]['policy_id']);
            $this->assertSame([901, 902], json_decode($rules[1]['job_title_ids'], true));
            $this->assertEquals([1, 2], array_map('intval', array_column($rules, 'sort_order')));
            foreach ($rules as $rule) {
                $this->assertSame('ONLY', $rule['job_title_mode']);
                $this->assertSame([], json_decode($rule['subunit_ids'], true));
                $this->assertSame([], json_decode($rule['location_ids'], true));
                $this->assertSame([], json_decode($rule['emp_status_ids'], true));
                $this->assertEquals(1, $rule['include_children']);
            }
            // The defaults are kept for rollback
            $this->assertEquals(3, $this->countRows('SELECT COUNT(*) FROM ohrm_wfo_job_title_default'));
            $this->assertEquals(
                1,
                $this->countRows("SELECT COUNT(*) FROM hs_hr_config WHERE name = 'wfo.assignment_rules_migrated'")
            );

            // Rules an Admin deleted afterwards are not converted again
            $c->executeStatement('DELETE FROM ohrm_wfo_assignment_rule');
            $this->apply();
            $this->assertEquals(0, $this->countRows('SELECT COUNT(*) FROM ohrm_wfo_assignment_rule'));
        } finally {
            $c->executeStatement('DELETE FROM ohrm_wfo_assignment_rule');
            $c->executeStatement('DELETE FROM ohrm_wfo_job_title_default');
            $c->executeStatement('DELETE FROM ohrm_job_title WHERE id IN (901, 902, 903)');
        }
    }

    /**
     * Employment status is no longer a rule criterion: upgrading clears it from existing rules. The column is kept
     * for rollback.
     */
    public function testEmploymentStatusIsClearedFromRules(): void
    {
        $this->apply();
        $c = $this->connection();
        $c->executeStatement('DELETE FROM ohrm_wfo_assignment_rule');
        $c->insert('ohrm_wfo_assignment_rule', [
            'sort_order' => 1,
            'policy_id' => null,
            'subunit_ids' => '[]',
            'include_children' => 1,
            'job_title_mode' => 'ANY',
            'job_title_ids' => '[]',
            'location_ids' => '[2]',
            'emp_status_ids' => '[1]',
            'created_at' => '2026-12-01 00:00:00',
        ]);

        try {
            $this->apply();
            $this->apply();

            $rule = $c->fetchAssociative('SELECT location_ids, emp_status_ids FROM ohrm_wfo_assignment_rule');
            $this->assertSame([], json_decode($rule['emp_status_ids'], true));
            $this->assertSame([2], json_decode($rule['location_ids'], true));
        } finally {
            $c->executeStatement('DELETE FROM ohrm_wfo_assignment_rule');
        }
    }

    /**
     * Ruling A: the job-title-defaults API is gone, and so is its data group on an installed system
     */
    public function testJobTitleDefaultsDataGroupIsRemoved(): void
    {
        $this->apply();
        $c = $this->connection();
        // as a system installed before the assignment rules has it
        $c->insert('ohrm_data_group', [
            'name' => 'apiv2_wfo_job_title_defaults',
            'description' => 'API-v2 WFO - Job Title Defaults',
            'can_read' => 1,
            'can_create' => 1,
            'can_update' => 1,
            'can_delete' => 1,
        ]);
        $dataGroupId = (int)$c->lastInsertId();
        $moduleId = (int)$c->fetchOne("SELECT id FROM ohrm_module WHERE name = 'wfo'");
        $c->insert('ohrm_api_permission', [
            'api_name' => 'OrangeHRM\\Wfo\\Api\\WfoJobTitleDefaultAPI',
            'module_id' => $moduleId,
            'data_group_id' => $dataGroupId,
        ]);
        $c->insert('ohrm_user_role_data_group', [
            'user_role_id' => (int)$c->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'Admin'"),
            'data_group_id' => $dataGroupId,
            'can_read' => 1,
            'can_create' => 1,
            'can_update' => 1,
            'can_delete' => 1,
            'self' => 0,
        ]);

        $this->apply();
        $this->apply();

        $this->assertEquals(
            0,
            $this->countRows("SELECT COUNT(*) FROM ohrm_data_group WHERE name = 'apiv2_wfo_job_title_defaults'")
        );
        $this->assertEquals(
            0,
            $this->countRows("SELECT COUNT(*) FROM ohrm_api_permission WHERE api_name LIKE '%WfoJobTitleDefaultAPI'")
        );
        $this->assertEquals(
            0,
            $this->countRows('SELECT COUNT(*) FROM ohrm_user_role_data_group WHERE data_group_id = ?', [$dataGroupId])
        );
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
