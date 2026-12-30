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

namespace OrangeHRM\Installer\Migration\Fork\Webhooks;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Types\Types;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;
use OrangeHRM\Installer\Util\V1\LangStringHelper;
use OrangeHRM\Installer\Util\V1\SchemaHelper;

/**
 * Fork patch (webhooks): tables, the allowlist setting, API permissions, screens, menu and lang
 * strings. Every piece is added only when missing, so it is safe to run repeatedly.
 */
class SchemaUpdate
{
    public const WEBHOOK_TABLE = 'ohrm_webhook';
    public const DELIVERY_TABLE = 'ohrm_webhook_delivery';
    public const DELIVERY_FOREIGN_KEY = 'webhook_delivery_webhook_id';
    public const DELIVERY_DUE_INDEX = 'webhook_delivery_status_next_attempt';
    public const DELIVERY_WEBHOOK_INDEX = 'webhook_delivery_webhook_created';
    public const ALLOWLIST_KEY = 'webhook.allowed_hosts';
    public const API_DATA_GROUP = 'apiv2_admin_webhooks';
    public const LIST_SCREEN_URL = 'viewWebhooks';
    public const MENU_TITLE = 'Webhooks';

    /** webhook unit id => [the core value it took, core group, core unit id] */
    private const TAKEN_LANG_STRINGS = [
        'webhook_generate_secret' => ['Generate', 'general', 'generate'],
        'webhook_status_failed' => ['Failed', 'general', 'failed'],
        'webhook_event' => ['Event', 'claim', 'event'],
        'webhook_events' => ['Events', 'claim', 'events'],
        'webhook_send_test' => ['Send Test', 'admin', 'send_test'],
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
        $this->createTables();
        if ($this->getConfigValue(self::ALLOWLIST_KEY) === null) {
            $this->connection->createQueryBuilder()
                ->insert('hs_hr_config')
                ->values(['name' => ':name', 'value' => ':value'])
                ->setParameter('name', self::ALLOWLIST_KEY)
                ->setParameter('value', '')
                ->executeStatement();
        }
        $this->giveBackTakenLangStrings();
        (new LangStringHelper($this->connection))->insertOrUpdateLangStrings(__DIR__, 'admin');
        $this->seedPermissions();
        $this->seedMenu();
    }

    /**
     * The webhook lang strings once had the same values as five core ones, and LangStringHelper finds a row by its
     * value, so installing them took the core rows over (general.generate, general.failed, claim.event,
     * claim.events, admin.send_test went missing). Give each taken row back to its core group and unit id; if the
     * core row exists again, drop the taken one. The webhook strings, now with their own values, are then added.
     */
    private function giveBackTakenLangStrings(): void
    {
        foreach (self::TAKEN_LANG_STRINGS as $webhookUnitId => [$value, $coreGroup, $coreUnitId]) {
            $takenId = $this->connection->fetchOne(
                'SELECT id FROM ohrm_i18n_lang_string WHERE unit_id = ? AND value = ?',
                [$webhookUnitId, $value]
            );
            if ($takenId === false) {
                continue;
            }
            $coreGroupId = $this->connection->fetchOne('SELECT id FROM ohrm_i18n_group WHERE name = ?', [$coreGroup]);
            $coreExists = $this->connection->fetchOne(
                'SELECT id FROM ohrm_i18n_lang_string WHERE group_id = ? AND unit_id = ?',
                [$coreGroupId, $coreUnitId]
            );
            if ($coreGroupId === false || $coreExists !== false) {
                $this->connection->executeStatement(
                    'DELETE FROM ohrm_i18n_translate WHERE lang_string_id = ?',
                    [$takenId]
                );
                $this->connection->executeStatement('DELETE FROM ohrm_i18n_lang_string WHERE id = ?', [$takenId]);
                continue;
            }
            $this->connection->executeStatement(
                'UPDATE ohrm_i18n_lang_string SET group_id = ?, unit_id = ? WHERE id = ?',
                [$coreGroupId, $coreUnitId, $takenId]
            );
        }
    }

    private function createTables(): void
    {
        if (!$this->schemaHelper->tableExists([self::WEBHOOK_TABLE])) {
            $this->schemaHelper->createTable(self::WEBHOOK_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Unsigned' => true])
                ->addColumn('name', Types::STRING, ['Length' => 100])
                ->addColumn('url', Types::STRING, ['Length' => 2000])
                ->addColumn('secret_header', Types::STRING, ['Length' => 64])
                ->addColumn('secret', Types::STRING, ['Length' => 1024])
                ->addColumn('events', Types::TEXT)
                ->addColumn('enabled', Types::BOOLEAN, ['Default' => true])
                ->addColumn('created_at', Types::DATETIME_MUTABLE)
                ->addColumn('updated_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id'])
                ->addUniqueIndex(['name'], 'webhook_name')
                ->create();
        }
        if (!$this->schemaHelper->tableExists([self::DELIVERY_TABLE])) {
            $this->schemaHelper->createTable(self::DELIVERY_TABLE)
                ->addColumn('id', Types::INTEGER, ['Autoincrement' => true, 'Unsigned' => true])
                ->addColumn('webhook_id', Types::INTEGER, ['Unsigned' => true])
                ->addColumn('event_id', Types::STRING, ['Length' => 36])
                ->addColumn('event_type', Types::STRING, ['Length' => 64])
                ->addColumn('payload', Types::TEXT)
                ->addColumn('status', Types::STRING, ['Length' => 16])
                ->addColumn('attempts', Types::INTEGER, ['Default' => 0])
                ->addColumn('next_attempt_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('last_attempt_at', Types::DATETIME_MUTABLE, ['Notnull' => false, 'Default' => null])
                ->addColumn('response_code', Types::INTEGER, ['Notnull' => false, 'Default' => null])
                ->addColumn('error', Types::STRING, ['Length' => 1000, 'Notnull' => false, 'Default' => null])
                ->addColumn('created_at', Types::DATETIME_MUTABLE)
                ->setPrimaryKey(['id'])
                ->addIndex(['status', 'next_attempt_at'], self::DELIVERY_DUE_INDEX)
                ->addIndex(['webhook_id', 'created_at'], self::DELIVERY_WEBHOOK_INDEX)
                ->create();
        }
        foreach ($this->schemaHelper->getSchemaManager()->listTableForeignKeys(self::DELIVERY_TABLE) as $foreignKey) {
            if ($foreignKey->getName() === self::DELIVERY_FOREIGN_KEY) {
                return;
            }
        }
        $this->schemaHelper->addForeignKey(
            self::DELIVERY_TABLE,
            new ForeignKeyConstraint(
                ['webhook_id'],
                self::WEBHOOK_TABLE,
                ['id'],
                self::DELIVERY_FOREIGN_KEY,
                ['onDelete' => 'CASCADE']
            )
        );
    }

    private function seedPermissions(): void
    {
        $exists = $this->connection->createQueryBuilder()
            ->select('dataGroup.id')
            ->from('ohrm_data_group', 'dataGroup')
            ->where('dataGroup.name = :name')
            ->setParameter('name', self::API_DATA_GROUP)
            ->executeQuery()
            ->fetchOne();
        if ($exists === false) {
            $this->dataGroupHelper->insertApiPermissions(__DIR__ . '/permission/api.yaml');
        }
        if ($this->findScreenId(self::LIST_SCREEN_URL) === false) {
            $this->dataGroupHelper->insertScreenPermissions(__DIR__ . '/permission/screen.yaml');
        }
    }

    private function seedMenu(): void
    {
        $adminMenuId = $this->findMenuId('Admin', null, 1);
        $configurationMenuId = $adminMenuId === false ? false : $this->findMenuId('Configuration', $adminMenuId, 2);
        if ($configurationMenuId === false
            || $this->findMenuId(self::MENU_TITLE, $configurationMenuId, 3) !== false) {
            return;
        }
        $maxOrder = $this->connection->createQueryBuilder()
            ->select('MAX(menuItem.order_hint)')
            ->from('ohrm_menu_item', 'menuItem')
            ->where('menuItem.parent_id = :parentId')
            ->setParameter('parentId', $configurationMenuId)
            ->executeQuery()
            ->fetchOne();
        $this->connection->createQueryBuilder()
            ->insert('ohrm_menu_item')
            ->values([
                'menu_title' => ':title',
                'screen_id' => ':screenId',
                'parent_id' => ':parentId',
                'level' => ':level',
                'order_hint' => ':orderHint',
                'status' => ':status',
            ])
            ->setParameter('title', self::MENU_TITLE)
            ->setParameter('screenId', $this->findScreenId(self::LIST_SCREEN_URL))
            ->setParameter('parentId', $configurationMenuId)
            ->setParameter('level', 3)
            ->setParameter('orderHint', (int)$maxOrder + 100)
            ->setParameter('status', 1)
            ->executeStatement();
    }

    /**
     * @param string $title
     * @param int|string|null $parentId
     * @param int $level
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
        if ($parentId !== null) {
            $q->andWhere('menuItem.parent_id = :parentId')->setParameter('parentId', $parentId);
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
            ->setParameter('moduleId', $this->dataGroupHelper->getModuleIdByName('admin'))
            ->andWhere('screen.action_url = :url')
            ->setParameter('url', $url)
            ->executeQuery()
            ->fetchOne();
    }

    private function getConfigValue(string $key): ?string
    {
        $value = $this->connection->createQueryBuilder()
            ->select('config.value')
            ->from('hs_hr_config', 'config')
            ->where('config.name = :name')
            ->setParameter('name', $key)
            ->executeQuery()
            ->fetchOne();
        return $value === false ? null : (string)$value;
    }
}
