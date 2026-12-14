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

namespace OrangeHRM\Installer\Migration\Fork\JobTitleSubunits;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;

/**
 * Fork patch (job title sub-units): the job title to sub-unit table and lang strings, each piece checked on its own,
 * so it is safe to run again after a partial failure (MySQL DDL is not transactional). Used by the installer
 * migration and by `bin/console orangehrm:admin:job-title-subunits-schema`. See docs/fork-job-title-subunits.md
 */
class SchemaUpdate
{
    public const TABLE = 'ohrm_job_title_subunit';
    public const UNIQUE_INDEX = 'job_title_subunit_unique';
    public const JOB_TITLE_FOREIGN_KEY = 'job_title_subunit_job_title_id';
    public const SUBUNIT_FOREIGN_KEY = 'job_title_subunit_subunit_id';

    private Connection $connection;
    private SchemaHelper $schemaHelper;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->schemaHelper = new SchemaHelper($connection);
    }

    public function apply(): void
    {
        if (!$this->schemaHelper->tableExists([self::TABLE])) {
            $this->schemaHelper->createTable(self::TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Notnull' => true])
                ->addColumn('job_title_id', Types::INTEGER, ['Notnull' => true])
                ->addColumn('subunit_id', Types::INTEGER, ['Notnull' => true])
                ->setPrimaryKey(['id'])
                ->addUniqueIndex(['job_title_id', 'subunit_id'], self::UNIQUE_INDEX)
                ->create();
        }

        $table = $this->connection->createSchemaManager()->introspectTable(self::TABLE);
        if (!$table->hasForeignKey(self::JOB_TITLE_FOREIGN_KEY)) {
            $this->schemaHelper->addForeignKey(
                self::TABLE,
                new ForeignKeyConstraint(
                    ['job_title_id'],
                    'ohrm_job_title',
                    ['id'],
                    self::JOB_TITLE_FOREIGN_KEY,
                    ['onDelete' => 'CASCADE']
                )
            );
        }
        if (!$table->hasForeignKey(self::SUBUNIT_FOREIGN_KEY)) {
            $this->schemaHelper->addForeignKey(
                self::TABLE,
                new ForeignKeyConstraint(
                    ['subunit_id'],
                    'ohrm_subunit',
                    ['id'],
                    self::SUBUNIT_FOREIGN_KEY,
                    ['onDelete' => 'CASCADE']
                )
            );
        }

        $langStringHelper = new LangStringHelper($this->connection);
        $langStringHelper->insertOrUpdateLangStrings(__DIR__, 'admin');
        $langStringHelper->insertOrUpdateLangStrings(__DIR__, 'pim');
    }
}
