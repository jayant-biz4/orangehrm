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

namespace OrangeHRM\Wfo\Api;

use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\CrudEndpoint;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointCollectionResult;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\Exception\NotImplementedException;
use OrangeHRM\Core\Api\V2\ParameterBag;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Wfo\Api\Model\WfoJobTitleDefaultModel;
use OrangeHRM\Wfo\Traits\Service\PolicyServiceTrait;

/**
 * Fork patch (WFO)
 * GET lists the job titles with their default policy; PUT sets or removes one default.
 */
class WfoJobTitleDefaultAPI extends Endpoint implements CrudEndpoint
{
    use PolicyServiceTrait;

    public const PARAMETER_JOB_TITLE_ID = 'jobTitleId';
    public const PARAMETER_POLICY_ID = 'policyId';

    /**
     * @OA\Get(
     *     path="/api/v2/wfo/job-title-defaults",
     *     tags={"WFO/Policies"},
     *     summary="List job titles with their default WFO policy",
     *     operationId="list-wfo-job-title-defaults",
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Wfo-JobTitleDefaultModel")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="total", type="integer"))
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function getAll(): EndpointCollectionResult
    {
        $rows = $this->getPolicyService()->getWfoPolicyDao()->getJobTitleDefaultRows();
        return new EndpointCollectionResult(
            WfoJobTitleDefaultModel::class,
            $rows,
            new ParameterBag([CommonParams::PARAMETER_TOTAL => count($rows)])
        );
    }

    public function getValidationRuleForGetAll(): ParamRuleCollection
    {
        return new ParamRuleCollection();
    }

    /**
     * @OA\Put(
     *     path="/api/v2/wfo/job-title-defaults",
     *     tags={"WFO/Policies"},
     *     summary="Set or remove the default WFO policy of a job title",
     *     description="policyId null removes the default. The policy must be active (422).",
     *     operationId="update-wfo-job-title-default",
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             type="object",
     *             required={"jobTitleId"},
     *             @OA\Property(property="jobTitleId", type="integer"),
     *             @OA\Property(property="policyId", type="integer", nullable=true)
     *         )
     *     ),
     *     @OA\Response(
     *         response="200",
     *         description="Success",
     *         @OA\JsonContent(
     *             @OA\Property(property="data", ref="#/components/schemas/Wfo-JobTitleDefaultModel"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     *
     * @inheritDoc
     */
    public function update(): EndpointResourceResult
    {
        $body = RequestParams::PARAM_TYPE_BODY;
        $jobTitleId = $this->getRequestParams()->getInt($body, self::PARAMETER_JOB_TITLE_ID);
        $this->getPolicyService()->setJobTitleDefault(
            $jobTitleId,
            $this->getRequestParams()->getIntOrNull($body, self::PARAMETER_POLICY_ID)
        );
        $rows = array_values(array_filter(
            $this->getPolicyService()->getWfoPolicyDao()->getJobTitleDefaultRows(),
            fn (array $row) => $row['jobTitleId'] === $jobTitleId
        ));
        return new EndpointResourceResult(WfoJobTitleDefaultModel::class, $rows[0]);
    }

    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            $this->getValidationDecorator()->requiredParamRule(
                new ParamRule(self::PARAMETER_JOB_TITLE_ID, new Rule(Rules::POSITIVE))
            ),
            // null (or no value) removes the default
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_POLICY_ID, new Rule(Rules::POSITIVE))
            ),
        );
    }

    public function create(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForCreate(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    public function getOne(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }

    public function delete(): EndpointResourceResult
    {
        throw new NotImplementedException();
    }

    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw new NotImplementedException();
    }
}
