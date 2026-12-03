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

use DateTime;
use DateTimeZone;
use OrangeHRM\Admin\Api\Model\WebhookModel;
use OrangeHRM\Admin\Dto\WebhookSearchFilterParams;
use OrangeHRM\Admin\Traits\Service\WebhookServiceTrait;
use OrangeHRM\Admin\Webhook\WebhookEvents;
use OrangeHRM\Admin\Webhook\WebhookSender;
use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Api\V2\Validator\Rules\EntityUniquePropertyOption;
use OrangeHRM\Entity\Webhook;

/**
 * Fork patch (webhooks): admin CRUD. The secret is write-only; on update an empty or missing
 * secret keeps the current one.
 */
class WebhookAPI extends Endpoint implements CrudEndpoint
{
    use WebhookServiceTrait;

    public const PARAMETER_NAME = 'name';
    public const PARAMETER_URL = 'url';
    public const PARAMETER_SECRET_HEADER = 'secretHeader';
    public const PARAMETER_SECRET = 'secret';
    public const PARAMETER_EVENTS = 'events';
    public const PARAMETER_ENABLED = 'enabled';

    public const PARAM_RULE_NAME_MAX_LENGTH = 100;
    public const PARAM_RULE_URL_MAX_LENGTH = 2000;
    public const PARAM_RULE_SECRET_MIN_LENGTH = 16;
    public const PARAM_RULE_SECRET_MAX_LENGTH = 255;
    public const SECRET_HEADER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/';
    /** Headers OrangeHRM sets itself */
    public const RESERVED_HEADERS = ['content-type', 'content-length', 'host', 'user-agent', 'connection',
        'transfer-encoding'];

    public function getAll(): EndpointResult
    {
        $filterParams = new WebhookSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $dao = $this->getWebhookService()->getWebhookDao();
        return new EndpointCollectionResult(
            WebhookModel::class,
            $dao->getWebhooks($filterParams),
            new ParameterBag([CommonParams::PARAMETER_TOTAL => $dao->getWebhookCount($filterParams)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            ...$this->getSortingAndPaginationParamsRules(WebhookSearchFilterParams::ALLOWED_SORT_FIELDS)
        );
    }

    public function getOne(): EndpointResult
    {
        return new EndpointResourceResult(WebhookModel::class, $this->getWebhookOrThrow());
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE)));
    }

    public function create(): EndpointResult
    {
        $webhook = new Webhook();
        $webhook->setCreatedAt(new DateTime('now', new DateTimeZone('UTC')));
        $this->setWebhookParams($webhook);
        return new EndpointResourceResult(WebhookModel::class, $this->getWebhookService()->getWebhookDao()->saveWebhook($webhook));
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        return new ParamRuleCollection(...array_merge(
            $this->getBodyRules(null),
            [new ParamRule(self::PARAMETER_SECRET, ...$this->getSecretRules())]
        ));
    }

    public function update(): EndpointResult
    {
        $webhook = $this->getWebhookOrThrow();
        $this->setWebhookParams($webhook);
        return new EndpointResourceResult(WebhookModel::class, $this->getWebhookService()->getWebhookDao()->saveWebhook($webhook));
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        $uniqueOption = new EntityUniquePropertyOption();
        $uniqueOption->setIgnoreId($this->getAttributeId());
        return new ParamRuleCollection(...array_merge(
            [new ParamRule(CommonParams::PARAMETER_ID, new Rule(Rules::POSITIVE))],
            $this->getBodyRules($uniqueOption),
            [$this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_SECRET, ...$this->getSecretRules())
            )]
        ));
    }

    public function delete(): EndpointResult
    {
        $dao = $this->getWebhookService()->getWebhookDao();
        $ids = $dao->getExistingWebhookIds(
            $this->getRequestParams()->getArray(RequestParams::PARAM_TYPE_BODY, CommonParams::PARAMETER_IDS)
        );
        $this->throwRecordNotFoundExceptionIfEmptyIds($ids);
        $dao->deleteWebhooks($ids);
        return new EndpointResourceResult(ArrayModel::class, $ids);
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_IDS, new Rule(Rules::INT_ARRAY))
        );
    }

    private function getWebhookOrThrow(): Webhook
    {
        $webhook = $this->getWebhookService()->getWebhookDao()->getWebhookById(
            $this->getRequestParams()->getInt(RequestParams::PARAM_TYPE_ATTRIBUTE, CommonParams::PARAMETER_ID)
        );
        $this->throwRecordNotFoundExceptionIfNotExist($webhook, Webhook::class);
        return $webhook;
    }

    private function setWebhookParams(Webhook $webhook): void
    {
        $params = $this->getRequestParams();
        $webhook->setName($params->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_NAME));
        $webhook->setUrl(trim($params->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_URL)));
        $webhook->setSecretHeader($params->getString(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_SECRET_HEADER));
        $webhook->setEvents($params->getArray(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_EVENTS));
        $webhook->setEnabled($params->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_ENABLED, true));
        $webhook->setUpdatedAt(new DateTime('now', new DateTimeZone('UTC')));
        $secret = $params->getStringOrNull(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_SECRET);
        if ($secret !== null && $secret !== '') {
            $this->getWebhookService()->setSecret($webhook, $secret);
        }
    }

    /**
     * @return ParamRule[]
     */
    private function getBodyRules(?EntityUniquePropertyOption $uniqueOption): array
    {
        $allowlist = $this->getWebhookService()->getAllowlist();
        return [
            new ParamRule(
                self::PARAMETER_NAME,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::LENGTH, [null, self::PARAM_RULE_NAME_MAX_LENGTH]),
                new Rule(Rules::ENTITY_UNIQUE_PROPERTY, [Webhook::class, 'name', $uniqueOption])
            ),
            new ParamRule(
                self::PARAMETER_URL,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::LENGTH, [null, self::PARAM_RULE_URL_MAX_LENGTH]),
                new Rule(Rules::CALLBACK, [
                    static fn ($url) => WebhookSender::validateUrl(trim((string)$url), $allowlist) === null
                ])
            ),
            new ParamRule(
                self::PARAMETER_SECRET_HEADER,
                new Rule(Rules::STRING_TYPE),
                new Rule(Rules::REGEX, [self::SECRET_HEADER_PATTERN]),
                new Rule(Rules::CALLBACK, [
                    static fn ($header) => !in_array(strtolower((string)$header), self::RESERVED_HEADERS, true)
                        && stripos((string)$header, 'x-orangehrm-') !== 0
                ])
            ),
            new ParamRule(
                self::PARAMETER_EVENTS,
                new Rule(Rules::ARRAY_TYPE),
                new Rule(Rules::NOT_EMPTY),
                new Rule(Rules::EACH, [new Rules\Composite\AllOf(
                    new Rule(Rules::IN, [array_keys(WebhookEvents::SUBSCRIBABLE)])
                )])
            ),
            // Optional: BOOL_VAL accepts a missing value (null), which keeps the default (enabled)
            new ParamRule(self::PARAMETER_ENABLED, new Rule(Rules::BOOL_VAL)),
        ];
    }

    /**
     * @return Rule[]
     */
    private function getSecretRules(): array
    {
        return [
            new Rule(Rules::STRING_TYPE),
            new Rule(Rules::LENGTH, [self::PARAM_RULE_SECRET_MIN_LENGTH, self::PARAM_RULE_SECRET_MAX_LENGTH]),
            // Sent as a header value: no control characters
            new Rule(Rules::REGEX, ['/^[\x21-\x7E]+$/']),
        ];
    }
}
