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

export interface RulesGive {
  policyName: string | null;
  exempt: boolean;
  // The deciding rule's number; null when the default policy (Everyone else) decides
  rule: number | null;
}

type Translate = (key: string, params?: Record<string, unknown>) => string;

/**
 * What the assignment rules give an employee, in words: "Remote block (rule 2)", "Everyone else: Standard",
 * or that no rule matches and no default is set
 */
export const describeRulesGive = (
  rulesGive: RulesGive | null,
  $t: Translate,
): string => {
  if (rulesGive === null) return $t('wfo.rules_give_nothing');
  const policy = rulesGive.exempt
    ? $t('wfo.exempt')
    : rulesGive.policyName ?? '';
  if (rulesGive.rule === null) return `${$t('wfo.everyone_else')}: ${policy}`;
  return $t('wfo.rules_give_rule', {policy, n: rulesGive.rule});
};
