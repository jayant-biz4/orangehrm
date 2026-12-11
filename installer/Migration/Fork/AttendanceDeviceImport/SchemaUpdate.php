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

namespace OrangeHRM\Installer\Migration\Fork\AttendanceDeviceImport;

use Doctrine\DBAL\Connection;
use OrangeHRM\Installer\Util\V1\DataGroupHelper;

/**
 * Fork patch (eSSL device import): the API permission of the device-import endpoint. No schema
 * change: device records are marked by their punch-in note. Safe to run repeatedly.
 */
class SchemaUpdate
{
    public const API_DATA_GROUP = 'apiv2_attendance_device_import';

    private Connection $connection;
    private DataGroupHelper $dataGroupHelper;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->dataGroupHelper = new DataGroupHelper($connection);
    }

    public function apply(): void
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
    }
}
