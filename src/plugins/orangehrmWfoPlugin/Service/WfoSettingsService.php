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

namespace OrangeHRM\Wfo\Service;

use DateTimeImmutable;
use DateTimeInterface;
use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Dao\ConfigDao;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoHistory;
use OrangeHRM\Entity\WfoSetting;
use OrangeHRM\Framework\Services;
use OrangeHRM\Wfo\Dao\WfoSettingDao;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;

class WfoSettingsService
{
    use AuthUserTrait;
    use WfoClockTrait;
    use EntityManagerHelperTrait;

    public const MAKEUP_WEEKS = 'makeup_weeks';
    public const ALLOW_MAKEUP_BEFORE = 'allow_makeup_before';
    public const SETTLING_WORK_DAYS = 'settling_work_days';
    public const HALF_DAY_EXCUSES = 'half_day_excuses';

    public const EVALUATION_KEYS = [
        self::MAKEUP_WEEKS,
        self::ALLOW_MAKEUP_BEFORE,
        self::SETTLING_WORK_DAYS,
        self::HALF_DAY_EXCUSES,
    ];

    public const CONFIG_GO_LIVE_DATE = 'wfo.go_live_date';
    public const CONFIG_EXCEPTION_BACKDATE_DAYS = 'wfo.exception_backdate_days';
    public const CONFIG_ATTACHMENT_MAX_MB = 'wfo.attachment_max_mb';
    public const CONFIG_HOMETOWN_VISIBILITY = 'wfo.hometown_visibility';
    public const CONFIG_HOMETOWN_WARN_DAYS = 'wfo.hometown_warn_days';
    public const CONFIG_BLOCK_MIN_DAYS = 'wfo.block_min_days';
    public const CONFIG_BLOCK_PLAN_DEADLINE_DAYS = 'wfo.block_plan_deadline_days';
    public const CONFIG_PRESENCE_SOURCES = 'wfo.presence_sources';

    public const CONFIG_KEYS = [
        self::CONFIG_GO_LIVE_DATE,
        self::CONFIG_EXCEPTION_BACKDATE_DAYS,
        self::CONFIG_ATTACHMENT_MAX_MB,
        self::CONFIG_HOMETOWN_VISIBILITY,
        self::CONFIG_HOMETOWN_WARN_DAYS,
        self::CONFIG_BLOCK_MIN_DAYS,
        self::CONFIG_BLOCK_PLAN_DEADLINE_DAYS,
        self::CONFIG_PRESENCE_SOURCES,
    ];

    public const HOMETOWN_VISIBILITY_LINK = 'link';
    public const HOMETOWN_VISIBILITY_APPROVERS_ONLY = 'approvers_only';

    private ?WfoSettingDao $wfoSettingDao = null;
    private ?ConfigDao $configDao = null;
    private ?WfoHistoryService $wfoHistoryService = null;
    private ?AttendanceSourceService $attendanceSourceService = null;

    public function getWfoSettingDao(): WfoSettingDao
    {
        return $this->wfoSettingDao ??= new WfoSettingDao();
    }

    public function getConfigDao(): ConfigDao
    {
        return $this->configDao ??= new ConfigDao();
    }

    public function getWfoHistoryService(): WfoHistoryService
    {
        return $this->wfoHistoryService ??= new WfoHistoryService();
    }

    public function getAttendanceSourceService(): AttendanceSourceService
    {
        return $this->attendanceSourceService ??= new AttendanceSourceService();
    }

    public function setAttendanceSourceService(AttendanceSourceService $attendanceSourceService): void
    {
        $this->attendanceSourceService = $attendanceSourceService;
    }

    /**
     * Keys of the attendance sources whose punches prove office presence; none if the stored value is invalid
     * @return string[]
     */
    public function getPresenceSources(): array
    {
        $keys = json_decode($this->getConfig(self::CONFIG_PRESENCE_SOURCES), true);
        return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
    }

    /**
     * Whether any configured presence source is active, i.e. can record punches now
     */
    public function hasActivePresenceSource(): bool
    {
        foreach ($this->getPresenceSources() as $key) {
            if ($this->getAttendanceSourceService()->isActive($key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $keys
     * @return string stored form: unique, sorted JSON list
     */
    public function normalisePresenceSources(array $keys): string
    {
        $keys = array_unique($keys);
        sort($keys);
        return json_encode(array_values($keys));
    }

    /**
     * The value of an evaluation setting in force on the given date
     */
    public function getEvaluationSetting(string $name, DateTimeInterface $on): string
    {
        return $this->getWfoSettingDao()->getSettingOn($name, $on)?->getValue() ?? '';
    }

    public function getConfig(string $key): string
    {
        return $this->getConfigDao()->getValue($key) ?? '';
    }

    /**
     * The go-live date, or null while it is not set yet
     */
    public function getGoLiveDate(): ?DateTimeImmutable
    {
        $value = $this->getConfig(self::CONFIG_GO_LIVE_DATE);
        return $value === '' ? null : new DateTimeImmutable($value);
    }

    /**
     * Every setting keyed by its name (evaluation values as in force on the date)
     * @return array<string, string>
     */
    public function getSettings(DateTimeInterface $on): array
    {
        $settings = [];
        foreach (self::EVALUATION_KEYS as $name) {
            $settings[$name] = $this->getEvaluationSetting($name, $on);
        }
        foreach (self::CONFIG_KEYS as $key) {
            $settings[$key] = $this->getConfig($key);
        }
        return $settings;
    }

    /**
     * @param array<string, string> $values evaluation names and config keys (see EVALUATION_KEYS, CONFIG_KEYS)
     * @param DateTimeInterface $effectiveFrom applies to the evaluation settings only; must not be in the past
     * @throws InvalidParamException
     */
    public function saveSettings(array $values, DateTimeInterface $effectiveFrom): void
    {
        $today = $this->getWfoClock()->today();
        if ($effectiveFrom->format('Y-m-d') < $today->format('Y-m-d')) {
            throw new InvalidParamException(['effectiveFrom' => 'past']);
        }

        $old = $this->getSettings($effectiveFrom);
        $this->beginTransaction();
        try {
            foreach (self::EVALUATION_KEYS as $name) {
                if (isset($values[$name])) {
                    $this->saveEvaluationSetting($name, (string)$values[$name], $effectiveFrom);
                }
            }
            foreach (self::CONFIG_KEYS as $key) {
                if (isset($values[$key])) {
                    $this->getConfigDao()->setValue($key, (string)$values[$key]);
                }
            }
            $this->getWfoHistoryService()->record(
                'setting',
                0,
                null,
                WfoHistory::ACTION_UPDATE,
                $old,
                $this->getSettings($effectiveFrom)
            );
            $this->commitTransaction();
        } catch (\Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    private function saveEvaluationSetting(string $name, string $value, DateTimeInterface $effectiveFrom): void
    {
        $dao = $this->getWfoSettingDao();
        if ($this->getEvaluationSetting($name, $effectiveFrom) === $value) {
            return;
        }
        $setting = $dao->getSettingAt($name, $effectiveFrom);
        if ($setting === null) {
            $setting = new WfoSetting();
            $setting->setName($name);
            $setting->setEffectiveFrom($effectiveFrom);
            $setting->setCreatedAt($this->getWfoClock()->nowUtc());
            $setting->setCreatedBy($this->getUserReference());
        } else {
            $setting->setUpdatedAt($this->getWfoClock()->nowUtc());
            $setting->setUpdatedBy($this->getUserReference());
        }
        $setting->setValue($value);
        $dao->saveSetting($setting);
    }

    private function getUserReference(): ?User
    {
        if (!$this->getContainer()->has(Services::AUTH_USER)) {
            return null;
        }
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }
}
