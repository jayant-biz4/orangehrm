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

namespace OrangeHRM\Tests\Wfo\Evaluation;

use OrangeHRM\Entity\WfoAssignmentRule;
use OrangeHRM\Wfo\Evaluation\AssignmentRuleMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Fork patch (WFO)
 *
 * Sub-units (nested set): 1 Root [1, 10] > 2 Engineering [2, 5] > 3 Platform [3, 4]; 4 Sales [6, 7].
 *
 * @group Wfo
 * @group Evaluation
 */
class AssignmentRuleMatcherTest extends TestCase
{
    private const SUBUNITS = [
        1 => ['lft' => 1, 'rgt' => 10],
        2 => ['lft' => 2, 'rgt' => 5],
        3 => ['lft' => 3, 'rgt' => 4],
        4 => ['lft' => 6, 'rgt' => 7],
    ];

    private function rule(int $sortOrder, array $values = []): WfoAssignmentRule
    {
        return (new WfoAssignmentRule())
            ->setSortOrder($sortOrder)
            ->setSubunitIds($values['subunitIds'] ?? [])
            ->setIncludeChildren($values['includeChildren'] ?? true)
            ->setJobTitleMode($values['jobTitleMode'] ?? WfoAssignmentRule::JOB_TITLES_ANY)
            ->setJobTitleIds($values['jobTitleIds'] ?? [])
            ->setLocationIds($values['locationIds'] ?? [])
            ->setEmpNumbers($values['empNumbers'] ?? null);
    }

    private function employee(array $values = []): array
    {
        $subunit = isset($values['subunitId']) ? self::SUBUNITS[$values['subunitId']] : null;
        return [
            'empNumber' => $values['empNumber'] ?? 1,
            'subunitLft' => $subunit['lft'] ?? null,
            'subunitRgt' => $subunit['rgt'] ?? null,
            'jobTitleId' => $values['jobTitleId'] ?? null,
            'locationIds' => $values['locationIds'] ?? [],
        ];
    }

    private function decides(WfoAssignmentRule $rule, array $employee): bool
    {
        return (new AssignmentRuleMatcher())->match([$rule], $employee, self::SUBUNITS) === $rule;
    }

    public function testRuleWithNoCriteriaMatchesEveryone(): void
    {
        $this->assertTrue($this->decides($this->rule(1), $this->employee()));
        $this->assertTrue($this->decides($this->rule(1), $this->employee(['subunitId' => 3, 'jobTitleId' => 7])));
    }

    public function testSubunitIncludesDescendantsWhenIncludeChildrenIsOn(): void
    {
        $rule = $this->rule(1, ['subunitIds' => [2]]);
        $this->assertTrue($this->decides($rule, $this->employee(['subunitId' => 2])));
        $this->assertTrue($this->decides($rule, $this->employee(['subunitId' => 3])));
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 4])));
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 1])));
        $this->assertFalse($this->decides($rule, $this->employee()));
    }

    public function testSubunitIsExactWhenIncludeChildrenIsOff(): void
    {
        $rule = $this->rule(1, ['subunitIds' => [2], 'includeChildren' => false]);
        $this->assertTrue($this->decides($rule, $this->employee(['subunitId' => 2])));
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 3])));
    }

    public function testSubunitListMatchesAnyOfItsSubunits(): void
    {
        $rule = $this->rule(1, ['subunitIds' => [3, 4]]);
        $this->assertTrue($this->decides($rule, $this->employee(['subunitId' => 3])));
        $this->assertTrue($this->decides($rule, $this->employee(['subunitId' => 4])));
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 2])));
    }

    public function testUnknownSubunitMatchesNobody(): void
    {
        $rule = $this->rule(1, ['subunitIds' => [99]]);
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 3])));
    }

    public function testJobTitleOnly(): void
    {
        $rule = $this->rule(1, ['jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY, 'jobTitleIds' => [5, 6]]);
        $this->assertTrue($this->decides($rule, $this->employee(['jobTitleId' => 5])));
        $this->assertFalse($this->decides($rule, $this->employee(['jobTitleId' => 7])));
    }

    public function testJobTitleExcept(): void
    {
        $rule = $this->rule(1, ['jobTitleMode' => WfoAssignmentRule::JOB_TITLES_EXCEPT, 'jobTitleIds' => [5, 6]]);
        $this->assertFalse($this->decides($rule, $this->employee(['jobTitleId' => 5])));
        $this->assertTrue($this->decides($rule, $this->employee(['jobTitleId' => 7])));
    }

    public function testJobTitleAnyIgnoresTheList(): void
    {
        $rule = $this->rule(1, ['jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ANY, 'jobTitleIds' => [5]]);
        $this->assertTrue($this->decides($rule, $this->employee(['jobTitleId' => 7])));
        $this->assertTrue($this->decides($rule, $this->employee()));
    }

    /**
     * Review Focus 1
     */
    public function testEmployeeWithoutJobTitleMatchesExceptButNotOnly(): void
    {
        $except = $this->rule(1, ['jobTitleMode' => WfoAssignmentRule::JOB_TITLES_EXCEPT, 'jobTitleIds' => [5]]);
        $only = $this->rule(1, ['jobTitleMode' => WfoAssignmentRule::JOB_TITLES_ONLY, 'jobTitleIds' => [5]]);
        $this->assertTrue($this->decides($except, $this->employee()));
        $this->assertFalse($this->decides($only, $this->employee()));
    }

    public function testLocation(): void
    {
        $rule = $this->rule(1, ['locationIds' => [2, 3]]);
        $this->assertTrue($this->decides($rule, $this->employee(['locationIds' => [3]])));
        $this->assertFalse($this->decides($rule, $this->employee(['locationIds' => [1]])));
        $this->assertFalse($this->decides($rule, $this->employee()));
    }

    /**
     * Ruling D: any of the employee's locations, as in Bulk Assign
     */
    public function testLocationMatchesAnyOfTheEmployeesLocations(): void
    {
        $rule = $this->rule(1, ['locationIds' => [3]]);
        $this->assertTrue($this->decides($rule, $this->employee(['locationIds' => [1, 3]])));
        $this->assertFalse($this->decides($rule, $this->employee(['locationIds' => [1, 2]])));
        $this->assertTrue($this->decides($this->rule(1), $this->employee(['locationIds' => [1, 2]])));
    }

    public function testAllCriteriaMustMatch(): void
    {
        $rule = $this->rule(1, ['subunitIds' => [2], 'locationIds' => [3]]);
        $this->assertTrue($this->decides($rule, $this->employee(['subunitId' => 3, 'locationIds' => [3]])));
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 3, 'locationIds' => [1]])));
        $this->assertFalse($this->decides($rule, $this->employee(['subunitId' => 4, 'locationIds' => [3]])));
    }

    public function testFirstMatchingRuleWins(): void
    {
        $sales = $this->rule(1, ['subunitIds' => [4]]);
        $engineering = $this->rule(2, ['subunitIds' => [2]]);
        $everyone = $this->rule(3);
        $rules = [$sales, $engineering, $everyone];
        $matcher = new AssignmentRuleMatcher();

        $this->assertSame($engineering, $matcher->match($rules, $this->employee(['subunitId' => 3]), self::SUBUNITS));
        $this->assertSame($sales, $matcher->match($rules, $this->employee(['subunitId' => 4]), self::SUBUNITS));
        $this->assertSame($everyone, $matcher->match($rules, $this->employee(), self::SUBUNITS));
    }

    public function testNoMatchingRuleGivesNull(): void
    {
        $rules = [$this->rule(1, ['subunitIds' => [4]]), $this->rule(2, ['locationIds' => [1]])];
        $this->assertNull((new AssignmentRuleMatcher())->match($rules, $this->employee(['subunitId' => 3]), self::SUBUNITS));
        $this->assertNull((new AssignmentRuleMatcher())->match([], $this->employee(), self::SUBUNITS));
    }

    public function testNamedRuleMatchesListedEmployeeOnly(): void
    {
        $rule = $this->rule(1, ['empNumbers' => [3, 7]]);
        $this->assertTrue($this->decides($rule, $this->employee(['empNumber' => 3])));
        $this->assertTrue($this->decides($rule, $this->employee(['empNumber' => 7])));
        $this->assertFalse($this->decides($rule, $this->employee(['empNumber' => 4])));
    }

    public function testNamedRuleIgnoresOrganisationFields(): void
    {
        // Named rules never store organisation criteria; even if a row had them, only the list counts
        $rule = $this->rule(1, ['empNumbers' => [3], 'subunitIds' => [4], 'locationIds' => [9]]);
        $this->assertTrue($this->decides($rule, $this->employee(['empNumber' => 3, 'subunitId' => 2])));
        $this->assertFalse($this->decides($rule, $this->employee(['empNumber' => 4, 'subunitId' => 4, 'locationIds' => [9]])));
    }

    public function testNamedRuleBeforeOrganisationRuleWins(): void
    {
        $named = $this->rule(1, ['empNumbers' => [3]]);
        $engineering = $this->rule(2, ['subunitIds' => [2]]);
        $matcher = new AssignmentRuleMatcher();

        $this->assertSame($named, $matcher->match([$named, $engineering], $this->employee(['empNumber' => 3, 'subunitId' => 3]), self::SUBUNITS));
        $this->assertSame($engineering, $matcher->match([$named, $engineering], $this->employee(['empNumber' => 4, 'subunitId' => 3]), self::SUBUNITS));
        // Order decides: an organisation rule above it wins
        $this->assertSame($engineering, $matcher->match([$engineering, $named], $this->employee(['empNumber' => 3, 'subunitId' => 3]), self::SUBUNITS));
    }
}
