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

namespace OrangeHRM\EsslDevice\Service;

use DateInterval;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;

/**
 * Fork patch (eSSL device), see docs/fork-essl-device.md.
 * The settings are rows of hs_hr_config, read and written directly: they are also read while the plugin's
 * source definition is built, which is before any service is registered.
 */
class EsslDeviceSettingsService
{
    use EntityManagerHelperTrait;

    public const CONFIG_DAY_START = 'essl_device.day_start';
    public const CONFIG_PUNCH_OUT_FROM = 'essl_device.punch_out_from';
    public const CONFIG_LAST_IMPORT_AT = 'essl_device.last_import_at';
    public const CONFIG_CLIENT_IDS = 'essl_device.oauth_client_ids';
    public const MODULE_NAME = 'essl_device';
    public const DEFAULT_DAY_START = '00:00';
    public const DEFAULT_PUNCH_OUT_FROM = '18:00';
    public const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    /** Local times (Asia/Kolkata) between which a silent sync is worth a warning */
    public const LOCAL_TIMEZONE = 'Asia/Kolkata';
    public const WATCH_FROM = '08:15';
    public const WATCH_UNTIL = '23:30';
    public const STALE_AFTER_MINUTES = 60;

    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @return string H:i
     */
    public function getDayStart(): string
    {
        return $this->getValue(self::CONFIG_DAY_START) ?? self::DEFAULT_DAY_START;
    }

    /**
     * @return string H:i, a device punch at or after it is a punch out
     */
    public function getPunchOutFrom(): string
    {
        return $this->getValue(self::CONFIG_PUNCH_OUT_FROM) ?? self::DEFAULT_PUNCH_OUT_FROM;
    }

    /**
     * @throws InvalidArgumentException when a time is not H:i, or the cut-off is not later than the day start
     */
    public function save(string $dayStart, string $punchOutFrom): void
    {
        foreach ([$dayStart, $punchOutFrom] as $time) {
            if (preg_match(self::TIME_PATTERN, $time) !== 1) {
                throw new InvalidArgumentException("`$time` is not a time of day (HH:MM)");
            }
        }
        // Else every punch (or every daytime punch) would be an exit punch
        if ($punchOutFrom <= $dayStart) {
            throw new InvalidArgumentException("The punch-out time $punchOutFrom must be later than the day start $dayStart");
        }
        $this->setValue(self::CONFIG_DAY_START, $dayStart);
        $this->setValue(self::CONFIG_PUNCH_OUT_FROM, $punchOutFrom);
    }

    /**
     * Written by every successful import
     */
    public function recordImport(DateTime $nowUtc): void
    {
        $this->setValue(
            self::CONFIG_LAST_IMPORT_AT,
            (clone $nowUtc)->setTimezone(new DateTimeZone('UTC'))->format(self::DATETIME_FORMAT)
        );
    }

    public function getLastImportAt(): ?DateTime
    {
        $value = $this->getValue(self::CONFIG_LAST_IMPORT_AT);
        return $value === null || $value === '' ? null : new DateTime($value, new DateTimeZone('UTC'));
    }

    /**
     * @return string[] names of the allowed sync clients, by name
     */
    public function getClientNames(): array
    {
        $ids = json_decode($this->getValue(self::CONFIG_CLIENT_IDS) ?? '[]', true);
        $ids = is_array($ids) ? array_values(array_filter(array_map('intval', $ids))) : [];
        if (count($ids) === 0) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        return $this->getConnection()->fetchFirstColumn(
            "SELECT name FROM ohrm_oauth2_client WHERE id IN ($placeholders) ORDER BY name",
            $ids
        );
    }

    public function isModuleEnabled(): bool
    {
        return (int)$this->getConnection()->fetchOne(
            'SELECT status FROM ohrm_module WHERE name = ?',
            [self::MODULE_NAME]
        ) === 1;
    }

    /**
     * No sync for over an hour while the module is on, in the hours the office sends punches (08:15 to 23:30
     * local). Never having synced counts as stale.
     */
    public function isSyncStale(DateTime $now): bool
    {
        if (!$this->isModuleEnabled()) {
            return false;
        }
        $local = (clone $now)->setTimezone(new DateTimeZone(self::LOCAL_TIMEZONE))->format('H:i');
        if ($local < self::WATCH_FROM || $local > self::WATCH_UNTIL) {
            return false;
        }
        $last = $this->getLastImportAt();
        if ($last === null) {
            return true;
        }
        $limit = (clone $last)->add(new DateInterval('PT' . self::STALE_AFTER_MINUTES . 'M'));
        return $now > $limit;
    }

    private function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function getValue(string $name): ?string
    {
        $value = $this->getConnection()->fetchOne('SELECT value FROM hs_hr_config WHERE name = ?', [$name]);
        return $value === false ? null : (string)$value;
    }

    private function setValue(string $name, string $value): void
    {
        $updated = $this->getConnection()->update('hs_hr_config', ['value' => $value], ['name' => $name]);
        if ($updated === 0 && $this->getValue($name) === null) {
            $this->getConnection()->insert('hs_hr_config', ['name' => $name, 'value' => $value]);
        }
    }
}
