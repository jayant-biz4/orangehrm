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

namespace OrangeHRM\Attendance\Command;

use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Framework\Console\Command;
use OrangeHRM\Installer\Migration\Fork\AttendanceSources\SchemaUpdate as AttendanceSourcesSchemaUpdate;
use OrangeHRM\Installer\Migration\Fork\EsslDevice\SchemaUpdate as EsslDeviceSchemaUpdate;
use OrangeHRM\Installer\Migration\Fork\TeamsBot\SchemaUpdate as TeamsBotSchemaUpdate;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fork patch (attendance sources): the release's fork steps in order, for an instance already at 5.9.1.
 * Each step skips what is already done. See docs/fork-attendance-sources.md
 */
class AttendanceSourcesSetupCommand extends Command
{
    use EntityManagerHelperTrait;

    /**
     * @inheritDoc
     */
    public function getCommandName(): string
    {
        return 'orangehrm:attendance:sources-setup';
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setDescription('Run the attendance sources, eSSL device and Teams bot steps in order');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $connection = $this->getEntityManager()->getConnection();

        $this->getIO()->text('Attendance sources: tables, built-in sources, lang strings');
        (new AttendanceSourcesSchemaUpdate($connection))->apply();

        $this->getIO()->text('eSSL device: source, backfill, API permission, clients, module');
        foreach ((new EsslDeviceSchemaUpdate($connection))->apply() as $warning) {
            $this->getIO()->warning($warning);
        }

        $this->getIO()->text('Teams bot: source, clients, module');
        (new TeamsBotSchemaUpdate($connection))->apply();

        $this->getIO()->success('Attendance sources are set up. Now run `php bin/console cache:clear`.');
        return self::SUCCESS;
    }
}
