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

use OrangeHRM\Core\Api\V2\Serializer\Normalizable;
use OrangeHRM\Entity\Webhook;

/**
 * @OA\Schema(
 *     schema="Admin-WebhookModel",
 *     type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="url", type="string"),
 *     @OA\Property(property="secretHeader", type="string"),
 *     @OA\Property(property="events", type="array", @OA\Items(type="string")),
 *     @OA\Property(property="enabled", type="boolean")
 * )
 */
class WebhookModel implements Normalizable
{
    private Webhook $webhook;

    public function __construct(Webhook $webhook)
    {
        $this->webhook = $webhook;
    }

    /**
     * The secret is never returned.
     */
    public function toArray(): array
    {
        return [
            'id' => $this->webhook->getId(),
            'name' => $this->webhook->getName(),
            'url' => $this->webhook->getUrl(),
            'secretHeader' => $this->webhook->getSecretHeader(),
            'events' => $this->webhook->getEvents(),
            'enabled' => $this->webhook->isEnabled(),
        ];
    }
}
