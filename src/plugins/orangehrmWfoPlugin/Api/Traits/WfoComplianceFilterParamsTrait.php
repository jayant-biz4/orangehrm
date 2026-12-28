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
use OrangeHRM\Wfo\Dto\WfoComplianceReportSearchFilterParams;

/**
 * Fork patch (WFO): the date range, snapshot and policy filters of the compliance report and its drill-down
 */
trait WfoComplianceFilterParamsTrait
{
    protected function getComplianceFilterParams(): WfoComplianceReportSearchFilterParams
    {
        $query = RequestParams::PARAM_TYPE_QUERY;
        $params = $this->getRequestParams();
        $filterParams = new WfoComplianceReportSearchFilterParams();
        $this->setSortingAndPaginationParams($filterParams);
        $filterParams->setFromDate($params->getDateTime($query, 'fromDate')->format('Y-m-d'));
        $filterParams->setToDate($params->getDateTime($query, 'toDate')->format('Y-m-d'));
        $filterParams->setLocationId($params->getIntOrNull($query, 'locationId'));
        $filterParams->setSubunitId($params->getIntOrNull($query, 'subunitId'));
        $filterParams->setJobTitleId($params->getIntOrNull($query, 'jobTitleId'));
        $filterParams->setPolicyId($params->getIntOrNull($query, 'policyId'));
        return $filterParams;
    }

    /**
     * @return ParamRule[] with the paging rules
     */
    protected function getComplianceFilterRules(): array
    {
        $decorator = $this->getValidationDecorator();
        $fromDate = $this->getRequestParams()->getStringOrNull(RequestParams::PARAM_TYPE_QUERY, 'fromDate');
        return [
            $decorator->requiredParamRule(new ParamRule('fromDate', new Rule(Rules::API_DATE))),
            $decorator->requiredParamRule(new ParamRule(
                'toDate',
                new Rule(Rules::API_DATE),
                new Rule(Rules::CALLBACK, [fn ($toDate) => $fromDate === null || $toDate >= $fromDate])
            )),
            $decorator->notRequiredParamRule(new ParamRule('locationId', new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule('subunitId', new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule('jobTitleId', new Rule(Rules::POSITIVE))),
            $decorator->notRequiredParamRule(new ParamRule('policyId', new Rule(Rules::POSITIVE))),
            ...$this->getSortingAndPaginationParamsRules([], true),
        ];
    }
}
