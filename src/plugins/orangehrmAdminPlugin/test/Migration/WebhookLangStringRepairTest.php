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

namespace OrangeHRM\Tests\Admin\Migration;

use Doctrine\DBAL\Connection;
use OrangeHRM\Installer\Migration\Fork\Webhooks\SchemaUpdate;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * The webhooks lang strings once repeated five core values, so installing them took over the core rows. The
 * schema step gives those rows back.
 *
 * @group Admin
 * @group Migration
 */
class WebhookLangStringRepairTest extends KernelTestCase
{
    /** webhook unit id => [old value, core group, core unit id, new webhook value] */
    private const TAKEN = [
        'webhook_generate_secret' => ['Generate', 'general', 'generate', 'Generate Secret'],
        'webhook_status_failed' => ['Failed', 'general', 'failed', 'Delivery Failed'],
        'webhook_event' => ['Event', 'claim', 'event', 'Webhook Event'],
        'webhook_events' => ['Events', 'claim', 'events', 'Subscribed Events'],
        'webhook_send_test' => ['Send Test', 'admin', 'send_test', 'Send Test Event'],
    ];

    private function connection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function groupId(string $name): int
    {
        return (int)$this->connection()->fetchOne('SELECT id FROM ohrm_i18n_group WHERE name = ?', [$name]);
    }

    /**
     * The state a live database was left in: no core rows, the webhook unit ids holding the core values
     */
    private function takeOver(): void
    {
        $connection = $this->connection();
        foreach (self::TAKEN as $webhookUnit => [$oldValue, $coreGroup, $coreUnit]) {
            $connection->executeStatement(
                'DELETE FROM ohrm_i18n_lang_string WHERE (group_id = ? AND unit_id = ?) OR unit_id = ?',
                [$this->groupId($coreGroup), $coreUnit, $webhookUnit]
            );
            $connection->executeStatement(
                'INSERT INTO ohrm_i18n_lang_string (value, group_id, unit_id, version) VALUES (?, ?, ?, ?)',
                [$oldValue, $this->groupId('admin'), $webhookUnit, '5.0']
            );
        }
    }

    /**
     * @return string[] values of the group's unit id
     */
    private function valuesOf(string $group, string $unitId): array
    {
        return $this->connection()->fetchFirstColumn(
            'SELECT value FROM ohrm_i18n_lang_string WHERE group_id = ? AND unit_id = ?',
            [$this->groupId($group), $unitId]
        );
    }

    public function testCoreRowsGivenBackAndWebhookRowsAdded(): void
    {
        $this->takeOver();

        (new SchemaUpdate($this->connection()))->apply();
        (new SchemaUpdate($this->connection()))->apply();

        foreach (self::TAKEN as $webhookUnit => [$oldValue, $coreGroup, $coreUnit, $newValue]) {
            $this->assertSame([$oldValue], $this->valuesOf($coreGroup, $coreUnit), "$coreGroup.$coreUnit");
            $this->assertSame([$newValue], $this->valuesOf('admin', $webhookUnit), "admin.$webhookUnit");
        }
    }

    public function testTakenRowDroppedWhenCoreRowAlreadyBack(): void
    {
        $this->takeOver();
        $this->connection()->executeStatement(
            'INSERT INTO ohrm_i18n_lang_string (value, group_id, unit_id, version) VALUES (?, ?, ?, ?)',
            ['Generate', $this->groupId('general'), 'generate', '5.0']
        );

        (new SchemaUpdate($this->connection()))->apply();

        $this->assertSame(['Generate'], $this->valuesOf('general', 'generate'));
        $this->assertSame(['Generate Secret'], $this->valuesOf('admin', 'webhook_generate_secret'));
    }
}
