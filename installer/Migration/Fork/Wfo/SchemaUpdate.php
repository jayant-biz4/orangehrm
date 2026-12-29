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
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Core\Service\MenuService;
use OrangeHRM\Framework\ServiceContainer;
use OrangeHRM\Framework\Services;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;
use OrangeHRM\Installer\Util\V1\Dto\Api;
use OrangeHRM\Installer\Util\V1\Dto\Screen;
use OrangeHRM\Installer\Util\V1\Dto\Table;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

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
    public const ROLE_PLANNER = 'WfoPlanner';
    public const MY_WFO_SCREEN_URL = 'viewMyWfo';

    public const SETTING_TABLE = 'ohrm_wfo_setting';
    public const ROLE_RULE_TABLE = 'ohrm_wfo_role_rule';
    public const POLICY_TABLE = 'ohrm_wfo_policy';
    public const POLICY_VERSION_TABLE = 'ohrm_wfo_policy_version';
    public const JOB_TITLE_DEFAULT_TABLE = 'ohrm_wfo_job_title_default';
    public const ASSIGNMENT_TABLE = 'ohrm_wfo_assignment';
    public const SCHEDULE_TABLE = 'ohrm_wfo_schedule';
    public const SCHEDULE_UPLOAD_TABLE = 'ohrm_wfo_schedule_upload';
    public const CLIENT_POSTING_TABLE = 'ohrm_wfo_client_posting';
    public const MODULE_LOG_TABLE = 'ohrm_wfo_module_log';
    public const HISTORY_TABLE = 'ohrm_wfo_history';
    public const BULK_ASSIGNMENT_TABLE = 'ohrm_wfo_bulk_assignment';
    public const BULK_ASSIGNMENT_SKIP_TABLE = 'ohrm_wfo_bulk_assignment_skip';
    public const CORRECTION_TABLE = 'ohrm_wfo_correction';
    public const EMPLOYMENT_GAP_TABLE = 'ohrm_wfo_employment_gap';
    public const DAY_RESULT_TABLE = 'ohrm_wfo_day_result';
    public const PERIOD_RESULT_TABLE = 'ohrm_wfo_period_result';
    /**
     * Width of the result status and reason columns (ruling E)
     */
    public const RESULT_CODE_LENGTH = 32;
    public const ASSIGNMENT_RULE_TABLE = 'ohrm_wfo_assignment_rule';
    public const EXCEPTION_TABLE = 'ohrm_wfo_exception';
    public const HOMETOWN_TABLE = 'ohrm_wfo_hometown_request';
    public const HOMETOWN_NOTE_TABLE = 'ohrm_wfo_hometown_note';
    public const ATTACHMENT_TABLE = 'ohrm_wfo_attachment';
    public const ATTACHMENT_ACCESS_TABLE = 'ohrm_wfo_attachment_access';
    public const REMINDER_TABLE = 'ohrm_wfo_reminder';
    // Set once the job-title defaults were converted into assignment rules
    public const CONFIG_ASSIGNMENT_RULES_MIGRATED = 'wfo.assignment_rules_migrated';

    public const SETTINGS_EFFECTIVE_FROM = '1970-01-01';
    public const DEFAULT_SETTINGS = [
        'makeup_weeks' => '2',
        'allow_makeup_before' => '0',
        'settling_work_days' => '2',
        'half_day_excuses' => '0',
    ];
    public const DEFAULT_CONFIG = [
        'wfo.go_live_date' => '',
        // '' = none, 'exempt', or a policy id: what new employees get
        'wfo.default_policy' => '',
        'wfo.exception_backdate_days' => '7',
        'wfo.attachment_max_mb' => '5',
        'wfo.hometown_visibility' => 'link',
        'wfo.hometown_warn_days' => '30',
        'wfo.block_min_days' => '5',
        'wfo.block_plan_deadline_days' => '14',
        // Attendance sources whose punches prove office presence (JSON list of source keys)
        'wfo.presence_sources' => '["essl"]',
    ];
    public const DEFAULT_POLICIES = ['Standard', 'Managers', 'Remote – quarterly block'];

    /**
     * Emails of this step (plan ruling 5): name => recipient role => [subject, body], paths under the plugins dir.
     * Block-plan and roles emails come in later steps
     */
    public const EMAILS = [
        'wfo.exception.submitted' => [
            'hr' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/exceptionSubmittedSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/exceptionSubmittedBody.html.twig',
            ],
        ],
        'wfo.exception.decided' => [
            'employee' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/exceptionDecidedSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/exceptionDecidedBody.html.twig',
            ],
        ],
        'wfo.hometown.submitted' => [
            'hr' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownSubmittedSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownSubmittedBody.html.twig',
            ],
        ],
        'wfo.hometown.decided' => [
            'employee' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownDecidedSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownDecidedBody.html.twig',
            ],
        ],
        'wfo.hometown.sent_back' => [
            'employee' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownSentBackSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownSentBackBody.html.twig',
            ],
        ],
        'wfo.hometown.resubmitted' => [
            'hr' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownResubmittedSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownResubmittedBody.html.twig',
            ],
        ],
        'wfo.hometown.employee_cancelled' => [
            'hr' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownEmployeeCancelledSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownEmployeeCancelledBody.html.twig',
            ],
        ],
        'wfo.hometown.manager' => [
            'managers' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownManagerSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/hometownManagerBody.html.twig',
            ],
        ],
        'wfo.makeup.reminder' => [
            'employee' => [
                '/orangehrmWfoPlugin/Mail/templates/en_US/makeupReminderSubject.txt.twig',
                '/orangehrmWfoPlugin/Mail/templates/en_US/makeupReminderBody.html.twig',
            ],
        ],
    ];
    public const EMAIL_PROCESSOR = 'OrangeHRM\\Wfo\\Mail\\WfoMailProcessor';
    public const EMAIL_LOCALE = 'en_US';

    /**
     * Menu title => screen URL, in display order
     */
    private const WFO_MENU_ITEMS = [
        'My WFO' => 'viewMyWfo',
        'WFO Exceptions' => 'applyException',
        'Requests' => 'viewRequests',
        'Daily Report' => 'dailyReport',
        'Compliance Report' => 'complianceReport',
        'Employee Policies' => 'viewPolicyAssignments',
        'Bulk Assignments' => 'viewBulkAssignments',
        'Schedules' => 'viewSchedules',
        'Needs Setup' => 'viewNeedsSetup',
        'HR Team' => 'viewHrTeam',
    ];
    private const ADMIN_CONFIGURATION_MENU_ITEMS = [
        'WFO Policies' => 'viewWfoPolicies',
        'WFO Settings' => 'viewWfoSettings',
    ];

    /**
     * Ruling A of the assignment rules: the job-title-defaults API was replaced by the rules
     */
    private const REMOVED_DATA_GROUPS = ['apiv2_wfo_job_title_defaults'];

    /**
     * Grants taken back (seeding only ever adds flags): data group => role => keep read. Admin no longer edits
     * the assignment rules or the default policy (WFO HR and WFO Planner do); WFO Policies still reads the default.
     */
    private const REVOKED_GRANTS = [
        'apiv2_wfo_assignment_rules' => ['Admin' => false],
        'apiv2_wfo_default_policy' => ['Admin' => true],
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
        $this->createScheduleUploadTable();
        $this->createScheduleTable();
        $this->addScheduleSourceColumns();
        $this->createClientPostingTable();
        $this->createModuleLogTable();
        $this->createHistoryTable();
        $this->createBulkAssignmentTables();
        $this->createCorrectionTable();
        $this->createEmploymentGapTable();
        $this->createDayResultTable();
        $this->createPeriodResultTable();
        $this->widenResultCodeColumns();
        $this->createAssignmentRuleTable();
        $this->addRuleEmpNumbersColumn();
        $this->createExceptionTable();
        $this->createHometownRequestTable();
        $this->createAttachmentTables();
        $this->createReminderTable();

        $this->seedModule();
        $this->seedUserRoles();
        $this->seedI18nGroup();
        $this->renameChangedLangStrings();
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(__DIR__, self::MODULE);
        $this->seedPermissions();
        $this->revokeGrants();
        $this->removeDataGroups(self::REMOVED_DATA_GROUPS);
        $this->seedMenu();
        $this->seedSettings();
        $this->seedConfig();
        $this->seedPolicies();
        $this->seedEmails();
        $this->convertJobTitleDefaultsToRules();
        $this->clearEmploymentStatusFromRules();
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

    /**
     * One row per saved schedule upload: its scope (location + sub-unit), the effective Monday, the name of the kept
     * file and the result of each row. The root sub-unit means all sub-units.
     */
    private function createScheduleUploadTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::SCHEDULE_UPLOAD_TABLE])) {
            $table = $this->newTable(self::SCHEDULE_UPLOAD_TABLE)
                // Null once the location / sub-unit is deleted: the upload then reads as Replaced
                ->addColumn('location_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('subunit_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('effective_from', Types::DATE_MUTABLE)
                ->addColumn('file_name', Types::STRING, ['Length' => 100])
                // Random UUID, the name of the file in the upload directory
                ->addColumn('stored_name', Types::STRING, ['Length' => 36, 'Fixed' => true])
                ->addColumn('row_count', Types::SMALLINT, ['Default' => 0])
                ->addColumn('saved_count', Types::SMALLINT, ['Default' => 0])
                ->addColumn('failed_count', Types::SMALLINT, ['Default' => 0])
                ->addColumn('rows', Types::JSON);
            $table->addIndex(['location_id', 'subunit_id', 'effective_from'], 'wfo_schedule_upload_scope_from');
            $this->createWithAuditColumns($table);
        }
        $this->relaxScheduleUploadScope();
        $this->addForeignKeys(self::SCHEDULE_UPLOAD_TABLE, array_merge(
            [
                $this->foreignKey('wfo_schedule_upload_location_id', 'location_id', 'ohrm_location', 'id', 'SET NULL'),
                $this->foreignKey('wfo_schedule_upload_subunit_id', 'subunit_id', 'ohrm_subunit', 'id', 'SET NULL'),
            ],
            $this->auditForeignKeys('wfo_schedule_upload')
        ));
    }

    /**
     * An upload table made with NOT NULL scope columns and RESTRICT foreign keys (dev/test databases) is changed to
     * nullable columns and ON DELETE SET NULL; the foreign keys are then added again by the caller
     */
    private function relaxScheduleUploadScope(): void
    {
        $table = self::SCHEDULE_UPLOAD_TABLE;
        foreach (['location_id' => 'wfo_schedule_upload_location_id', 'subunit_id' => 'wfo_schedule_upload_subunit_id'] as $column => $foreignKey) {
            $current = $this->schemaHelper->getTableColumn($table, $column);
            if ($current !== null && $current->getNotnull()) {
                $this->schemaHelper->changeColumn($table, $column, ['Notnull' => false, 'Default' => null]);
            }
            foreach ($this->schemaHelper->getSchemaManager()->listTableForeignKeys($table) as $existing) {
                if (strtolower($existing->getName()) === $foreignKey
                    && strtoupper((string)$existing->getOption('onDelete')) !== 'SET NULL') {
                    $this->schemaHelper->dropForeignKeys($table, [$existing->getName()]);
                }
            }
        }
    }

    /**
     * Where a schedule row came from: an upload, or an edit with a remark. Neither = set up earlier.
     */
    private function addScheduleSourceColumns(): void
    {
        if (!$this->schemaHelper->columnExists(self::SCHEDULE_TABLE, 'upload_id')) {
            $this->schemaHelper->addColumn(
                self::SCHEDULE_TABLE,
                'upload_id',
                Types::INTEGER,
                ['Notnull' => false, 'Default' => null]
            );
        }
        if (!$this->schemaHelper->columnExists(self::SCHEDULE_TABLE, 'remark')) {
            $this->schemaHelper->addColumn(
                self::SCHEDULE_TABLE,
                'remark',
                Types::STRING,
                ['Length' => 255, 'Notnull' => false, 'Default' => null]
            );
        }
        $this->addForeignKeys(self::SCHEDULE_TABLE, [
            $this->foreignKey('wfo_schedule_upload_id', 'upload_id', self::SCHEDULE_UPLOAD_TABLE, 'id', 'SET NULL'),
        ]);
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

    /**
     * A bulk assign run (its filters with the names they had) and the employees it skipped. History entries written
     * by the run carry its id.
     */
    private function createBulkAssignmentTables(): void
    {
        if (!$this->schemaHelper->tableExists([self::BULK_ASSIGNMENT_TABLE])) {
            $this->newTable(self::BULK_ASSIGNMENT_TABLE)
                // NULL = Exempt
                ->addColumn('policy_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('effective_from', Types::DATE_MUTABLE)
                ->addColumn('filters', Types::JSON)
                ->addColumn('assigned_count', Types::INTEGER, ['Default' => 0])
                ->addColumn('skipped_count', Types::INTEGER, ['Default' => 0])
                ->addColumn('created_by', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('created_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id'])
                ->create();
        }
        $this->addForeignKeys(self::BULK_ASSIGNMENT_TABLE, [
            $this->foreignKey('wfo_bulk_assignment_policy_id', 'policy_id', self::POLICY_TABLE, 'id', null),
            $this->foreignKey('wfo_bulk_assignment_created_by', 'created_by', 'ohrm_user', 'id', 'SET NULL'),
        ]);

        if (!$this->schemaHelper->tableExists([self::BULK_ASSIGNMENT_SKIP_TABLE])) {
            $this->newTable(self::BULK_ASSIGNMENT_SKIP_TABLE)
                ->addColumn('bulk_assignment_id', Types::INTEGER)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('reason', Types::STRING, ['Length' => 500])
                ->setPrimaryKey(['id'])
                ->create();
        }
        $this->addForeignKeys(self::BULK_ASSIGNMENT_SKIP_TABLE, [
            $this->foreignKey(
                'wfo_bulk_assignment_skip_bulk_assignment_id',
                'bulk_assignment_id',
                self::BULK_ASSIGNMENT_TABLE,
                'id',
                'CASCADE'
            ),
            $this->employeeForeignKey('wfo_bulk_assignment_skip_emp_number'),
        ]);

        if (!$this->schemaHelper->columnExists(self::HISTORY_TABLE, 'bulk_assignment_id')) {
            $this->schemaHelper->addColumn(
                self::HISTORY_TABLE,
                'bulk_assignment_id',
                Types::INTEGER,
                ['Notnull' => false, 'Default' => null]
            );
        }
        $this->addForeignKeys(self::HISTORY_TABLE, [
            $this->foreignKey(
                'wfo_history_bulk_assignment_id',
                'bulk_assignment_id',
                self::BULK_ASSIGNMENT_TABLE,
                'id',
                'SET NULL'
            ),
        ]);
    }

    private function createCorrectionTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::CORRECTION_TABLE])) {
            $table = $this->newTable(self::CORRECTION_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('date', Types::DATE_MUTABLE)
                ->addColumn('present', Types::BOOLEAN, ['Default' => false])
                ->addColumn('reason', Types::STRING, ['Length' => 255]);
            $table->addUniqueIndex(['emp_number', 'date'], 'wfo_correction_emp_date');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::CORRECTION_TABLE, array_merge(
            [$this->employeeForeignKey('wfo_correction_emp_number')],
            $this->auditForeignKeys('wfo_correction')
        ));
    }

    private function createEmploymentGapTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::EMPLOYMENT_GAP_TABLE])) {
            $table = $this->newTable(self::EMPLOYMENT_GAP_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('terminated_on', Types::DATE_MUTABLE)
                // NULL = still terminated
                ->addColumn('reactivated_on', Types::DATE_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->setPrimaryKey(['id']);
            $table->addIndex(['emp_number'], 'wfo_employment_gap_emp_number');
            $table->create();
        }
        $this->addForeignKeys(self::EMPLOYMENT_GAP_TABLE, [$this->employeeForeignKey('wfo_employment_gap_emp_number')]);
    }

    /**
     * One row per expected or present day, written by the evaluation. The snapshot columns have no foreign key
     */
    private function createDayResultTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::DAY_RESULT_TABLE])) {
            $table = $this->newTable(self::DAY_RESULT_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('date', Types::DATE_MUTABLE)
                ->addColumn('policy_version_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('expected', Types::STRING, ['Length' => 16])
                ->addColumn('makeup_named', Types::BOOLEAN, ['Default' => false])
                ->addColumn('status', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                ->addColumn('reason', Types::STRING, [
                    'Length' => self::RESULT_CODE_LENGTH,
                    'Notnull' => false,
                    'Default' => null,
                ])
                ->addColumn('present_source', Types::STRING, ['Length' => 16, 'Notnull' => false, 'Default' => null])
                ->addColumn('web_punch_only', Types::BOOLEAN, ['Default' => false])
                ->addColumn('device_in', Types::TIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('device_out', Types::TIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('makeup_day', Types::DATE_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('makeup_for', Types::DATE_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('window_end', Types::DATE_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('flag_no_approval', Types::BOOLEAN, ['Default' => false])
                ->addColumn('is_final', Types::BOOLEAN, ['Default' => false])
                ->addColumn('location_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('subunit_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('job_title_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('evaluated_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id']);
            $table->addUniqueIndex(['emp_number', 'date'], 'wfo_day_result_emp_date');
            $table->addIndex(['date', 'status'], 'wfo_day_result_date_status');
            $table->addIndex(['date', 'location_id'], 'wfo_day_result_date_location');
            $table->create();
        }
        $this->addForeignKeys(self::DAY_RESULT_TABLE, [
            $this->employeeForeignKey('wfo_day_result_emp_number'),
            $this->foreignKey(
                'wfo_day_result_policy_version_id',
                'policy_version_id',
                self::POLICY_VERSION_TABLE,
                'id',
                'SET NULL'
            ),
        ]);
    }

    /**
     * One row per employee per period, written by the evaluation. The snapshot columns have no foreign key
     */
    private function createPeriodResultTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::PERIOD_RESULT_TABLE])) {
            $table = $this->newTable(self::PERIOD_RESULT_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('period_start', Types::DATE_MUTABLE)
                ->addColumn('period_end', Types::DATE_MUTABLE)
                ->addColumn('policy_version_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('required', Types::INTEGER, ['Default' => 0])
                ->addColumn('achieved', Types::INTEGER, ['Default' => 0])
                ->addColumn('excused', Types::INTEGER, ['Default' => 0])
                ->addColumn('made_up', Types::INTEGER, ['Default' => 0])
                ->addColumn('open_misses', Types::INTEGER, ['Default' => 0])
                ->addColumn('violations', Types::INTEGER, ['Default' => 0])
                ->addColumn('no_approval_flags', Types::INTEGER, ['Default' => 0])
                // BLOCK policies only
                ->addColumn('coverage', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('pace', Types::STRING, ['Length' => 16, 'Notnull' => false, 'Default' => null])
                ->addColumn('status', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                ->addColumn('is_final', Types::BOOLEAN, ['Default' => false])
                ->addColumn('location_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('subunit_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('job_title_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('evaluated_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id']);
            $table->addUniqueIndex(['emp_number', 'period_start'], 'wfo_period_result_emp_period');
            $table->addIndex(['period_start', 'status'], 'wfo_period_result_period_status');
            $table->create();
        }
        $this->addForeignKeys(self::PERIOD_RESULT_TABLE, [
            $this->employeeForeignKey('wfo_period_result_emp_number'),
            $this->foreignKey(
                'wfo_period_result_policy_version_id',
                'policy_version_id',
                self::POLICY_VERSION_TABLE,
                'id',
                'SET NULL'
            ),
        ]);
    }

    /**
     * Ruling E: installed systems got 16-character status and reason columns, too short for NO_PRESENCE_SOURCE
     */
    private function widenResultCodeColumns(): void
    {
        $columns = [
            [self::DAY_RESULT_TABLE, 'status'],
            [self::DAY_RESULT_TABLE, 'reason'],
            [self::PERIOD_RESULT_TABLE, 'status'],
        ];
        foreach ($columns as [$table, $column]) {
            if ($this->schemaHelper->getTableColumn($table, $column)->getLength() < self::RESULT_CODE_LENGTH) {
                $this->schemaHelper->changeColumn($table, $column, ['Length' => self::RESULT_CODE_LENGTH]);
            }
        }
    }

    /**
     * NULL = an organisation rule; a JSON list of employee numbers = a rule naming those employees
     */
    private function addRuleEmpNumbersColumn(): void
    {
        if (!$this->schemaHelper->columnExists(self::ASSIGNMENT_RULE_TABLE, 'emp_numbers')) {
            $this->schemaHelper->addColumn(
                self::ASSIGNMENT_RULE_TABLE,
                'emp_numbers',
                Types::JSON,
                ['Notnull' => false, 'Default' => null]
            );
        }
    }

    /**
     * Id lists are JSON arrays of ints; an empty list means "any"
     */
    private function createAssignmentRuleTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::ASSIGNMENT_RULE_TABLE])) {
            $table = $this->newTable(self::ASSIGNMENT_RULE_TABLE)
                ->addColumn('sort_order', Types::INTEGER)
                // NULL = Exempt
                ->addColumn('policy_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('subunit_ids', Types::JSON)
                ->addColumn('include_children', Types::BOOLEAN, ['Default' => true])
                ->addColumn('job_title_mode', Types::STRING, ['Length' => 16])
                ->addColumn('job_title_ids', Types::JSON)
                ->addColumn('location_ids', Types::JSON)
                ->addColumn('emp_status_ids', Types::JSON);
            $table->addIndex(['sort_order'], 'wfo_assignment_rule_sort_order');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::ASSIGNMENT_RULE_TABLE, array_merge(
            [$this->foreignKey('wfo_assignment_rule_policy_id', 'policy_id', self::POLICY_TABLE, 'id', null)],
            $this->auditForeignKeys('wfo_assignment_rule')
        ));
    }

    /**
     * Exceptions (FR-7): one day each; status, category and decision as in technical spec 4.3
     */
    private function createExceptionTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::EXCEPTION_TABLE])) {
            $table = $this->newTable(self::EXCEPTION_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('date', Types::DATE_MUTABLE)
                ->addColumn('category', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                ->addColumn('reason', Types::STRING, ['Length' => 1000])
                ->addColumn('makeup_date', Types::DATE_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('status', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                ->addColumn('cancel_reason', Types::STRING, ['Length' => 1000, 'Notnull' => false, 'Default' => null])
                ->addColumn('raised_by_hr', Types::BOOLEAN, ['Default' => false])
                ->addColumn('decided_by', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('decided_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('decision_comment', Types::STRING, [
                    'Length' => 1000,
                    'Notnull' => false,
                    'Default' => null,
                ]);
            $table->addIndex(['emp_number', 'date'], 'wfo_exception_emp_date');
            $table->addIndex(['status'], 'wfo_exception_status');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::EXCEPTION_TABLE, array_merge(
            [
                $this->employeeForeignKey('wfo_exception_emp_number'),
                $this->foreignKey('wfo_exception_decided_by', 'decided_by', 'ohrm_user', 'id', 'SET NULL'),
            ],
            $this->auditForeignKeys('wfo_exception')
        ));
    }

    /**
     * Home-town period requests (FR-8): from_date/to_date are in force, requested_* as applied for
     */
    private function createHometownRequestTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::HOMETOWN_TABLE])) {
            $table = $this->newTable(self::HOMETOWN_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('requested_from', Types::DATE_MUTABLE)
                ->addColumn('requested_to', Types::DATE_MUTABLE)
                ->addColumn('from_date', Types::DATE_MUTABLE)
                ->addColumn('to_date', Types::DATE_MUTABLE)
                ->addColumn('home_town', Types::STRING, ['Length' => 100])
                ->addColumn('reason', Types::TEXT)
                ->addColumn('status', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                ->addColumn('source', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                // emp numbers of the managers HR consulted
                ->addColumn('consulted', Types::JSON, ['Notnull' => false, 'Default' => null])
                ->addColumn('decision_comment', Types::TEXT, ['Notnull' => false, 'Default' => null])
                ->addColumn('decided_by', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('decided_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('cancelled_by', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // UTC
                ->addColumn('cancelled_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null]);
            $table->addIndex(['emp_number', 'from_date'], 'wfo_hometown_emp_from');
            $table->addIndex(['status'], 'wfo_hometown_status');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::HOMETOWN_TABLE, array_merge(
            [
                $this->employeeForeignKey('wfo_hometown_emp_number'),
                $this->foreignKey('wfo_hometown_decided_by', 'decided_by', 'ohrm_user', 'id', 'SET NULL'),
                $this->foreignKey('wfo_hometown_cancelled_by', 'cancelled_by', 'ohrm_user', 'id', 'SET NULL'),
            ],
            $this->auditForeignKeys('wfo_hometown')
        ));

        // what the PM and/or DM said (HR's working notes, hidden from the employee)
        if (!$this->schemaHelper->columnExists(self::HOMETOWN_TABLE, 'manager_comments')) {
            $this->schemaHelper->addColumn(
                self::HOMETOWN_TABLE,
                'manager_comments',
                Types::TEXT,
                ['Notnull' => false, 'Default' => null]
            );
        }

        // the send-back thread: HR notes and the applicant's replies
        if (!$this->schemaHelper->tableExists([self::HOMETOWN_NOTE_TABLE])) {
            $table = $this->newTable(self::HOMETOWN_NOTE_TABLE)
                ->addColumn('request_id', Types::INTEGER)
                ->addColumn('author_emp_number', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                // HR_NOTE or REPLY
                ->addColumn('kind', Types::STRING, ['Length' => 16])
                ->addColumn('note', Types::TEXT)
                // UTC
                ->addColumn('created_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id']);
            $table->addIndex(['request_id', 'created_at'], 'wfo_hometown_note_request_created');
            $table->create();
        }
        $this->addForeignKeys(self::HOMETOWN_NOTE_TABLE, [
            $this->foreignKey('wfo_hometown_note_request_id', 'request_id', self::HOMETOWN_TABLE, 'id', 'CASCADE'),
            $this->foreignKey(
                'wfo_hometown_note_author',
                'author_emp_number',
                'hs_hr_employee',
                'emp_number',
                'SET NULL'
            ),
        ]);
    }

    /**
     * Files of exceptions and home-town requests, stored like ohrm_claim_attachment (NFR-10), and who read them
     */
    private function createAttachmentTables(): void
    {
        if (!$this->schemaHelper->tableExists([self::ATTACHMENT_TABLE])) {
            $table = $this->newTable(self::ATTACHMENT_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('owner_type', Types::STRING, ['Length' => self::RESULT_CODE_LENGTH])
                ->addColumn('owner_id', Types::INTEGER)
                ->addColumn('file_name', Types::STRING, ['Length' => 100])
                // from finfo, never the client's
                ->addColumn('file_type', Types::STRING, ['Length' => 100])
                ->addColumn('file_size', Types::INTEGER)
                ->addColumn('content', Types::BLOB, ['Length' => 4294967295]);
            $table->addIndex(['owner_type', 'owner_id'], 'wfo_attachment_owner');
            $this->createWithAuditColumns($table);
        }
        $this->addForeignKeys(self::ATTACHMENT_TABLE, array_merge(
            [$this->employeeForeignKey('wfo_attachment_emp_number')],
            $this->auditForeignKeys('wfo_attachment')
        ));

        if (!$this->schemaHelper->tableExists([self::ATTACHMENT_ACCESS_TABLE])) {
            $this->newTable(self::ATTACHMENT_ACCESS_TABLE)
                ->addColumn('attachment_id', Types::INTEGER)
                ->addColumn('user_id', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('action', Types::STRING, ['Length' => 16])
                // UTC
                ->addColumn('accessed_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id'])
                ->create();
        }
        $this->addForeignKeys(self::ATTACHMENT_ACCESS_TABLE, [
            $this->foreignKey(
                'wfo_attachment_access_attachment_id',
                'attachment_id',
                self::ATTACHMENT_TABLE,
                'id',
                'CASCADE'
            ),
            $this->foreignKey('wfo_attachment_access_user_id', 'user_id', 'ohrm_user', 'id', 'SET NULL'),
        ]);
    }

    /**
     * One make-up reminder per miss (FR-10.3, T-R36)
     */
    private function createReminderTable(): void
    {
        if (!$this->schemaHelper->tableExists([self::REMINDER_TABLE])) {
            $table = $this->newTable(self::REMINDER_TABLE)
                ->addColumn('emp_number', Types::INTEGER)
                ->addColumn('miss_date', Types::DATE_MUTABLE)
                // UTC
                ->addColumn('sent_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id']);
            $table->addUniqueIndex(['emp_number', 'miss_date'], 'wfo_reminder_emp_miss_date');
            $table->create();
        }
        $this->addForeignKeys(self::REMINDER_TABLE, [$this->employeeForeignKey('wfo_reminder_emp_number')]);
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
        foreach ([self::ROLE_HR => 'WFO HR', self::ROLE_VIEWER => 'WFO Viewer', self::ROLE_PLANNER => 'WFO Planner'] as $name => $displayName) {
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
    /**
     * LangStringHelper finds a string by its value, so a changed label would be added as a second row with the same
     * unit id. Update the existing row's value instead; its translations stay linked. Also removes such duplicates
     * left by an earlier run.
     */
    private function renameChangedLangStrings(): void
    {
        $groupId = $this->connection->fetchOne('SELECT id FROM ohrm_i18n_group WHERE name = ?', [self::MODULE]);
        if ($groupId === false) {
            return;
        }
        // Rows added by such a rename before this fix: keep the oldest row of each unit (its translations cascade)
        $this->connection->executeStatement(
            'DELETE newer FROM ohrm_i18n_lang_string newer
             JOIN ohrm_i18n_lang_string older
               ON older.group_id = newer.group_id AND older.unit_id = newer.unit_id AND older.id < newer.id
             WHERE newer.group_id = :groupId',
            ['groupId' => $groupId]
        );
        $langStrings = Yaml::parseFile(__DIR__ . '/lang-string/' . self::MODULE . '.yaml')['langStrings'];
        foreach ($langStrings as $langString) {
            $this->connection->executeStatement(
                'UPDATE ohrm_i18n_lang_string SET value = :value
                 WHERE group_id = :groupId AND unit_id = :unitId AND value <> :value',
                ['value' => $langString['value'], 'groupId' => $groupId, 'unitId' => $langString['unitId']]
            );
        }
    }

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

    private function revokeGrants(): void
    {
        foreach (self::REVOKED_GRANTS as $dataGroup => $roles) {
            foreach ($roles as $role => $keepRead) {
                $where = ' WHERE data_group_id = (SELECT id FROM ohrm_data_group WHERE name = :dataGroup)'
                    . ' AND user_role_id = (SELECT id FROM ohrm_user_role WHERE name = :role)';
                $this->connection->executeStatement(
                    $keepRead
                        ? 'UPDATE ohrm_user_role_data_group SET can_create = 0, can_update = 0, can_delete = 0' . $where
                        : 'DELETE FROM ohrm_user_role_data_group' . $where,
                    ['dataGroup' => $dataGroup, 'role' => $role]
                );
            }
        }
    }

    /**
     * Checked per entry, so data groups, screens and role permissions added to the yaml files later are
     * inserted on the next run. Each entry is inserted in its own transaction.
     */
    private function seedPermissions(): void
    {
        foreach (Yaml::parseFile(__DIR__ . '/permission/api.yaml') as $name => $definition) {
            $api = Api::createFromArray($name, $definition);
            $this->connection->transactional(function () use ($api) {
                $this->seedApiPermission($api);
            });
        }
        foreach (Yaml::parseFile(__DIR__ . '/permission/screen.yaml') as $name => $definition) {
            $screen = Screen::createFromArray($name, $definition);
            $this->connection->transactional(function () use ($screen) {
                $this->seedScreen($screen);
            });
        }
    }

    /**
     * Data groups of APIs that were removed, with their API and role permissions
     * @param string[] $names
     */
    private function removeDataGroups(array $names): void
    {
        foreach ($names as $name) {
            $this->connection->transactional(function () use ($name) {
                $dataGroupId = $this->connection->fetchOne('SELECT id FROM ohrm_data_group WHERE name = ?', [$name]);
                if ($dataGroupId === false) {
                    return;
                }
                foreach (['ohrm_user_role_data_group', 'ohrm_api_permission'] as $table) {
                    $this->connection->delete($table, ['data_group_id' => $dataGroupId]);
                }
                $this->connection->delete('ohrm_data_group', ['id' => $dataGroupId]);
            });
        }
    }

    private function seedApiPermission(Api $api): void
    {
        if (!$this->dataGroupExists($api->getName())) {
            $this->connection->createQueryBuilder()
                ->insert('ohrm_data_group')
                ->values([
                    'name' => ':name',
                    'description' => ':description',
                    'can_read' => ':read',
                    'can_create' => ':create',
                    'can_update' => ':update',
                    'can_delete' => ':delete',
                ])
                ->setParameter('name', $api->getName())
                ->setParameter('description', $api->getDescription())
                ->setParameter('read', $api->getAllowed()->canRead(), ParameterType::BOOLEAN)
                ->setParameter('create', $api->getAllowed()->canCreate(), ParameterType::BOOLEAN)
                ->setParameter('update', $api->getAllowed()->canUpdate(), ParameterType::BOOLEAN)
                ->setParameter('delete', $api->getAllowed()->canDelete(), ParameterType::BOOLEAN)
                ->executeStatement();
        }
        $dataGroupId = $this->dataGroupHelper->getDataGroupIdByName($api->getName());
        $apiPermissionExists = $this->connection->createQueryBuilder()
            ->select('apiPermission.id')
            ->from('ohrm_api_permission', 'apiPermission')
            ->where('apiPermission.api_name = :api')
            ->setParameter('api', $api->getApi())
            ->executeQuery()
            ->fetchOne() !== false;
        if (!$apiPermissionExists) {
            $this->connection->createQueryBuilder()
                ->insert('ohrm_api_permission')
                ->values(['api_name' => ':api', 'module_id' => ':moduleId', 'data_group_id' => ':dataGroupId'])
                ->setParameter('api', $api->getApi())
                ->setParameter('moduleId', $this->dataGroupHelper->getModuleIdByName($api->getModule()))
                ->setParameter('dataGroupId', $dataGroupId)
                ->executeStatement();
        }
        foreach ($api->getPermissions() as $permission) {
            $userRoleId = $this->dataGroupHelper->getUserRoleIdByName($permission->getUserRole());
            $existingId = $this->connection->createQueryBuilder()
                ->select('permission.id')
                ->from('ohrm_user_role_data_group', 'permission')
                ->where('permission.data_group_id = :dataGroupId')
                ->setParameter('dataGroupId', $dataGroupId)
                ->andWhere('permission.user_role_id = :userRoleId')
                ->setParameter('userRoleId', $userRoleId)
                ->executeQuery()
                ->fetchOne();
            if ($existingId !== false) {
                // A grant added to the yaml later reaches installed systems; flags are only ever added here
                $this->connection->executeStatement(
                    'UPDATE ohrm_user_role_data_group
                     SET can_read = can_read OR :read, can_create = can_create OR :create,
                         can_update = can_update OR :update, can_delete = can_delete OR :delete
                     WHERE id = :id',
                    [
                        'read' => $permission->canRead(),
                        'create' => $permission->canCreate(),
                        'update' => $permission->canUpdate(),
                        'delete' => $permission->canDelete(),
                        'id' => $existingId,
                    ],
                    [
                        'read' => ParameterType::BOOLEAN,
                        'create' => ParameterType::BOOLEAN,
                        'update' => ParameterType::BOOLEAN,
                        'delete' => ParameterType::BOOLEAN,
                    ]
                );
            } else {
                $this->dataGroupHelper->addDataGroupPermissions(
                    $api->getName(),
                    $permission->getUserRole(),
                    $permission->canRead(),
                    $permission->canCreate(),
                    $permission->canUpdate(),
                    $permission->canDelete(),
                    $permission->isSelf()
                );
            }
        }
    }

    private function seedScreen(Screen $screen): void
    {
        $screenId = $this->findScreenId($screen->getUrl());
        if ($screenId === false) {
            $this->connection->createQueryBuilder()
                ->insert('ohrm_screen')
                ->values([
                    'name' => ':name',
                    'module_id' => ':moduleId',
                    'action_url' => ':url',
                    'menu_configurator' => ':menuConfigurator',
                ])
                ->setParameter('name', $screen->getName())
                ->setParameter('moduleId', $this->dataGroupHelper->getModuleIdByName($screen->getModule()))
                ->setParameter('url', $screen->getUrl())
                ->setParameter('menuConfigurator', $screen->getMenuConfigurator())
                ->executeStatement();
            $screenId = $this->findScreenId($screen->getUrl());
        }
        foreach ($screen->getPermissions() as $permission) {
            $userRoleId = $this->dataGroupHelper->getUserRoleIdByName($permission->getUserRole());
            $exists = $this->connection->createQueryBuilder()
                ->select('permission.screen_id')
                ->from('ohrm_user_role_screen', 'permission')
                ->where('permission.screen_id = :screenId')
                ->setParameter('screenId', $screenId)
                ->andWhere('permission.user_role_id = :userRoleId')
                ->setParameter('userRoleId', $userRoleId)
                ->executeQuery()
                ->fetchOne() !== false;
            if ($exists) {
                continue;
            }
            $this->connection->createQueryBuilder()
                ->insert('ohrm_user_role_screen')
                ->values([
                    'screen_id' => ':screenId',
                    'user_role_id' => ':userRoleId',
                    'can_read' => ':read',
                    'can_create' => ':create',
                    'can_update' => ':update',
                    'can_delete' => ':delete',
                ])
                ->setParameter('screenId', $screenId)
                ->setParameter('userRoleId', $userRoleId)
                ->setParameter('read', $permission->canRead(), ParameterType::BOOLEAN)
                ->setParameter('create', $permission->canCreate(), ParameterType::BOOLEAN)
                ->setParameter('update', $permission->canUpdate(), ParameterType::BOOLEAN)
                ->setParameter('delete', $permission->canDelete(), ParameterType::BOOLEAN)
                ->executeStatement();
        }
    }

    private function seedMenu(): void
    {
        $wfoMenuId = $this->findMenuId('WFO', null, 1);
        if ($wfoMenuId === false) {
            $this->insertMenuItem('WFO', self::MY_WFO_SCREEN_URL, null, 1, 350, '{"icon":"briefcase"}');
            $wfoMenuId = $this->findMenuId('WFO', null, 1);
        }
        $orderHint = 100;
        foreach (self::WFO_MENU_ITEMS as $title => $url) {
            // Found by screen, so an item whose title changed is renamed rather than added again
            $menuId = $this->findChildMenuIdByScreen($wfoMenuId, $url);
            if ($menuId === false) {
                $this->insertMenuItem($title, $url, $wfoMenuId, 2, $orderHint, null);
            } else {
                // Keeps the display order when an item is added between existing ones
                $this->connection->createQueryBuilder()
                    ->update('ohrm_menu_item')
                    ->set('menu_title', ':title')
                    ->set('order_hint', ':orderHint')
                    ->where('id = :id')
                    ->setParameter('title', $title)
                    ->setParameter('orderHint', $orderHint)
                    ->setParameter('id', $menuId)
                    ->executeStatement();
            }
            $orderHint += 100;
        }

        $adminMenuId = $this->findMenuId('Admin', null, 1);
        $configurationMenuId = $adminMenuId === false ? false : $this->findMenuId('Configuration', $adminMenuId, 2);
        if ($configurationMenuId === false) {
            throw new RuntimeException('Menu item Admin > Configuration not found');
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
     * ohrm_email by name, then its processor and its en_US template per recipient role, each when missing. Public
     * so the mail tests can seed them after other suites truncate the email tables
     */
    public function seedEmails(): void
    {
        foreach (self::EMAILS as $name => $templates) {
            $emailId = $this->connection->fetchOne('SELECT id FROM ohrm_email WHERE name = ?', [$name]);
            if ($emailId === false) {
                $this->connection->insert('ohrm_email', ['name' => $name]);
                $emailId = $this->connection->lastInsertId();
            }
            $hasProcessor = $this->connection->fetchOne(
                'SELECT id FROM ohrm_email_processor WHERE email_id = ?',
                [$emailId]
            ) !== false;
            if (!$hasProcessor) {
                $this->connection->insert('ohrm_email_processor', [
                    'email_id' => $emailId,
                    'class_name' => self::EMAIL_PROCESSOR,
                ]);
            }
            foreach ($templates as $recipientRole => [$subject, $body]) {
                $hasTemplate = $this->connection->fetchOne(
                    'SELECT id FROM ohrm_email_template WHERE email_id = ? AND locale = ? AND recipient_role = ?',
                    [$emailId, self::EMAIL_LOCALE, $recipientRole]
                ) !== false;
                if (!$hasTemplate) {
                    $this->connection->insert('ohrm_email_template', [
                        'email_id' => $emailId,
                        'locale' => self::EMAIL_LOCALE,
                        'performer_role' => null,
                        'recipient_role' => $recipientRole,
                        'subject' => $subject,
                        'body' => $body,
                    ]);
                }
            }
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
     * Once: each policy's job-title defaults become one rule `ONLY [titles] -> policy`, in policy-name order, after any
     * existing rules. The defaults table is kept, no longer read, for rollback. Its policy_id is NOT NULL, so there are
     * no Exempt defaults to convert.
     */
    private function convertJobTitleDefaultsToRules(): void
    {
        $this->connection->transactional(function () {
            $migrated = $this->connection->fetchOne(
                'SELECT name FROM hs_hr_config WHERE name = ? FOR UPDATE',
                [self::CONFIG_ASSIGNMENT_RULES_MIGRATED]
            );
            if ($migrated !== false) {
                return;
            }
            $defaults = $this->connection->fetchAllAssociative(
                'SELECT jtd.policy_id, jtd.job_title_id FROM ' . self::JOB_TITLE_DEFAULT_TABLE . ' jtd'
                . ' JOIN ' . self::POLICY_TABLE . ' policy ON policy.id = jtd.policy_id'
                . ' ORDER BY policy.name, policy.id, jtd.job_title_id'
            );
            $jobTitlesByPolicy = [];
            foreach ($defaults as $default) {
                $jobTitlesByPolicy[(int)$default['policy_id']][] = (int)$default['job_title_id'];
            }
            $sortOrder = (int)$this->connection->fetchOne(
                'SELECT COALESCE(MAX(sort_order), 0) FROM ' . self::ASSIGNMENT_RULE_TABLE
            );
            foreach ($jobTitlesByPolicy as $policyId => $jobTitleIds) {
                $this->connection->insert(self::ASSIGNMENT_RULE_TABLE, [
                    'sort_order' => ++$sortOrder,
                    'policy_id' => $policyId,
                    'subunit_ids' => '[]',
                    'include_children' => 1,
                    'job_title_mode' => 'ONLY',
                    'job_title_ids' => json_encode($jobTitleIds),
                    'location_ids' => '[]',
                    'emp_status_ids' => '[]',
                    'created_at' => $this->nowUtc(),
                ]);
            }
            $this->connection->insert(
                'hs_hr_config',
                ['name' => self::CONFIG_ASSIGNMENT_RULES_MIGRATED, 'value' => '1']
            );
        });
    }

    /**
     * Employment status is no longer a rule criterion: rules match current employees whatever their status. Nothing
     * writes the column any more, so clearing it on every apply is the same as clearing it once. The column is kept
     * for rollback.
     */
    private function clearEmploymentStatusFromRules(): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . self::ASSIGNMENT_RULE_TABLE . " SET emp_status_ids = '[]' WHERE emp_status_ids <> '[]'"
        );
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
     * @param int|string $parentId
     * @return int|string|false
     */
    private function findChildMenuIdByScreen($parentId, string $screenUrl)
    {
        return $this->connection->createQueryBuilder()
            ->select('menuItem.id')
            ->from('ohrm_menu_item', 'menuItem')
            ->where('menuItem.parent_id = :parentId')
            ->setParameter('parentId', $parentId)
            ->andWhere('menuItem.screen_id = :screenId')
            ->setParameter('screenId', $this->findScreenId($screenUrl))
            ->executeQuery()
            ->fetchOne();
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
