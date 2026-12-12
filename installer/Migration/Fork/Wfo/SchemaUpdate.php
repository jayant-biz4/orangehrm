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

namespace OrangeHRM\Installer\Migration\Fork\Wfo;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Core\Service\MenuService;
use OrangeHRM\Framework\ServiceContainer;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;
use OrangeHRM\Installer\Util\V1\Dto\Table;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;

/**
 * Fork patch (WFO): WFO tables, module, roles, permissions, screens, menu, lang strings and default
 * settings. Each piece is checked on its own, so it is safe to run again after a partial failure (MySQL
 * DDL is not transactional). Used by the installer migration and by `bin/console orangehrm:wfo:schema`.
 * See docs/fork-wfo.md
 */
class SchemaUpdate
{
    public const MODULE = 'wfo';
    public const ROLE_HR = 'WfoHr';
    public const ROLE_VIEWER = 'WfoViewer';
    public const API_DATA_GROUP = 'apiv2_wfo_settings';
    public const MY_WFO_SCREEN_URL = 'viewMyWfo';

    public const SETTING_TABLE = 'ohrm_wfo_setting';
    public const ROLE_RULE_TABLE = 'ohrm_wfo_role_rule';
    public const POLICY_TABLE = 'ohrm_wfo_policy';
    public const POLICY_VERSION_TABLE = 'ohrm_wfo_policy_version';
    public const JOB_TITLE_DEFAULT_TABLE = 'ohrm_wfo_job_title_default';
    public const ASSIGNMENT_TABLE = 'ohrm_wfo_assignment';
    public const SCHEDULE_TABLE = 'ohrm_wfo_schedule';
    public const CLIENT_POSTING_TABLE = 'ohrm_wfo_client_posting';
    public const MODULE_LOG_TABLE = 'ohrm_wfo_module_log';
    public const HISTORY_TABLE = 'ohrm_wfo_history';

    public const SETTINGS_EFFECTIVE_FROM = '1970-01-01';
    public const DEFAULT_SETTINGS = [
        'makeup_weeks' => '2',
        'allow_makeup_before' => '0',
        'settling_work_days' => '2',
        'half_day_excuses' => '0',
    ];
    public const DEFAULT_CONFIG = [
        'wfo.go_live_date' => '',
        'wfo.exception_backdate_days' => '7',
        'wfo.attachment_max_mb' => '5',
        'wfo.hometown_visibility' => 'link',
        'wfo.hometown_warn_days' => '30',
        'wfo.block_min_days' => '5',
        'wfo.block_plan_deadline_days' => '14',
    ];
    public const DEFAULT_POLICIES = ['Standard', 'Managers', 'Remote – quarterly block'];

    /**
     * Menu title => screen URL, in display order
     */
    private const WFO_MENU_ITEMS = [
        'My WFO' => 'viewMyWfo',
        'Schedules' => 'viewSchedules',
        'Needs Setup' => 'viewNeedsSetup',
        'HR Team' => 'viewHrTeam',
    ];
    private const ADMIN_CONFIGURATION_MENU_ITEMS = [
        'WFO Policies' => 'viewWfoPolicies',
        'WFO Settings' => 'viewWfoSettings',
    ];

    private Connection $connection;
    private SchemaHelper $schemaHelper;
    private DataGroupHelper $dataGroupHelper;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->schemaHelper = new SchemaHelper($connection);
        $this->dataGroupHelper = new DataGroupHelper($connection);
    }

    public function apply(): void
    {
        $this->createSettingTable();
        $this->createRoleRuleTable();
        $this->createPolicyTable();
        $this->createPolicyVersionTable();
        $this->createJobTitleDefaultTable();
        $this->createAssignmentTable();
        $this->createScheduleTable();
        $this->createClientPostingTable();
        $this->createModuleLogTable();
        $this->createHistoryTable();

        $this->seedModule();
        $this->seedUserRoles();
        $this->seedI18nGroup();
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(__DIR__, self::MODULE);
        $this->seedPermissions();
        $this->seedMenu();
        $this->seedSettings();
        $this->seedConfig();
        $this->seedPolicies();
        $this->invalidateCachedMenuItems();
    }

    private function createSettingTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::SETTING_TABLE])) {
            $table = $this->newTable(self::SETTING_TABLE)
                ->addColumn('effective_from', Types::DATE_MUTABLE)
                ->addColumn('name', Types::STRING, ['Length' => 64])
                ->addColumn('value', Types::STRING, ['Length' => 255]);
            $table->addUniqueIndex(['name', 'effective_from'], 'wfo_setting_name_effective_from');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::SETTING_TABLE, $this->auditForeignKeys('wfo_setting'));
    }

    private function createRoleRuleTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::ROLE_RULE_TABLE])) {
            $table = $this->newTable(self::ROLE_RULE_TABLE)
                ->addColumn('role', Types::STRING, ['Length' => 16])
                ->addColumn('rule_type', Types::STRING, ['Length' => 16])
                ->addColumn('ref_id', Types::INTEGER);
            $table->addUniqueIndex(['role', 'rule_type', 'ref_id'], 'wfo_role_rule_role_type_ref');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::ROLE_RULE_TABLE, $this->auditForeignKeys('wfo_role_rule'));
    }

    private function createPolicyTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::POLICY_TABLE])) {
            $table = $this->newTable(self::POLICY_TABLE)
                ->addColumn('name', Types::STRING, ['Length' => 100])
                ->addColumn('description', Types::STRING, ['Length' => 1000, 'Notnull' => false, 'Default' => null])
                ->addColumn('is_active', Types::BOOLEAN, ['Default' => false]);
            $table->addUniqueIndex(['name'], 'wfo_policy_name');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::POLICY_TABLE, $this->auditForeignKeys('wfo_policy'));
    }

    private function createPolicyVersionTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::POLICY_VERSION_TABLE])) {
            $table = $this->newTable(self::POLICY_VERSION_TABLE)
                ->addColumn('policy_id', Types::INTEGER)
                ->addColumn('effective_from', Types::DATE_MUTABLE)
                ->addColumn('period', Types::STRING, ['Length' => 16])
                ->addColumn('schedule_type', Types::STRING, ['Length' => 16])
                ->addColumn('required_days', Types::SMALLINT);
            $table->addUniqueIndex(['policy_id', 'effective_from'], 'wfo_policy_version_policy_effective_from');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::POLICY_VERSION_TABLE, array_merge(
            [$this->foreignKey('wfo_policy_version_policy_id', 'policy_id', self::POLICY_TABLE, 'id', 'CASCADE')],
            $this->auditForeignKeys('wfo_policy_version')
        ));
    }

    private function createJobTitleDefaultTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::JOB_TITLE_DEFAULT_TABLE])) {
            $this->schemaHelper->createTable(self::JOB_TITLE_DEFAULT_TABLE)
                ->addColumn('job_title_id', Types::INTEGER)
                ->addColumn('policy_id', Types::INTEGER)
                ->setPrimaryKey(['job_title_id'])
                ->create();
        }
        $this->addForeignKeys(self::JOB_TITLE_DEFAULT_TABLE, [
            $this->foreignKey('wfo_job_title_default_job_title_id', 'job_title_id', 'ohrm_job_title', 'id', 'CASCADE'),
            // A policy in use can't be deleted; policies are deactivated instead
            $this->foreignKey('wfo_job_title_default_policy_id', 'policy_id', self::POLICY_TABLE, 'id', null),
        ]);
    }

    private function createAssignmentTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::ASSIGNMENT_TABLE])) {
            $table = $this->newTable(self::ASSIGNMENT_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                // NULL = Exempt
                ->addColumn('policy_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('effective_from', Types::DATE_MUTABLE);
            $table->addUniqueIndex(['emp_number', 'effective_from'], 'wfo_assignment_emp_effective_from');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::ASSIGNMENT_TABLE, array_merge(
            [
                $this->employeeForeignKey('wfo_assignment_emp_number'),
                // Not SET NULL: that would turn the assignment into Exempt
                $this->foreignKey('wfo_assignment_policy_id', 'policy_id', self::POLICY_TABLE, 'id', null),
            ],
            $this->auditForeignKeys('wfo_assignment')
        ));
    }

    private function createScheduleTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::SCHEDULE_TABLE])) {
            $table = $this->newTable(self::SCHEDULE_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('effective_from', Types::DATE_MUTABLE)
                // Bit 0 = Monday
                ->addColumn('weekdays', Types::SMALLINT, ['Unsigned' => true]);
            $table->addUniqueIndex(['emp_number', 'effective_from'], 'wfo_schedule_emp_effective_from');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::SCHEDULE_TABLE, array_merge(
            [$this->employeeForeignKey('wfo_schedule_emp_number')],
            $this->auditForeignKeys('wfo_schedule')
        ));
    }

    private function createClientPostingTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::CLIENT_POSTING_TABLE])) {
            $table = $this->newTable(self::CLIENT_POSTING_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('from_date', Types::DATE_MUTABLE)
                ->addColumn('to_date', Types::DATE_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('client_name', Types::STRING, ['Length' => 100])
                ->addColumn('note', Types::STRING, ['Length' => 255, 'Notnull' => false, 'Default' => null]);
            $table->addIndex(['emp_number', 'from_date'], 'wfo_client_posting_emp_from_date');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::CLIENT_POSTING_TABLE, array_merge(
            [$this->employeeForeignKey('wfo_client_posting_emp_number')],
            $this->auditForeignKeys('wfo_client_posting')
        ));
    }

    private function createModuleLogTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::MODULE_LOG_TABLE])) {
            $this->newTable(self::MODULE_LOG_TABLE)
                ->addColumn('status', Types::STRING, ['Length' => 16])
                // UTC
                ->addColumn('changed_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id'])
                ->create();
        }
    }

    private function createHistoryTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::HISTORY_TABLE])) {
            $table = $this->newTable(self::HISTORY_TABLE)
                ->addColumn('entity', Types::STRING, ['Length' => 64])
                ->addColumn('entity_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('emp_number', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('action', Types::STRING, ['Length' => 16])
                ->addColumn('old_value', Types::JSON, ['Notnull' => false, 'Default' => null])
                ->addColumn('new_value', Types::JSON, ['Notnull' => false, 'Default' => null])
                ->addColumn('user_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('created_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id']);
            $table->addIndex(['entity', 'entity_id'], 'wfo_history_entity');
            $table->create();
        }
        $this->addForeignKeys(self::HISTORY_TABLE, [
            $this->employeeForeignKey('wfo_history_emp_number'),
            $this->foreignKey('wfo_history_user_id', 'user_id', 'ohrm_user', 'id', 'SET NULL'),
        ]);
    }

    private function newTable(string $name): Table
    {
        return $this->schemaHelper->createTable($name)
            ->addColumn('id', Types::INTEGER, ['Autoincrement' => true]);
    }

    /**
     * Adds `created_by`, `created_at`, `updated_by`, `updated_at` (UTC) and the primary key, then creates the table
     */
    private function createWithAuditColumns(Table $table): void
    {
        $table->addColumn('created_by', Types::INTEGER, ['Notnull' => false, 'Default' => null])
            ->addColumn('created_at', Types::DATETIME_MUTABLE)
            ->addColumn('updated_by', Types::INTEGER, ['Notnull' => false, 'Default' => null])
            ->addColumn('updated_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
            ->setPrimaryKey(['id']);
        $table->create();
    }

    /**
     * @return ForeignKeyConstraint[]
     */
    private function auditForeignKeys(string $prefix): array
    {
        return [
            $this->foreignKey($prefix . '_created_by', 'created_by', 'ohrm_user', 'id', 'SET NULL'),
            $this->foreignKey($prefix . '_updated_by', 'updated_by', 'ohrm_user', 'id', 'SET NULL'),
        ];
    }

    private function employeeForeignKey(string $name): ForeignKeyConstraint
    {
        return $this->foreignKey($name, 'emp_number', 'hs_hr_employee', 'emp_number', 'CASCADE');
    }

    private function foreignKey(
        string $name,
        string $column,
        string $foreignTable,
        string $foreignColumn,
        ?string $onDelete
    ): ForeignKeyConstraint {
        return new ForeignKeyConstraint(
            [$column],
            $foreignTable,
            [$foreignColumn],
            $name,
            $onDelete === null ? [] : ['onDelete' => $onDelete]
        );
    }

    /**
     * Adds the foreign keys the table doesn't have yet (checked by name), so a run that failed after
     * creating the table still adds them
     *
     * @param ForeignKeyConstraint[] $foreignKeys
     */
    private function addForeignKeys(string $tableName, array $foreignKeys): void
    {
        $existing = [];
        foreach ($this->schemaHelper->getSchemaManager()->listTableForeignKeys($tableName) as $foreignKey) {
            $existing[strtolower($foreignKey->getName())] = true;
        }
        foreach ($foreignKeys as $foreignKey) {
            if (!isset($existing[strtolower($foreignKey->getName())])) {
                $this->schemaHelper->addForeignKey($tableName, $foreignKey);
            }
        }
    }

    private function seedModule(): void
    {
        $exists = $this->connection->createQueryBuilder()
            ->select('module.id')
            ->from('ohrm_module', 'module')
            ->where('module.name = :name')
            ->setParameter('name', self::MODULE)
            ->executeQuery()
            ->fetchOne();
        if ($exists !== false) {
            return;
        }
        $this->connection->createQueryBuilder()
            ->insert('ohrm_module')
            ->values(['name' => ':name', 'status' => ':status', 'display_name' => ':displayName'])
            ->setParameter('name', self::MODULE)
            ->setParameter('status', 0)
            ->setParameter('displayName', 'WFO')
            ->executeStatement();
    }

    private function seedUserRoles(): void
    {
        foreach ([self::ROLE_HR => 'WFO HR', self::ROLE_VIEWER => 'WFO Viewer'] as $name => $displayName) {
            $exists = $this->connection->createQueryBuilder()
                ->select('userRole.id')
                ->from('ohrm_user_role', 'userRole')
                ->where('userRole.name = :name')
                ->setParameter('name', $name)
                ->executeQuery()
                ->fetchOne();
            if ($exists !== false) {
                continue;
            }
            $this->connection->createQueryBuilder()
                ->insert('ohrm_user_role')
                ->values([
                    'name' => ':name',
                    'display_name' => ':displayName',
                    'is_assignable' => ':assignable',
                    'is_predefined' => ':predefined',
                ])
                ->setParameter('name', $name)
                ->setParameter('displayName', $displayName)
                ->setParameter('assignable', 0)
                ->setParameter('predefined', 1)
                ->executeStatement();
        }
    }

    /**
     * Must run before the lang strings, which reference the group
     */
    private function seedI18nGroup(): void
    {
        $exists = $this->connection->createQueryBuilder()
            ->select('i18nGroup.id')
            ->from('ohrm_i18n_group', 'i18nGroup')
            ->where('i18nGroup.name = :name')
            ->setParameter('name', self::MODULE)
            ->executeQuery()
            ->fetchOne();
        if ($exists !== false) {
            return;
        }
        $this->connection->createQueryBuilder()
            ->insert('ohrm_i18n_group')
            ->values(['name' => ':name', 'title' => ':title'])
            ->setParameter('name', self::MODULE)
            ->setParameter('title', 'WFO')
            ->executeStatement();
    }

    /**
     * Each file is inserted in one transaction, so checking its first entry is enough
     */
    private function seedPermissions(): void
    {
        if (!$this->dataGroupExists(self::API_DATA_GROUP)) {
            $this->connection->transactional(function () {
                $this->dataGroupHelper->insertApiPermissions(__DIR__ . '/permission/api.yaml');
            });
        }
        if ($this->findScreenId(self::MY_WFO_SCREEN_URL) === false) {
            $this->connection->transactional(function () {
                $this->dataGroupHelper->insertScreenPermissions(__DIR__ . '/permission/screen.yaml');
            });
        }
    }

    private function seedMenu(): void
    {
        $wfoMenuId = $this->findMenuId('WFO', null, 1);
        if ($wfoMenuId === false) {
            $this->insertMenuItem('WFO', self::MY_WFO_SCREEN_URL, null, 1, 1500, '{"icon":"time"}');
            $wfoMenuId = $this->findMenuId('WFO', null, 1);
        }
        $orderHint = 100;
        foreach (self::WFO_MENU_ITEMS as $title => $url) {
            if ($this->findMenuId($title, $wfoMenuId, 2) === false) {
                $this->insertMenuItem($title, $url, $wfoMenuId, 2, $orderHint, null);
            }
            $orderHint += 100;
        }

        $adminMenuId = $this->findMenuId('Admin', null, 1);
        $configurationMenuId = $adminMenuId === false ? false : $this->findMenuId('Configuration', $adminMenuId, 2);
        if ($configurationMenuId === false) {
            return;
        }
        foreach (self::ADMIN_CONFIGURATION_MENU_ITEMS as $title => $url) {
            if ($this->findMenuId($title, $configurationMenuId, 3) !== false) {
                continue;
            }
            $maxOrder = $this->connection->createQueryBuilder()
                ->select('MAX(menuItem.order_hint)')
                ->from('ohrm_menu_item', 'menuItem')
                ->where('menuItem.parent_id = :parentId')
                ->setParameter('parentId', $configurationMenuId)
                ->executeQuery()
                ->fetchOne();
            $this->insertMenuItem($title, $url, $configurationMenuId, 3, (int)$maxOrder + 100, null);
        }
    }

    /**
     * @param int|string|null $parentId
     */
    private function insertMenuItem(
        string $title,
        string $screenUrl,
        $parentId,
        int $level,
        int $orderHint,
        ?string $additionalParams
    ): void {
        $this->connection->createQueryBuilder()
            ->insert('ohrm_menu_item')
            ->values([
                'menu_title' => ':title',
                'screen_id' => ':screenId',
                'parent_id' => ':parentId',
                'level' => ':level',
                'order_hint' => ':orderHint',
                'status' => ':status',
                'additional_params' => ':additionalParams',
            ])
            ->setParameter('title', $title)
            ->setParameter('screenId', $this->findScreenId($screenUrl))
            ->setParameter('parentId', $parentId)
            ->setParameter('level', $level)
            ->setParameter('orderHint', $orderHint)
            ->setParameter('status', 1)
            ->setParameter('additionalParams', $additionalParams)
            ->executeStatement();
    }

    private function seedSettings(): void
    {
        foreach (self::DEFAULT_SETTINGS as $name => $value) {
            $exists = $this->connection->createQueryBuilder()
                ->select('setting.id')
                ->from(self::SETTING_TABLE, 'setting')
                ->where('setting.name = :name')
                ->setParameter('name', $name)
                ->andWhere('setting.effective_from = :effectiveFrom')
                ->setParameter('effectiveFrom', self::SETTINGS_EFFECTIVE_FROM)
                ->executeQuery()
                ->fetchOne();
            if ($exists !== false) {
                continue;
            }
            $this->connection->createQueryBuilder()
                ->insert(self::SETTING_TABLE)
                ->values([
                    'effective_from' => ':effectiveFrom',
                    'name' => ':name',
                    'value' => ':value',
                    'created_at' => ':createdAt',
                ])
                ->setParameter('effectiveFrom', self::SETTINGS_EFFECTIVE_FROM)
                ->setParameter('name', $name)
                ->setParameter('value', $value)
                ->setParameter('createdAt', $this->nowUtc())
                ->executeStatement();
        }
    }

    private function seedConfig(): void
    {
        foreach (self::DEFAULT_CONFIG as $name => $value) {
            $exists = $this->connection->createQueryBuilder()
                ->select('config.name')
                ->from('hs_hr_config', 'config')
                ->where('config.name = :name')
                ->setParameter('name', $name)
                ->executeQuery()
                ->fetchOne();
            if ($exists !== false) {
                continue;
            }
            $this->connection->createQueryBuilder()
                ->insert('hs_hr_config')
                ->values(['name' => ':name', 'value' => ':value'])
                ->setParameter('name', $name)
                ->setParameter('value', $value)
                ->executeStatement();
        }
    }

    /**
     * Inactive and without versions: HR or an Admin adds versions on period starts
     */
    private function seedPolicies(): void
    {
        foreach (self::DEFAULT_POLICIES as $name) {
            $exists = $this->connection->createQueryBuilder()
                ->select('policy.id')
                ->from(self::POLICY_TABLE, 'policy')
                ->where('policy.name = :name')
                ->setParameter('name', $name)
                ->executeQuery()
                ->fetchOne();
            if ($exists !== false) {
                continue;
            }
            $this->connection->createQueryBuilder()
                ->insert(self::POLICY_TABLE)
                ->values(['name' => ':name', 'is_active' => ':active', 'created_at' => ':createdAt'])
                ->setParameter('name', $name)
                ->setParameter('active', 0)
                ->setParameter('createdAt', $this->nowUtc())
                ->executeStatement();
        }
    }

    /**
     * The menu cache lives in the user's session; the installer has no logged-in user
     */
    private function invalidateCachedMenuItems(): void
    {
        if (ServiceContainer::getContainer()->has(Services::AUTH_USER)) {
            (new MenuService())->invalidateCachedMenuItems();
        }
    }

    private function nowUtc(): string
    {
        return (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /**
     * @param int|string|null $parentId
     * @return int|string|false
     */
    private function findMenuId(string $title, $parentId, int $level)
    {
        $q = $this->connection->createQueryBuilder()
            ->select('menuItem.id')
            ->from('ohrm_menu_item', 'menuItem')
            ->where('menuItem.menu_title = :title')
            ->setParameter('title', $title)
            ->andWhere('menuItem.level = :level')
            ->setParameter('level', $level);
        if ($parentId === null) {
            $q->andWhere('menuItem.parent_id IS NULL');
        } else {
            $q->andWhere('menuItem.parent_id = :parentId')
                ->setParameter('parentId', $parentId);
        }
        return $q->executeQuery()->fetchOne();
    }

    /**
     * @return int|string|false
     */
    private function findScreenId(string $url)
    {
        return $this->connection->createQueryBuilder()
            ->select('screen.id')
            ->from('ohrm_screen', 'screen')
            ->where('screen.module_id = :moduleId')
            ->setParameter('moduleId', $this->dataGroupHelper->getModuleIdByName(self::MODULE))
            ->andWhere('screen.action_url = :url')
            ->setParameter('url', $url)
            ->executeQuery()
            ->fetchOne();
    }

    private function dataGroupExists(string $name): bool
    {
        return $this->connection->createQueryBuilder()
            ->select('dataGroup.id')
            ->from('ohrm_data_group', 'dataGroup')
            ->where('dataGroup.name = :name')
            ->setParameter('name', $name)
            ->executeQuery()
            ->fetchOne() !== false;
    }
}
