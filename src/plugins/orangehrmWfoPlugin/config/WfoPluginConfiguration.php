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

use Doctrine\ORM\Events;
use OrangeHRM\Core\Traits\EventDispatcherTrait;
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Framework\Console\Console;
use OrangeHRM\Framework\Console\ConsoleConfigurationInterface;
use OrangeHRM\Framework\Console\Scheduling\CommandInfo;
use OrangeHRM\Framework\Console\Scheduling\Schedule;
use OrangeHRM\Framework\Console\Scheduling\SchedulerConfigurationInterface;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\PluginConfigurationInterface;
use OrangeHRM\Framework\Services;
use OrangeHRM\ORM\Doctrine;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Command\WfoEvaluateCommand;
use OrangeHRM\Wfo\Command\WfoSchemaCommand;
use OrangeHRM\Wfo\Service\AssignmentRuleService;
use OrangeHRM\Wfo\Service\AssignmentService;
use OrangeHRM\Wfo\Service\ClientPostingService;
use OrangeHRM\Wfo\Service\EvaluationService;
use OrangeHRM\Wfo\Service\ExceptionService;
use OrangeHRM\Wfo\Service\MyWfoService;
use OrangeHRM\Wfo\Service\PolicyService;
use OrangeHRM\Wfo\Service\ScheduleService;
use OrangeHRM\Wfo\Service\WfoClock;
use OrangeHRM\Wfo\Service\WfoNewEmployees;
use OrangeHRM\Wfo\Service\WfoSettingsService;
use OrangeHRM\Wfo\Service\WfoVisibilityService;
use OrangeHRM\Wfo\Subscriber\WfoModuleStatusSubscriber;
use OrangeHRM\Wfo\Subscriber\WfoEmploymentSubscriber;
use OrangeHRM\Wfo\Subscriber\WfoNewEmployeeSubscriber;
use OrangeHRM\Wfo\Subscriber\WfoVisibilitySubscriber;

// Fork patch (WFO)
class WfoPluginConfiguration implements
    PluginConfigurationInterface,
    ConsoleConfigurationInterface,
    SchedulerConfigurationInterface
{
    use ServiceContainerTrait;
    use EventDispatcherTrait;

    public function initialize(Request $request): void
    {
        $this->getContainer()->register(Services::WFO_CLOCK, WfoClock::class);
        $this->getContainer()->register(Services::WFO_ROLE_RESOLVER, WfoRoleResolver::class);
        $this->getContainer()->register(Services::WFO_SETTINGS_SERVICE, WfoSettingsService::class);
        $this->getContainer()->register(Services::WFO_POLICY_SERVICE, PolicyService::class);
        $this->getContainer()->register(Services::WFO_ASSIGNMENT_SERVICE, AssignmentService::class);
        $this->getContainer()->register(Services::WFO_SCHEDULE_SERVICE, ScheduleService::class);
        $this->getContainer()->register(Services::WFO_CLIENT_POSTING_SERVICE, ClientPostingService::class);
        $this->getContainer()->register(Services::WFO_NEW_EMPLOYEES, WfoNewEmployees::class);
        $this->getContainer()->register(Services::WFO_EVALUATION_SERVICE, EvaluationService::class);
        $this->getContainer()->register(Services::WFO_ASSIGNMENT_RULE_SERVICE, AssignmentRuleService::class);
        $this->getContainer()->register(Services::WFO_EXCEPTION_SERVICE, ExceptionService::class);
        $this->getContainer()->register(Services::WFO_MY_WFO_SERVICE, MyWfoService::class);
        $this->getContainer()->register(Services::WFO_VISIBILITY_SERVICE, WfoVisibilityService::class);
        $this->getEventDispatcher()->addSubscriber(new WfoModuleStatusSubscriber());
        $this->getEventDispatcher()->addSubscriber(new WfoVisibilitySubscriber());
        $this->getEventDispatcher()->addSubscriber(new WfoEmploymentSubscriber());
        $newEmployeeSubscriber = new WfoNewEmployeeSubscriber();
        $this->getEventDispatcher()->addSubscriber($newEmployeeSubscriber);
        Doctrine::getEntityManager()->getEventManager()->addEventListener([Events::postPersist], $newEmployeeSubscriber);
    }

    /**
     * @inheritDoc
     */
    public function registerCommands(Console $console): void
    {
        $console->add(new WfoSchemaCommand());
        $console->add(new WfoEvaluateCommand());
    }

    /**
     * @inheritDoc
     */
    public function schedule(Schedule $schedule): void
    {
        $schedule->add(new CommandInfo('orangehrm:wfo:evaluate'))
            ->cron('30 23 * * *')
            ->timezone('Asia/Kolkata');
    }
}
