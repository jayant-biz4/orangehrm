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

namespace OrangeHRM\Tests\Pim\Service;

use OrangeHRM\Config\Config;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Fork patch (attendance sources)
 * @group Pim
 * @group Service
 */
class EmployeeServiceEmployeeIdsTest extends TestCase
{
    public function testGetEmpNumbersByEmployeeIds(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmPimPlugin/test/fixtures/EmployeeServiceEmployeeIds.yml'
        );
        $empNumbers = (new EmployeeService())->getEmpNumbersByEmployeeIds(['0001', '0002', '0004', '9999']);
        ksort($empNumbers);
        sort($empNumbers['0002']);
        $this->assertEquals(['0001' => [1], '0002' => [2, 3]], $empNumbers);
    }
}
