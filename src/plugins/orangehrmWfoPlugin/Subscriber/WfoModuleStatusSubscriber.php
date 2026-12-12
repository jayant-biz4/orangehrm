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

namespace OrangeHRM\Wfo\Subscriber;

use DateTime;
use OrangeHRM\Core\Event\ModuleEvent;
use OrangeHRM\Core\Event\ModuleStatusChange;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\WfoModuleLog;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

// Fork patch (WFO)
class WfoModuleStatusSubscriber extends AbstractEventSubscriber
{
    use EntityManagerHelperTrait;
    use WfoClockTrait;

    public const MODULE_WFO = 'wfo';

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ModuleEvent::MODULE_STATUS_CHANGE => [['onStatusChangeEvent', 0]]
        ];
    }

    public function onStatusChangeEvent(ModuleStatusChange $moduleStatusChange): void
    {
        $previous = $moduleStatusChange->getPreviousModule();
        $current = $moduleStatusChange->getCurrentModule();
        if ($current->getName() !== self::MODULE_WFO || $previous->getStatus() === $current->getStatus()) {
            return;
        }

        $log = new WfoModuleLog();
        $log->setStatus($current->getStatus() ? '1' : '0');
        $log->setChangedAt(DateTime::createFromInterface($this->getWfoClock()->nowUtc()));
        $this->persist($log);
    }
}
