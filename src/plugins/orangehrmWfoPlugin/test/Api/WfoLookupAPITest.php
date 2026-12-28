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

namespace OrangeHRM\Tests\Wfo\Api;

use OrangeHRM\Admin\Service\CompanyStructureService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Request;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Traits\ValidatorTrait;
use OrangeHRM\Entity\Country;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\EmploymentStatus;
use OrangeHRM\Entity\JobTitle;
use OrangeHRM\Entity\JobTitleSubunit;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Api\WfoEmployeeLookupAPI;
use OrangeHRM\Wfo\Api\WfoLookupAPI;

/**
 * WfoLookups.yaml
 * @group Wfo
 * @group APIv2
 */
class WfoLookupAPITest extends KernelTestCase
{
    use ValidatorTrait;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmWfoPlugin/test/fixtures/WfoLookups.yaml',
            true
        );
        $this->createKernelWithMockServices([
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::COMPANY_STRUCTURE_SERVICE => new CompanyStructureService(),
        ]);
    }

    protected function tearDown(): void
    {
        TestDataService::truncateSpecificTables([
            OAuthClient::class,
            User::class,
            Location::class,
            Country::class,
            Employee::class,
            EmployeeTerminationRecord::class,
            JobTitleSubunit::class,
            JobTitle::class,
            EmploymentStatus::class,
            Subunit::class,
        ]);
        parent::tearDown();
    }

    private function employees(array $query): array
    {
        $result = (new WfoEmployeeLookupAPI(new Request(new HttpRequest($query))))->getAll();
        return [$result->normalize(), $result->getMeta()->all()];
    }

    public function testLookups(): void
    {
        $result = (new WfoLookupAPI(new Request(new HttpRequest())))->getOne();
        $this->assertEquals(
            [
                // subunitIds: the sub-units a job title is used in; none means every sub-unit
                'jobTitles' => [
                    ['id' => 2, 'name' => 'Analyst', 'subunitIds' => [3, 5]],
                    ['id' => 1, 'name' => 'Engineer', 'subunitIds' => []],
                ],
                'subunits' => [
                    ['id' => 1, 'name' => 'Organization', 'level' => 0],
                    ['id' => 2, 'name' => 'HR', 'level' => 1],
                    ['id' => 5, 'name' => 'HR Operations', 'level' => 2],
                    ['id' => 3, 'name' => 'Engineering', 'level' => 1],
                ],
                'employmentStatuses' => [['id' => 1, 'name' => 'Full Time'], ['id' => 2, 'name' => 'Intern']],
                'locations' => [['id' => 2, 'name' => 'Mumbai'], ['id' => 1, 'name' => 'Pune']],
            ],
            $result->normalize()
        );
    }

    public function testCurrentEmployeesWithUserId(): void
    {
        [$data, $meta] = $this->employees([]);
        $this->assertEquals(
            [
                ['empNumber' => 3, 'name' => 'Ada Admin', 'employeeId' => 'E003', 'userId' => null],
                ['empNumber' => 4, 'name' => 'Hr Bot', 'employeeId' => 'E004', 'userId' => null],
                ['empNumber' => 1, 'name' => 'Hema Ops', 'employeeId' => 'E001', 'userId' => 1],
                ['empNumber' => 2, 'name' => 'Ravi Rao', 'employeeId' => 'E002', 'userId' => null],
            ],
            $data
        );
        $this->assertEquals(4, $meta['total']);
    }

    /**
     * @dataProvider dataProviderForFilters
     */
    public function testFilters(array $query, array $empNumbers): void
    {
        [$data, $meta] = $this->employees($query);
        $found = array_column($data, 'empNumber');
        sort($found);
        $this->assertEquals($empNumbers, $found);
        $this->assertEquals(count($empNumbers), $meta['total']);
    }

    public function dataProviderForFilters(): array
    {
        return [
            'name' => [['nameOrId' => 'Ravi'], [2]],
            'employee id' => [['nameOrId' => 'E001'], [1]],
            'sub-unit includes descendants' => [['subunitIds' => ['2']], [1, 4]],
            'terminated employees are left out' => [['subunitIds' => ['3']], [2, 3]],
            'two sub-units' => [['subunitIds' => ['5', '3']], [1, 2, 3]],
            'job title' => [['jobTitleIds' => ['1']], [1, 3]],
            'two job titles' => [['jobTitleIds' => ['1', '2']], [1, 2, 3]],
            'employment status' => [['empStatusIds' => ['2']], [2]],
            'two employment statuses' => [['empStatusIds' => ['1', '2']], [1, 2, 3]],
            'location' => [['locationIds' => ['1']], [1, 3]],
            'two locations' => [['locationIds' => ['1', '2']], [1, 2, 3]],
            'filters combine with and' => [['subunitIds' => ['3'], 'jobTitleIds' => ['1']], [3]],
            'lists combine with or inside a filter' => [['subunitIds' => ['2', '3'], 'locationIds' => ['1']], [1, 3]],
            'no match' => [['subunitIds' => ['5'], 'jobTitleIds' => ['2']], []],
            'with a name' => [['nameOrId' => 'Ada', 'jobTitleIds' => ['1']], [3]],
            // service accounts and deleted users are not users here
            'with user only' => [['withUserOnly' => 'true'], [1]],
        ];
    }

    public function testPaging(): void
    {
        [$data, $meta] = $this->employees(['limit' => 2, 'offset' => 2]);
        $this->assertEquals([1, 2], array_column($data, 'empNumber'));
        $this->assertEquals(4, $meta['total']);
    }

    /**
     * @dataProvider dataProviderForValidQueries
     */
    public function testValidationAcceptsQueriesWithoutWithUserOnly(array $query): void
    {
        $api = new WfoEmployeeLookupAPI(new Request(new HttpRequest($query)));
        $this->assertTrue($this->validate($query, $api->getValidationRuleForGetAll()));
    }

    public function dataProviderForValidQueries(): array
    {
        return [
            // Bulk assign counts the employees it will touch
            'count only' => [['limit' => '1']],
            'count with filters' => [['limit' => '1', 'subunitIds' => ['1', '2'], 'jobTitleIds' => ['3']]],
            'name search' => [['nameOrId' => 'neha', 'limit' => '10']],
            'with user only' => [['nameOrId' => 'neha', 'withUserOnly' => 'true']],
            'with user only off' => [['withUserOnly' => 'false']],
        ];
    }

    public function testValidationRejectsANonBooleanWithUserOnly(): void
    {
        $query = ['withUserOnly' => 'maybe'];
        $api = new WfoEmployeeLookupAPI(new Request(new HttpRequest($query)));
        $this->expectException(InvalidParamException::class);
        $this->validate($query, $api->getValidationRuleForGetAll());
    }

    /**
     * @dataProvider dataProviderForInvalidFilterLists
     */
    public function testValidationRejectsBadFilterLists(array $query, string $key): void
    {
        $api = new WfoEmployeeLookupAPI(new Request(new HttpRequest($query)));
        try {
            $this->validate($query, $api->getValidationRuleForGetAll());
            $this->fail('Expected ' . $key . ' to be refused');
        } catch (InvalidParamException $e) {
            $this->assertSame([$key], array_keys($e->getErrorBag()));
        }
    }

    public function dataProviderForInvalidFilterLists(): array
    {
        return [
            'not a list' => [['subunitIds' => '2'], 'subunitIds'],
            'not a number' => [['jobTitleIds' => ['x']], 'jobTitleIds'],
            'zero' => [['empStatusIds' => ['0']], 'empStatusIds'],
            'negative' => [['locationIds' => ['-1']], 'locationIds'],
        ];
    }
}
