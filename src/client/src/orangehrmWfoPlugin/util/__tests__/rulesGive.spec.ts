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
// Fork patch (WFO)
import {describeRulesGive} from '../rulesGive';

const $t = (key: string, params?: Record<string, unknown>) =>
  params ? `${key}${JSON.stringify(params)}` : key;

describe('orangehrmWfoPlugin/util/rulesGive', () => {
  it('names the policy and the deciding rule', () => {
    expect(
      describeRulesGive(
        {policyName: 'Remote block', exempt: false, rule: 2},
        $t,
      ),
    ).toBe('wfo.rules_give_rule{"policy":"Remote block","n":2}');
  });

  it('shows Exempt from a rule', () => {
    expect(
      describeRulesGive({policyName: null, exempt: true, rule: 1}, $t),
    ).toBe('wfo.rules_give_rule{"policy":"wfo.exempt","n":1}');
  });

  it('shows the Everyone else default', () => {
    expect(
      describeRulesGive(
        {policyName: 'Standard', exempt: false, rule: null},
        $t,
      ),
    ).toBe('wfo.everyone_else: Standard');
  });

  it('says when nothing decides', () => {
    expect(describeRulesGive(null, $t)).toBe('wfo.rules_give_nothing');
  });
});
