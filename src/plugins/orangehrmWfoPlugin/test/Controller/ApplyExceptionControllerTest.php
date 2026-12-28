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

namespace OrangeHRM\Tests\Wfo\Controller;

use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Wfo\Controller\ApplyExceptionController;

/**
 * The query values the WFO Exceptions page takes as props
 * @group Wfo
 * @group Controller
 */
class ApplyExceptionControllerTest extends TestCase
{
    public function testDate(): void
    {
        $this->assertSame('2027-01-12', ApplyExceptionController::validDate('2027-01-12'));
        foreach (['abc', '', '2027-02-30', '2027-1-2', '12-01-2027', ['2027-01-12'], null, '2027-01-12 '] as $value) {
            $this->assertNull(ApplyExceptionController::validDate($value), var_export($value, true));
        }
    }

    public function testId(): void
    {
        $this->assertSame(7, ApplyExceptionController::validId('7'));
        foreach (['0', '-3', 'abc', '', '1.5', '99999999999999999999', ['7'], null] as $value) {
            $this->assertNull(ApplyExceptionController::validId($value), var_export($value, true));
        }
    }
}
