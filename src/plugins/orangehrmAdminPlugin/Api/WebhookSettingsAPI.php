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

namespace OrangeHRM\Admin\Api;

use OrangeHRM\Admin\Traits\Service\WebhookServiceTrait;
use OrangeHRM\Admin\Webhook\HostAllowlist;
use OrangeHRM\Admin\Webhook\WebhookEvents;
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;

/**
 * Fork patch (webhooks): GET the event types and the allowlist; PUT {"allowedHosts": [...]} replaces
 * the allowlist (Admin only). The allowlist can also be changed with `orangehrm:webhooks:allowlist`.
 */
class WebhookSettingsAPI extends Endpoint implements CrudEndpoint
{
    use WebhookServiceTrait;

    public const PARAMETER_ALLOWED_HOSTS = 'allowedHosts';
    public const MAX_ALLOWED_HOSTS = 100;

    public function getAll(): EndpointResult
    {
        return new EndpointResourceResult(ArrayModel::class, $this->getSettings());
    }

    public function update(): EndpointResult
    {
        $entries = $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_ALLOWED_HOSTS);
        $this->getWebhookService()->setAllowlist(new HostAllowlist($entries));
        return new EndpointResourceResult(ArrayModel::class, $this->getSettings());
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(
                self::PARAMETER_ALLOWED_HOSTS,
                new Rule(Rules::ARRAY_TYPE),
                new Rule(Rules::CALLBACK, [static fn (array $entries) => count($entries) <= self::MAX_ALLOWED_HOSTS]),
                new Rule(Rules::EACH, [new Rules\Composite\AllOf(
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::CALLBACK, [static fn (string $entry) => HostAllowlist::isValidEntry($entry)])
                )])
            )
        );
    }

    private function getSettings(): array
    {
        $eventTypes = [];
        foreach (WebhookEvents::SUBSCRIBABLE as $name => $label) {
            $eventTypes[] = ['name' => $name, 'label' => $label];
        }
        return [
            'eventTypes' => $eventTypes,
            'allowedHosts' => $this->getWebhookService()->getAllowlist()->getEntries(),
        ];
    }

    public function getOne(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection();
    }

    public function create(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    public function delete(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }
}
