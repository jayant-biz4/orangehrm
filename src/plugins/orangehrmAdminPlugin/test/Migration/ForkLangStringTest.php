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

namespace OrangeHRM\Tests\Admin\Migration;

use OrangeHRM\Config\Config;
use OrangeHRM\Tests\Util\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Yaml\Yaml;

/**
 * LangStringHelper::insertOrUpdateLangStrings finds a row by its value in any group and moves it to the new
 * group and unit id, so a fork lang string whose value equals any other lang string's value takes that row over
 * and breaks the other screens' labels (seen live: general.generate shown as a raw key).
 *
 * @group Admin
 * @group Migration
 */
class ForkLangStringTest extends TestCase
{
    /**
     * @return array<string, string[]> value => "group.unitId" keys, over every lang-string yaml
     */
    private function allValues(string $migrationDir, bool $forkOnly): array
    {
        $values = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationDir));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string)$file);
            if (!str_ends_with($path, '.yaml') || !str_contains($path, '/lang-string/')) {
                continue;
            }
            if ($forkOnly && !str_contains($path, '/Fork/')) {
                continue;
            }
            $group = basename($path, '.yaml');
            foreach (Yaml::parseFile($path)['langStrings'] ?? [] as $langString) {
                $values[$langString['value']][] = $group . '.' . $langString['unitId'];
            }
        }
        return $values;
    }

    public function testForkValuesDoNotRepeatAnotherLangString(): void
    {
        $migrationDir = realpath(Config::get(Config::SRC_DIR) . '/../installer/Migration') . '/';
        $all = $this->allValues($migrationDir, false);
        $clashes = [];
        foreach (array_keys($this->allValues($migrationDir, true)) as $value) {
            $keys = array_unique($all[$value]);
            if (count($keys) > 1) {
                sort($keys);
                $clashes[] = $value . ': ' . implode(', ', $keys);
            }
        }
        sort($clashes);
        $this->assertSame([], $clashes, 'Fork lang string values that another lang string already has');
    }
}
