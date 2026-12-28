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

use DateTime;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Framework\Console\Command;
use OrangeHRM\Leave\Traits\Service\LeavePolicyServiceTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Fork patch (leave policy rules): lapse unused birthday / marriage anniversary / work anniversary
 * days once their window has passed. Run daily from cron. See docs/fork-leave-policy.md
 */
class LapseDatedLeaveCommand extends Command
{
    use LeavePolicyServiceTrait;
    use EntityManagerHelperTrait;

    public const OPTION_DRY_RUN = 'dry-run';
    public const OPTION_DATE = 'date';

    /**
     * @inheritDoc
     */
    public function getCommandName(): string
    {
        return 'orangehrm:leave:lapse-dated-leave';
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setDescription('Lapse unused birthday and anniversary leave whose window has passed')
            ->addOption(self::OPTION_DRY_RUN, null, InputOption::VALUE_NONE, 'List what would lapse, change nothing')
            ->addOption(self::OPTION_DATE, null, InputOption::VALUE_REQUIRED, 'Treat this date (Y-m-d) as today');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $date = $input->getOption(self::OPTION_DATE);
        $today = $date === null ? new DateTime('today') : DateTime::createFromFormat('!Y-m-d', $date);
        if ($today === false || ($date !== null && $today->format('Y-m-d') !== $date)) {
            $this->getIO()->error('--date must be Y-m-d');
            return self::INVALID;
        }
        $dryRun = (bool)$input->getOption(self::OPTION_DRY_RUN);

        $this->beginTransaction();
        try {
            $lapsed = $this->getLeavePolicyService()->lapseDatedLeave($today, $dryRun);
            if (!$dryRun) {
                $this->getEntityManager()->flush();
            }
            $this->commitTransaction();
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }

        $rows = array_map(
            static fn (array $row) => [
                $row['entitlementId'],
                $row['empNumber'],
                $row['employee'],
                $row['leaveTypeId'],
                $row['lapsedDays'],
            ],
            $lapsed
        );
        if (!empty($rows)) {
            $this->getIO()->table(['Entitlement', 'Emp number', 'Employee', 'Leave type', 'Days'], $rows);
        }
        $this->getIO()->success(
            sprintf('%s %d entitlement(s) as of %s', $dryRun ? 'Would lapse' : 'Lapsed', count($rows), $today->format('Y-m-d'))
        );
        return self::SUCCESS;
    }
}
