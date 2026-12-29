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

namespace OrangeHRM\Tests\Wfo\Migration;

use OrangeHRM\Config\Config;
use OrangeHRM\Tests\Util\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Yaml\Yaml;

/**
 * LangStringHelper::insertOrUpdateLangStrings finds a row by value in any group and moves it, so a wfo value that
 * repeats another lang string's value hijacks that row (and breaks the other screens' labels)
 *
 * @group Wfo
 * @group Migration
 */
class WfoLangStringTest extends TestCase
{
    private const WFO_YAML = 'Fork/Wfo/lang-string/wfo.yaml';

    /**
     * @return array<string, string[]> value => unit ids
     */
    private function valuesOf(string $file): array
    {
        $values = [];
        foreach (Yaml::parseFile($file)['langStrings'] ?? [] as $langString) {
            $values[$langString['value']][] = $langString['unitId'];
        }
        return $values;
    }

    public function testWfoValuesAreUniqueWithinWfoYaml(): void
    {
        $duplicates = [];
        $migrationDir = Config::get(Config::SRC_DIR) . '/../installer/Migration/';
        foreach ($this->valuesOf($migrationDir . self::WFO_YAML) as $value => $unitIds) {
            if (count(array_unique($unitIds)) > 1) {
                $duplicates[] = $value . ' => ' . implode(', ', $unitIds);
            }
        }
        $this->assertSame([], $duplicates, 'Values repeated within wfo.yaml');
    }

    public function testWfoValuesDoNotRepeatAnyOtherLangString(): void
    {
        $migrationDir = realpath(Config::get(Config::SRC_DIR) . '/../installer/Migration') . '/';
        $wfo = $this->valuesOf($migrationDir . self::WFO_YAML);

        $clashes = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationDir));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', (string)$file);
            if (!str_ends_with($path, '.yaml') || !str_contains($path, '/lang-string/')) {
                continue;
            }
            if (str_ends_with($path, self::WFO_YAML)) {
                continue;
            }
            foreach ($this->valuesOf($path) as $value => $unitIds) {
                if (isset($wfo[$value])) {
                    $clashes[] = $value . ': wfo.' . implode(', wfo.', $wfo[$value]) . ' vs '
                        . substr($path, strlen($migrationDir)) . '::' . implode(', ', $unitIds);
                }
            }
        }
        $this->assertSame([], $clashes, 'wfo.yaml values that another lang string already has');
    }
}
