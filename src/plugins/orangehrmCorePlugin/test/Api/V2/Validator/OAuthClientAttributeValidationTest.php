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

namespace OrangeHRM\Tests\Core\Api\V2\Validator;

use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Api\V2\Validator\Validator;
use OrangeHRM\Tests\Util\TestCase;

/**
 * Fork patch (attendance sources): OAuthSubscriber puts the token's client id in the request attributes; strict
 * validation must not see it as an unexpected parameter
 * @group Core
 */
class OAuthClientAttributeValidationTest extends TestCase
{
    public function testOAuthClientIdAttributeIsNotUnexpected(): void
    {
        $rules = new ParamRuleCollection(new ParamRule('note', new Rule(Rules::STRING_TYPE)));
        $this->assertTrue(Validator::validate(['note' => 'x', '_oauth_client_id' => 5], $rules));
    }
}
