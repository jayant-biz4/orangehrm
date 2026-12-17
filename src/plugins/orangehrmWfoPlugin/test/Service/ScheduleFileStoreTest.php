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

namespace OrangeHRM\Tests\Wfo\Service;

use OrangeHRM\Wfo\Service\ScheduleFileStore;
use PHPUnit\Framework\TestCase;

/**
 * @group Wfo
 * @group Service
 */
class ScheduleFileStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wfo-uploads-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testStoreWritesUuidNamedFileWithDenyHtaccess(): void
    {
        $store = new ScheduleFileStore($this->dir);
        $name = $store->store('hello');

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $name
        );
        $this->assertSame('hello', file_get_contents($this->dir . '/' . $name));
        $this->assertStringContainsString('Require all denied', file_get_contents($this->dir . '/.htaccess'));
        $this->assertStringContainsString('Deny from all', file_get_contents($this->dir . '/.htaccess'));
        $this->assertFileExists($this->dir . '/index.html');
        $this->assertSame('hello', $store->read($name));
    }

    public function testReadUnknownNameReturnsNull(): void
    {
        $store = new ScheduleFileStore($this->dir);
        $store->store('x');
        $this->assertNull($store->read('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'));
    }

    public function testReadRejectsPathTraversal(): void
    {
        $store = new ScheduleFileStore($this->dir);
        $name = $store->store('x');
        file_put_contents(dirname($this->dir) . '/x', 'secret');
        try {
            $this->assertNull($store->read('../x'));
            $this->assertNull($store->read('.htaccess'));
            $this->assertNull($store->read(''));
            $this->assertNull($store->read($name . "\n"));
        } finally {
            unlink(dirname($this->dir) . '/x');
        }
    }

    public function testStoreThrowsWhenDirectoryCannotBeCreated(): void
    {
        $blocker = sys_get_temp_dir() . '/wfo-blocker-' . bin2hex(random_bytes(4));
        file_put_contents($blocker, 'a file, not a directory');
        try {
            $this->expectException(\RuntimeException::class);
            (new ScheduleFileStore($blocker . '/sub'))->store('x');
        } finally {
            unlink($blocker);
        }
    }

    public function testStoreThrowsWhenHtaccessCannotBeWritten(): void
    {
        mkdir($this->dir, 0750, true);
        // a directory squatting on the name makes the write fail
        mkdir($this->dir . '/.htaccess');
        try {
            $this->expectException(\RuntimeException::class);
            (new ScheduleFileStore($this->dir))->store('x');
        } finally {
            rmdir($this->dir . '/.htaccess');
        }
    }
}
