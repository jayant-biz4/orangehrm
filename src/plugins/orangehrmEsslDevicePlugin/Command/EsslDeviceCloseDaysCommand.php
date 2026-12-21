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

namespace OrangeHRM\EsslDevice\Command;

use DateTime;
use DateTimeZone;
use Exception;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\EsslDevice\Api\DeviceImportAPI;
use OrangeHRM\EsslDevice\Service\DayCloseService;
use OrangeHRM\EsslDevice\Service\EsslDeviceSettingsService;
use OrangeHRM\Framework\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 * The day-end job, scheduled at 23:55 India time: closes the records still open from the device's last punch of the
 * day, for the last 7 work dates. Takes the import lock, so it never runs alongside an import.
 */
class EsslDeviceCloseDaysCommand extends Command
{
    use EntityManagerHelperTrait;
    use LoggerTrait;

    public const LOCK_TIMEOUT_SECONDS = 60;

    private ?DayCloseService $dayCloseService = null;
    private ?EsslDeviceSettingsService $esslDeviceSettingsService = null;

    public function getDayCloseService(): DayCloseService
    {
        return $this->dayCloseService ??= new DayCloseService();
    }

    public function getEsslDeviceSettingsService(): EsslDeviceSettingsService
    {
        return $this->esslDeviceSettingsService ??= new EsslDeviceSettingsService();
    }

    public function getCommandName(): string
    {
        return 'orangehrm:essl-device:close-days';
    }

    protected function configure(): void
    {
        $this->setDescription('Close the attendance records still open from the eSSL device\'s last punch of the day (last 7 days)');
    }

    protected function getLockTimeoutSeconds(): int
    {
        return self::LOCK_TIMEOUT_SECONDS;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->getEsslDeviceSettingsService()->isModuleEnabled()) {
            $this->getIO()->note('The eSSL device module is off: nothing closed');
            return self::SUCCESS;
        }
        $connection = $this->getEntityManager()->getConnection();
        $locked = $connection->fetchOne('SELECT GET_LOCK(?, ?)', [DeviceImportAPI::LOCK_NAME, $this->getLockTimeoutSeconds()]);
        if ((string)$locked !== '1') {
            $this->getIO()->error('An import is running: nothing closed, the next run catches up');
            return self::FAILURE;
        }
        try {
            $today = (new DateTime('now', new DateTimeZone(EsslDeviceSettingsService::LOCAL_TIMEZONE)))->format('Y-m-d');
            $this->beginTransaction();
            try {
                $result = $this->getDayCloseService()->closeDays($today);
                $this->commitTransaction();
            } catch (Exception $e) {
                $this->rollBackTransaction();
                throw $e;
            }
        } finally {
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [DeviceImportAPI::LOCK_NAME]);
        }
        $summary = sprintf(
            'eSSL day-end: %d employee-days looked at, %d records closed, %d left open',
            $result['days'],
            $result['closed'],
            $result['leftOpen']
        );
        // Warning level: production keeps nothing lower, and this is the job's only record
        $this->getLogger()->warning($summary);
        $this->getIO()->success($summary);
        return self::SUCCESS;
    }
}
