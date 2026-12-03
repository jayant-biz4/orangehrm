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

use OrangeHRM\Admin\Api\Model\WebhookDeliveryModel;
use OrangeHRM\Admin\Dto\WebhookDeliverySearchFilterParams;
use OrangeHRM\Admin\Traits\Service\WebhookServiceTrait;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\Webhook;
use OrangeHRM\Entity\WebhookDelivery;

/**
 * Fork patch (webhooks): the delivery log of a webhook (GET), and resend (PUT {"action": "resend"}).
 */
class WebhookDeliveryAPI extends Endpoint implements CrudEndpoint
{
    use WebhookServiceTrait;

    public const PARAMETER_WEBHOOK_ID = 'webhookId';
    public const PARAMETER_ACTION = 'action';
    public const FILTER_STATUS = 'status';
    public const ACTION_RESEND = 'resend';

    public function getAll(): EndpointResult
    {
        $webhookId = $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, self::PARAMETER_WEBHOOK_ID);
        $dao = $this->getWebhookService()->getWebhookDao();
        $this->throwRecordNotFoundExceptionIfNotExist($dao->getWebhookById($webhookId), Webhook::class);
        $filterParams = new WebhookDeliverySearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setWebhookId($webhookId);
        $filterParams->setStatus(
            $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_QUERY, self::FILTER_STATUS)
        );
        return new EndpointCollectionResult(
            WebhookDeliveryModel::class,
            $dao->getDeliveries($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $dao->getDeliveryCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(self::PARAMETER_WEBHOOK_ID, new Rule(Rules::POSITIVE)),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::FILTER_STATUS, new Rule(Rules::IN, [[
                    WebhookDelivery::STATUS_PENDING,
                    WebhookDelivery::STATUS_SUCCESS,
                    WebhookDelivery::STATUS_FAILED,
                ]]))
            ),
            ...$this->getSortingAndPaginationParamsRules(WebhookDeliverySearchFilterParams::ALLOWED_SORT_FIELDS)
        );
    }

    public function update(): EndpointResult
    {
        $delivery = $this->getWebhookService()->getWebhookDao()->getDeliveryById(
            $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID)
        );
        $this->throwRecordNotFoundExceptionIfNotExist($delivery, WebhookDelivery::class);
        if ($delivery->getStatus() === WebhookDelivery::STATUS_PENDING) {
            throw $this->getBadRequestException('Delivery is still pending');
        }
        return new EndpointResourceResult(
            WebhookDeliveryModel::class,
            $this->getWebhookService()->resend($delivery)
        );
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)),
            new ParamRule(self::PARAMETER_ACTION, new Rule(Rules::IN, [[self::ACTION_RESEND]])),
        );
    }

    public function getOne(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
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
