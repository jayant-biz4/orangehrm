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

namespace OrangeHRM\Wfo\Controller\File;

use OrangeHRM\Core\Controller\AbstractFileController;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Wfo\Service\TodayScheduleExport;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO)
 * GET /wfo/export/today-schedule.xlsx?locationId&subunitId&jobTitleId&empNumber: Today's Schedule. WFO HR and WFO
 * Planner only (403 otherwise), as CurrentScheduleExportController.
 */
class TodayScheduleExportController extends AbstractFileController
{
    use AuthUserTrait;
    use WfoRoleResolverTrait;

    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const FILTERS = ['locationId', 'subunitId', 'jobTitleId', 'empNumber'];

    private ?TodayScheduleExport $todayScheduleExport = null;

    public function getTodayScheduleExport(): TodayScheduleExport
    {
        return $this->todayScheduleExport ??= new TodayScheduleExport();
    }

    public function handle(Request $request): Response
    {
        $response = $this->getResponse();
        $userId = $this->getAuthUser()->getUserId();
        $resolver = $this->getWfoRoleResolver();
        if ($userId === null || !($resolver->isHr($userId) || $resolver->isPlanner($userId))) {
            $response->setStatusCode(Response::HTTP_FORBIDDEN);
            return $response;
        }
        $filters = [];
        foreach (self::FILTERS as $name) {
            // not a positive number: no filter
            $value = $request->query->getInt($name);
            $filters[$name] = $value > 0 ? $value : null;
        }
        $export = $this->getTodayScheduleExport();
        $content = $export->getContent($filters);
        $this->setCommonHeadersToResponse($export->getFileName(), self::CONTENT_TYPE, (string)strlen($content), $response);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContent($content);
        return $response;
    }
}
