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

namespace OrangeHRM\Admin\Command;

use OrangeHRM\Admin\Traits\Service\WebhookServiceTrait;
use OrangeHRM\Framework\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fork patch (webhooks): send due deliveries and delete finished ones older than 30 days. Scheduled
 * every minute by AdminPluginConfiguration (needs the `orangehrm:run-schedule` cron line).
 */
class DeliverWebhooksCommand extends Command
{
    use WebhookServiceTrait;

    public function getCommandName(): string
    {
        return 'orangehrm:webhooks:deliver';
    }

    protected function configure(): void
    {
        $this->setDescription('Send due webhook deliveries and purge old ones');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->getWebhookService()->deliverDue();
        $purged = $this->getWebhookService()->purge();
        $this->getIO()->writeln(sprintf(
            'Delivered %d, will retry %d, failed %d, purged %d',
            $counts['success'],
            $counts['retry'],
            $counts['failed'],
            $purged
        ));
        return self::SUCCESS;
    }
}
