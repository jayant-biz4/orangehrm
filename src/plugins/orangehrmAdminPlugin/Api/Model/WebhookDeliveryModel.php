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

namespace OrangeHRM\Admin\Api\Model;

use DateTime;
use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\WebhookDelivery;

/**
 * @OA\Schema(
 *     schema="Admin-WebhookDeliveryModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="eventId", type="string"),
 *     @OA\Property(property="eventType", type="string"),
 *     @OA\Property(property="status", type="string"),
 *     @OA\Property(property="attempts", type="integer"),
 *     @OA\Property(property="responseCode", type="integer"),
 *     @OA\Property(property="error", type="string"),
 *     @OA\Property(property="createdAt", type="string", description="UTC, ISO 8601"),
 *     @OA\Property(property="lastAttemptAt", type="string"),
 *     @OA\Property(property="nextAttemptAt", type="string"),
 *     @OA\Property(property="payload", type="string")
 * )
 */
class WebhookDeliveryModel implements Normalizable
{
    private WebhookDelivery $delivery;

    public function __construct(WebhookDelivery $delivery)
    {
        $this->delivery = $delivery;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->delivery->getId(),
            'eventId' => $this->delivery->getEventId(),
            'eventType' => $this->delivery->getEventType(),
            'status' => $this->delivery->getStatus(),
            'attempts' => $this->delivery->getAttempts(),
            'responseCode' => $this->delivery->getResponseCode(),
            'error' => $this->delivery->getError(),
            'createdAt' => self::format($this->delivery->getCreatedAt()),
            'lastAttemptAt' => self::format($this->delivery->getLastAttemptAt()),
            'nextAttemptAt' => self::format($this->delivery->getNextAttemptAt()),
            'payload' => $this->delivery->getPayload(),
        ];
    }

    private static function format(?DateTime $dateTime): ?string
    {
        return $dateTime === null ? null : $dateTime->format('Y-m-d\TH:i:s\Z');
    }
}
