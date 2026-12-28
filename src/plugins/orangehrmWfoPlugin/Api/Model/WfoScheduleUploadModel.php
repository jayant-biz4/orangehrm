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
 * Fork patch (WFO)
 * One row of the Uploads list (and the header of the detail). Built from what ScheduleUploadService::getUploads()
 * returns: {upload, status, replacedOn, uploadedBy}.
 *
 * @OA\Schema(
 *     schema="Wfo-ScheduleUploadModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="location", type="object",
 *     @OA\Property(property="id", type="integer"), @OA\Property(property="name", type="string")),
 *     @OA\Property(property="subunit", type="object",
 *     @OA\Property(property="id", type="integer"), @OA\Property(property="name", type="string")),
 *     @OA\Property(property="effectiveFrom", type="string", format="date"),
 *     @OA\Property(property="status", type="string", enum={"CURRENT", "UPCOMING", "REPLACED"}),
 *     @OA\Property(property="replacedOn", type="string", format="date", nullable=true),
 *     @OA\Property(property="rowCount", type="integer"),
 *     @OA\Property(property="savedCount", type="integer"),
 *     @OA\Property(property="failedCount", type="integer"),
 *     @OA\Property(property="fileName", type="string"),
 *     @OA\Property(property="uploadedBy", type="object",
 *     @OA\Property(property="empNumber", type="integer", nullable=true), @OA\Property(property="name", type="string")),
 *     @OA\Property(property="uploadedAt", type="string", description="UTC, Y-m-d H:i:s")
 * )
 */
class WfoScheduleUploadModel implements Normalizable
{
    /**
     * @var array{upload: \OrangeHRM\Entity\WfoScheduleUpload, status: string, replacedOn: string|null, uploadedBy: array}
     */
    private array $item;

    public function __construct(array $item)
    {
        $this->item = $item;
    }

    public function toArray(): array
    {
        return self::headerOf($this->item);
    }

    public static function headerOf(array $item): array
    {
        $upload = $item['upload'];
        return [
            'id' => $upload->getId(),
            // null id and name: the location / sub-unit was deleted (the UI says so)
            'location' => ['id' => $upload->getLocation()?->getId(), 'name' => $upload->getLocation()?->getName()],
            'subunit' => ['id' => $upload->getSubunit()?->getId(), 'name' => $upload->getSubunit()?->getName()],
            'effectiveFrom' => $upload->getEffectiveFrom()->format('Y-m-d'),
            'status' => $item['status'],
            'replacedOn' => $item['replacedOn'],
            'rowCount' => $upload->getRowCount(),
            'savedCount' => $upload->getSavedCount(),
            'failedCount' => $upload->getFailedCount(),
            'fileName' => $upload->getFileName(),
            'uploadedBy' => $item['uploadedBy'],
            'uploadedAt' => $upload->getCreatedAt()->format('Y-m-d H:i:s'),
        ];
    }
}
