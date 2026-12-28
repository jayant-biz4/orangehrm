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

namespace OrangeHRM\Tests\Wfo\Subscriber;

use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoEmploymentGap;
use OrangeHRM\Framework\Event\EventDispatcher;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Event\EmployeeEvents;
use OrangeHRM\Pim\Event\EmployeeSavedEvent;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Tests\Wfo\Service\EvaluationServiceTest;
use OrangeHRM\Wfo\Subscriber\WfoEmploymentSubscriber;

/**
 * @group Wfo
 * @group Subscriber
 */
class WfoEmploymentSubscriberTest extends KernelTestCase
{
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        EvaluationServiceTest::populate($this->getEntityManager()->getConnection());
        TestDataService::truncateSpecificTables([WfoEmploymentGap::class]);
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber(new WfoEmploymentSubscriber());
        EvaluationServiceTest::mockNow($this, EvaluationServiceTest::NOW_UTC);
        $this->getContainer()->set(Services::EVENT_DISPATCHER, $this->dispatcher);
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE hs_hr_employee SET termination_id = NULL');
        TestDataService::truncateSpecificTables([WfoEmploymentGap::class]);
        EvaluationServiceTest::cleanUp($this->getEntityManager()->getConnection());
        parent::tearDown();
    }

    private function save(int $empNumber): void
    {
        $employee = $this->getEntityManager()->getRepository(Employee::class)->find($empNumber);
        $this->dispatcher->dispatch(new EmployeeSavedEvent($employee), EmployeeEvents::EMPLOYEE_SAVED);
    }

    public function testSubscribesToEmployeeSaved(): void
    {
        $this->assertArrayHasKey(EmployeeEvents::EMPLOYEE_SAVED, WfoEmploymentSubscriber::getSubscribedEvents());
    }

    public function testTerminatedEmployeeSavedOpensAGapAndReactivationClosesIt(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->insert('ohrm_emp_termination', ['emp_number' => 1, 'termination_date' => '2027-01-07']);
        $connection->update('hs_hr_employee', ['termination_id' => $connection->lastInsertId()], ['emp_number' => 1]);
        $this->getEntityManager()->clear();
        $this->save(1);
        $this->assertSame(
            [['2027-01-07', null]],
            $connection->fetchAllNumeric('SELECT terminated_on, reactivated_on FROM ohrm_wfo_employment_gap WHERE emp_number = 1')
        );

        $connection->update('hs_hr_employee', ['termination_id' => null], ['emp_number' => 1]);
        $connection->delete('ohrm_emp_termination', ['emp_number' => 1]);
        $this->getEntityManager()->clear();
        $this->save(1);
        $this->assertSame(
            [['2027-01-07', '2027-01-12']],
            $connection->fetchAllNumeric('SELECT terminated_on, reactivated_on FROM ohrm_wfo_employment_gap WHERE emp_number = 1')
        );
    }
}
