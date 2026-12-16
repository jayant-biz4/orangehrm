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

namespace OrangeHRM\Wfo\Api\Model;

use OpenApi\Annotations as OA;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;

/**
 * Fork patch (WFO): an attachment's metadata (never its content; that is served by /wfo/attachments/{id})
 * @OA\Schema(
 *     schema="Wfo-AttachmentModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="fileName", type="string"),
 *     @OA\Property(property="fileType", type="string", enum={"application/pdf", "image/png", "image/jpeg"}),
 *     @OA\Property(property="fileSize", type="integer")
 * )
 */
class WfoAttachmentModel implements Normalizable
{
    private array $metadata;

    /**
     * @param array $metadata see WfoAttachmentDao::getAttachmentMetadata
     */
    public function __construct(array $metadata)
    {
        $this->metadata = $metadata;
    }

    public function toArray(): array
    {
        return [
            'id' => (int)$this->metadata['id'],
            'fileName' => $this->metadata['fileName'],
            'fileType' => $this->metadata['fileType'],
            'fileSize' => (int)$this->metadata['fileSize'],
        ];
    }
}
