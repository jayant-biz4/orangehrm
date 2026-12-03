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

namespace OrangeHRM\Leave\Command;

use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Framework\Console\Command;
use OrangeHRM\Installer\Migration\Fork\LeaveAudit\Backfill;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fork patch (leave audit): fill empty audit columns of ohrm_leave. Scheduled hourly.
 */
class LeaveAuditBackfillCommand extends Command
{
    use EntityManagerHelperTrait;

    public function getCommandName(): string
    {
        return 'orangehrm:leave:audit-backfill';
    }

    protected function configure(): void
    {
        $this->setDescription('Fill empty created/updated time and user of leave days');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = (new Backfill($this->getEntityManager()->getConnection()))->run();
        $this->getIO()->writeln(sprintf('Filled %d leave rows', $count));
        return self::SUCCESS;
    }
}
