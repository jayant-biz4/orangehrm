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
use OrangeHRM\Wfo\Dao\WfoScheduleUploadDao;
use OrangeHRM\Wfo\Service\ScheduleFileStore;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO)
 * GET /wfo/export/schedule-uploads/{id}/file: the original file of an upload, under its own file name. The stored
 * files are not reachable from the web, so this is the only way to them. WFO HR and WFO Planner only (403 otherwise).
 */
class ScheduleUploadFileController extends AbstractFileController
{
    use AuthUserTrait;
    use WfoRoleResolverTrait;

    private const CONTENT_TYPES = [
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv',
    ];

    private ?ScheduleFileStore $fileStore = null;
    private ?WfoScheduleUploadDao $wfoScheduleUploadDao = null;

    public function getFileStore(): ScheduleFileStore
    {
        return $this->fileStore ??= new ScheduleFileStore();
    }

    public function setFileStore(ScheduleFileStore $fileStore): void
    {
        $this->fileStore = $fileStore;
    }

    public function getWfoScheduleUploadDao(): WfoScheduleUploadDao
    {
        return $this->wfoScheduleUploadDao ??= new WfoScheduleUploadDao();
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
        $id = filter_var($request->attributes->get('id'), FILTER_VALIDATE_INT);
        $upload = $id === false ? null : $this->getWfoScheduleUploadDao()->getUpload($id);
        $content = $upload === null ? null : $this->getFileStore()->read($upload->getStoredName());
        if ($upload === null || $content === null) {
            $response->setStatusCode(Response::HTTP_NOT_FOUND);
            return $response;
        }
        // The name came from the uploader: no control characters or quotes in the header
        $fileName = trim(preg_replace('/[\x00-\x1F\x7F"\\\\]+/', '', $upload->getFileName()) ?? '');
        $fileName = $fileName === '' ? 'schedule-upload' : $fileName;
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $this->setCommonHeadersToResponse(
            $fileName,
            self::CONTENT_TYPES[$extension] ?? 'application/octet-stream',
            (string)strlen($content),
            $response
        );
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContent($content);
        return $response;
    }
}
