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
use OrangeHRM\Entity\WfoAttachmentAccess;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Wfo\Service\AttachmentService;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Fork patch (WFO)
 * /wfo/attachments/{id}: file routes are not covered by screen permissions, so access is checked here (T-R9):
 * the owner, WfoHr and WfoViewer; anyone else gets 404, as on /my/* (T-R26). PDFs are always downloaded;
 * PNG/JPEG are shown inline with ?view=1 (T-R27). Each read writes one access row in the same transaction.
 */
class WfoAttachmentController extends AbstractFileController
{
    use AuthUserTrait;
    use WfoRoleResolverTrait;

    public const PARAMETER_VIEW = 'view';

    private ?AttachmentService $attachmentService = null;

    public function getAttachmentService(): AttachmentService
    {
        return $this->attachmentService ??= new AttachmentService();
    }

    public function handle(Request $request): Response
    {
        $response = $this->getResponse();
        $id = (int)$request->attributes->get('id');
        $metadata = $this->getAttachmentService()->getWfoAttachmentDao()->getAttachmentMetadataById($id);
        if ($metadata === null || !$this->canRead((int)$metadata['empNumber'])) {
            $response->setStatusCode(Response::HTTP_NOT_FOUND);
            return $response;
        }
        $inline = $request->query->getBoolean(self::PARAMETER_VIEW)
            && in_array($metadata['fileType'], AttachmentService::INLINE_TYPES, true);
        $content = $this->getAttachmentService()->readContent(
            $id,
            $inline ? WfoAttachmentAccess::ACTION_VIEW : WfoAttachmentAccess::ACTION_DOWNLOAD
        );

        $response->headers->set('Content-Type', $metadata['fileType']);
        $response->headers->set('Content-Length', (string)strlen($content));
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $metadata['fileName'],
            $this->getFallbackFileName($metadata['fileName'])
        ));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', 'sandbox');
        $response->setContent($content);
        return $response;
    }

    private function canRead(int $ownerEmpNumber): bool
    {
        $authUser = $this->getAuthUser();
        if ($authUser->getEmpNumber() === $ownerEmpNumber) {
            return true;
        }
        $userId = $authUser->getUserId();
        $resolver = $this->getWfoRoleResolver();
        return $userId !== null && ($resolver->isHr($userId) || $resolver->isViewer($userId));
    }

    /**
     * An ASCII filename for the plain `filename` parameter (the UTF-8 one goes in `filename*`)
     */
    private function getFallbackFileName(string $fileName): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', $fileName);
        return $ascii === '' ? 'attachment' : $ascii;
    }
}
