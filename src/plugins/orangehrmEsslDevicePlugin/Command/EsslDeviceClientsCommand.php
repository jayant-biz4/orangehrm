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

namespace OrangeHRM\EsslDevice\Command;

use Doctrine\DBAL\Connection;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Framework\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fork patch (eSSL device): which OAuth clients may import device punches (one per office location).
 * Edits the setting `essl_device.oauth_client_ids`, a JSON list of ohrm_oauth2_client ids.
 */
class EsslDeviceClientsCommand extends Command
{
    use EntityManagerHelperTrait;

    public const CONFIG_CLIENT_IDS = 'essl_device.oauth_client_ids';

    public function getCommandName(): string
    {
        return 'orangehrm:essl-device:clients';
    }

    protected function configure(): void
    {
        $this->setDescription('List, add or remove the OAuth clients allowed to import eSSL device punches')
            ->addOption('list', null, InputOption::VALUE_NONE, 'List the allowed clients')
            ->addOption('add', null, InputOption::VALUE_REQUIRED, 'Allow this client (its client_id)')
            ->addOption('remove', null, InputOption::VALUE_REQUIRED, 'Stop allowing this client (its client_id)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $add = $input->getOption('add');
        $remove = $input->getOption('remove');
        if ($add !== null || $remove !== null) {
            $clientId = $add ?? $remove;
            $id = $this->getConnection()->fetchOne('SELECT id FROM ohrm_oauth2_client WHERE client_id = ?', [$clientId]);
            if ($id === false) {
                $this->getIO()->error("No OAuth client `$clientId`.");
                return self::FAILURE;
            }
            $ids = $this->getIds();
            $ids = $add !== null
                ? array_values(array_unique(array_merge($ids, [(int)$id])))
                : array_values(array_diff($ids, [(int)$id]));
            $this->saveIds($ids);
            $this->getIO()->success($add !== null ? "`$clientId` may import punches." : "`$clientId` may no longer import punches.");
        }
        $this->listClients();
        return self::SUCCESS;
    }

    private function listClients(): void
    {
        $ids = $this->getIds();
        if ($ids === []) {
            $this->getIO()->note('No client may import punches.');
            return;
        }
        $rows = $this->getConnection()->fetchAllNumeric(
            'SELECT id, client_id, name, IF(enabled = 1, \'yes\', \'no\') FROM ohrm_oauth2_client WHERE id IN (?) ORDER BY id',
            [$ids],
            [Connection::PARAM_INT_ARRAY]
        );
        $this->getIO()->table(['Id', 'Client id', 'Name', 'Enabled'], $rows);
    }

    /**
     * @return int[]
     */
    private function getIds(): array
    {
        $value = $this->getConnection()->fetchOne('SELECT value FROM hs_hr_config WHERE name = ?', [self::CONFIG_CLIENT_IDS]);
        $ids = json_decode((string)$value, true);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * @param int[] $ids
     */
    private function saveIds(array $ids): void
    {
        $value = json_encode($ids);
        $updated = $this->getConnection()->update('hs_hr_config', ['value' => $value], ['name' => self::CONFIG_CLIENT_IDS]);
        if ($updated === 0
            && $this->getConnection()->fetchOne('SELECT name FROM hs_hr_config WHERE name = ?', [self::CONFIG_CLIENT_IDS]) === false) {
            $this->getConnection()->insert('hs_hr_config', ['name' => self::CONFIG_CLIENT_IDS, 'value' => $value]);
        }
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }
}
