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

namespace OrangeHRM\Wfo\Api\Traits;

use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Wfo\Service\ExceptionService;

/**
 * Fork patch (WFO): the apply body of /my/exceptions and of WfoHr's POST on behalf (/exceptions)
 */
trait WfoExceptionApplyParamsTrait
{
    /**
     * The apply body
     */
    protected function getApplyData(): array
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $params = $this->getRequestParams();
        return [
            'date' => $params->getDateTime($body, 'date'),
            'category' => $params->getString($body, 'category'),
            'reason' => $params->getString($body, 'reason'),
            'makeupDate' => $params->getDateTimeOrNull($body, 'makeupDate'),
        ];
    }

    /**
     * @return ParamRule[]
     */
    protected function getApplyRules(): array
    {
        $decorator = $this->getValidationDecorator();
        return [
            $decorator->requiredParamRule(new ParamRule('date', new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(
                new ParamRule('category', new Rule(Rules::IN, [WfoException::CATEGORIES]))
            ),
            $decorator->requiredParamRule(
                new ParamRule(
                    'reason',
                    new Rule(Rules::STRING_TYPE),
                    new Rule(Rules::LENGTH, [1, ExceptionService::TEXT_MAX_LENGTH])
                )
            ),
            $decorator->notRequiredParamRule(
                new ParamRule('makeupDate', new Rule(Rules::API_DATE)),
                true
            ),
        ];
    }
}
