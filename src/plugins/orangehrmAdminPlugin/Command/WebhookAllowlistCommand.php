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
use OrangeHRM\Admin\Webhook\HostAllowlist;
use OrangeHRM\Framework\Console\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fork patch (webhooks): the allowlist can only be changed here, on the server, so that a stolen
 * admin session cannot point webhooks at arbitrary hosts.
 */
class WebhookAllowlistCommand extends Command
{
    use WebhookServiceTrait;

    public function getCommandName(): string
    {
        return 'orangehrm:webhooks:allowlist';
    }

    protected function configure(): void
    {
        $this->setDescription('List, add or remove hosts webhooks may call (host name, IP address or CIDR range)')
            ->addArgument('action', InputArgument::OPTIONAL, 'list, add or remove', 'list')
            ->addArgument('entries', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Host names, IPs or CIDR ranges');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $service = $this->getWebhookService();
        $entries = $service->getAllowlist()->getEntries();
        $action = $input->getArgument('action');
        $given = array_map(static fn (string $entry) => strtolower(trim($entry)), $input->getArgument('entries'));
        if ($action !== 'list') {
            if (!in_array($action, ['add', 'remove'], true) || empty($given)) {
                $this->getIO()->error('Usage: orangehrm:webhooks:allowlist [list | add <entry>... | remove <entry>...]');
                return self::INVALID;
            }
            foreach ($given as $entry) {
                if ($action === 'add' && !HostAllowlist::isValidEntry($entry)) {
                    $this->getIO()->error("Not a host name, IP address or CIDR range: $entry");
                    return self::INVALID;
                }
            }
            $entries = $action === 'add'
                ? array_merge($entries, $given)
                : array_values(array_diff($entries, $given));
            $service->setAllowlist(new HostAllowlist($entries));
            $entries = $service->getAllowlist()->getEntries();
        }
        if (empty($entries)) {
            $this->getIO()->writeln('The webhook allowlist is empty: no webhook can be called.');
        } else {
            $this->getIO()->listing($entries);
        }
        return self::SUCCESS;
    }
}
