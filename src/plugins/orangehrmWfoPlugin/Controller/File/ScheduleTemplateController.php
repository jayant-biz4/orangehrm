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

use DateTime;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Controller\AbstractFileController;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Location;
use OrangeHRM\Entity\Subunit;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Wfo\Service\ScheduleUploadService;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO)
 * The schedule upload template. File routes are not covered by screen permissions: WFO HR is checked here.
 */
class ScheduleTemplateController extends AbstractFileController
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use WfoRoleResolverTrait;

    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private ?ScheduleUploadService $scheduleUploadService = null;

    public function getScheduleUploadService(): ScheduleUploadService
    {
        return $this->scheduleUploadService ??= new ScheduleUploadService();
    }

    public function handle(Request $request): Response
    {
        $response = $this->getResponse();
        $userId = $this->getAuthUser()->getUserId();
        $resolver = $this->getWfoRoleResolver();
        // WFO HR and WFO Planner (schedule uploads)
        if ($userId === null || !($resolver->isHr($userId) || $resolver->isPlanner($userId))) {
            $response->setStatusCode(Response::HTTP_FORBIDDEN);
            return $response;
        }
        $locationId = filter_var($request->query->get('locationId'), FILTER_VALIDATE_INT);
        $subunitId = filter_var($request->query->get('subunitId'), FILTER_VALIDATE_INT);
        $date = DateTime::createFromFormat('!Y-m-d', (string)$request->query->get('effectiveFrom'));
        if (!$locationId || !$subunitId || $locationId < 1 || $subunitId < 1 || $date === false
            || $date->format('Y-m-d') !== $request->query->get('effectiveFrom') || $date->format('N') !== '1') {
            $response->setStatusCode(Response::HTTP_BAD_REQUEST);
            return $response;
        }
        try {
            $content = $this->getScheduleUploadService()->getTemplate($locationId, $subunitId, $date);
        } catch (InvalidParamException $e) {
            $response->setStatusCode(Response::HTTP_NOT_FOUND);
            return $response;
        }
        $this->setCommonHeadersToResponse(
            $this->getFileName($locationId, $subunitId, $date),
            self::CONTENT_TYPE,
            (string)strlen($content),
            $response
        );
        // The template lists employees: don't let shared caches keep it
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContent($content);
        return $response;
    }

    private function getFileName(int $locationId, int $subunitId, DateTime $date): string
    {
        $location = $this->getRepository(Location::class)->find($locationId);
        $subunit = $this->getRepository(Subunit::class)->find($subunitId);
        return implode('-', [
            'wfo-schedule-template',
            $this->slug($location->getName()),
            $this->slug($subunit->getName()),
            $date->format('Y-m-d'),
        ]) . '.xlsx';
    }

    private function slug(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) ?? '', '-');
    }
}
