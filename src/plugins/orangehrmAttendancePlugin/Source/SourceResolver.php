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

namespace OrangeHRM\Attendance\Source;

use OrangeHRM\Attendance\Service\AttendanceSourceService;
use OrangeHRM\Core\Dao\ConfigDao;
use OrangeHRM\OAuth\Service\OAuthService;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fork patch (attendance sources): the source of a punch is decided by the server from the request, never sent by
 * the client. A browser session is `web`; an OAuth token is the mobile app (`app`), a client a source plugin claims
 * (its definition's client id setting), or any other client (`api`).
 */
class SourceResolver
{
    /** Set by OAuthSubscriber for a request authenticated with a bearer token */
    public const CLIENT_ID_ATTRIBUTE = '_oauth_client_id';

    private ?AttendanceSourceService $attendanceSourceService;
    private ?OAuthService $oauthService = null;
    private ?ConfigDao $configDao = null;

    public function __construct(?AttendanceSourceService $attendanceSourceService = null)
    {
        $this->attendanceSourceService = $attendanceSourceService;
    }

    public function resolve(Request $request): PunchOrigin
    {
        $clientId = $request->attributes->get(self::CLIENT_ID_ATTRIBUTE);
        if ($clientId === null) {
            return new PunchOrigin('web');
        }
        $clientId = (int)$clientId;
        if ($clientId === $this->getOAuthService()->getMobileClientId()) {
            return new PunchOrigin('app', $clientId);
        }
        $sourceService = $this->attendanceSourceService ??= new AttendanceSourceService();
        foreach ($sourceService->getDefinitions() as $definition) {
            $configKey = $definition->getOauthClientIdsConfigKey();
            if ($configKey !== null && in_array($clientId, $this->getClientIds($configKey), true)) {
                return new PunchOrigin($definition->getKey(), $clientId);
            }
        }
        return new PunchOrigin('api', $clientId);
    }

    /**
     * @return int[]
     */
    private function getClientIds(string $configKey): array
    {
        $ids = json_decode((string)$this->getConfigDao()->getValue($configKey), true);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    private function getOAuthService(): OAuthService
    {
        return $this->oauthService ??= new OAuthService();
    }

    private function getConfigDao(): ConfigDao
    {
        return $this->configDao ??= new ConfigDao();
    }
}
