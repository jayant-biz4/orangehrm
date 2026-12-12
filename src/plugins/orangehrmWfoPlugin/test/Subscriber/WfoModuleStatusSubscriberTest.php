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

use DateTime;
use DateTimeZone;
use OrangeHRM\Core\Event\ModuleEvent;
use OrangeHRM\Core\Event\ModuleStatusChange;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Module;
use OrangeHRM\Entity\WfoModuleLog;
use OrangeHRM\Framework\Event\EventDispatcher;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Subscriber\WfoModuleStatusSubscriber;

/**
 * @group Wfo
 * @group Subscriber
 */
class WfoModuleStatusSubscriberTest extends KernelTestCase
{
    protected function setUp(): void
    {
        TestDataService::truncateSpecificTables([WfoModuleLog::class]);
        $helper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $helper->method('getNow')->willReturn(new DateTime('2026-12-12 10:00:00', new DateTimeZone('UTC')));
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new WfoModuleStatusSubscriber());
        $this->createKernelWithMockServices([
            Services::DATETIME_HELPER_SERVICE => $helper,
            Services::EVENT_DISPATCHER => $dispatcher,
        ]);
    }

    public function testStatusChangeWritesLog(): void
    {
        $this->dispatch('wfo', false, true);

        $logs = $this->getLogs();
        $this->assertCount(1, $logs);
        $this->assertSame('1', $logs[0]->getStatus());
        $this->assertEquals('2026-12-12 10:00:00', $logs[0]->getChangedAt()->format('Y-m-d H:i:s'));
    }

    public function testDisableWritesLog(): void
    {
        $this->dispatch('wfo', true, false);

        $logs = $this->getLogs();
        $this->assertCount(1, $logs);
        $this->assertSame('0', $logs[0]->getStatus());
    }

    public function testOtherModuleIsNotLogged(): void
    {
        $this->dispatch('claim', false, true);

        $this->assertCount(0, $this->getLogs());
    }

    public function testUnchangedStatusIsNotLogged(): void
    {
        $this->dispatch('wfo', true, true);

        $this->assertCount(0, $this->getLogs());
    }

    /**
     * @return WfoModuleLog[]
     */
    private function getLogs(): array
    {
        return $this->getEntityManager()->getRepository(WfoModuleLog::class)->findAll();
    }

    private function dispatch(string $name, bool $previousStatus, bool $currentStatus): void
    {
        $previous = new Module();
        $previous->setName($name);
        $previous->setStatus($previousStatus);
        $current = new Module();
        $current->setName($name);
        $current->setStatus($currentStatus);
        $this->getContainer()->get(Services::EVENT_DISPATCHER)
            ->dispatch(new ModuleStatusChange($previous, $current), ModuleEvent::MODULE_STATUS_CHANGE);
    }
}
