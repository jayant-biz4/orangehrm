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
use OrangeHRM\Wfo\Service\PostingUploadService;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO)
 * The client postings upload template. File routes are not covered by screen permissions: WFO HR is checked here.
 */
class ClientPostingTemplateController extends AbstractFileController
{
    use AuthUserTrait;
    use WfoRoleResolverTrait;

    public const FILE_NAME = 'wfo-client-posting-template.xlsx';

    private ?PostingUploadService $postingUploadService = null;

    public function getPostingUploadService(): PostingUploadService
    {
        return $this->postingUploadService ??= new PostingUploadService();
    }

    public function handle(Request $request): Response
    {
        $response = $this->getResponse();
        $userId = $this->getAuthUser()->getUserId();
        if ($userId === null || !$this->getWfoRoleResolver()->isHr($userId)) {
            $response->setStatusCode(Response::HTTP_FORBIDDEN);
            return $response;
        }
        $content = $this->getPostingUploadService()->getTemplate();
        $this->setCommonHeadersToResponse(
            self::FILE_NAME,
            ScheduleTemplateController::CONTENT_TYPE,
            (string)strlen($content),
            $response
        );
        // The template lists employees: don't let shared caches keep it
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContent($content);
        return $response;
    }
}
