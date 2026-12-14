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

namespace OrangeHRM\Tests\Attendance\Subscriber;

use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Attendance\Source\AttendanceSourceDefinition;
use OrangeHRM\Attendance\Subscriber\AttendanceSourceModuleStatusSubscriber;
use OrangeHRM\Core\Event\ModuleStatusChange;
use OrangeHRM\Entity\Module;
use OrangeHRM\Tests\Util\TestCase;

/**
 * Fork patch (attendance sources)
 * @group Attendance
 */
class AttendanceSourceModuleStatusSubscriberTest extends TestCase
{
    public function testLogsSourcesOfTheModule(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM ohrm_attendance_source_status_log');
        $service = new AttendanceSourceService();
        $service->getRegistry()->register(new AttendanceSourceDefinition('essl', 'essl_device', '08:00', null));
        $subscriber = new AttendanceSourceModuleStatusSubscriber($service);

        $previous = new Module();
        $previous->setName('essl_device');
        $previous->setStatus(true);
        $current = clone $previous;
        $current->setStatus(false);
        $subscriber->onStatusChange(new ModuleStatusChange($previous, $current));

        $other = clone $current;
        $other->setName('leave');
        $subscriber->onStatusChange(new ModuleStatusChange($other, $other));

        $changes = $service->getStatusChanges('essl');
        $this->assertCount(1, $changes);
        $this->assertFalse($changes[0]->isEnabled());
    }
}
