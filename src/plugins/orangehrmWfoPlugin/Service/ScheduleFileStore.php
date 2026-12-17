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

namespace OrangeHRM\Wfo\Service;

use OrangeHRM\Config\Config;
use OrangeHRM\Wfo\Exception\ScheduleFileStoreException;
use RuntimeException;

/**
 * Fork patch (WFO)
 * Keeps the original schedule upload files in a directory next to the app code, outside the web root. Files are
 * named by a random UUID with no extension; the directory also denies direct web access. Served only through an
 * HR-only controller.
 */
class ScheduleFileStore
{
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const HTACCESS = "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\nDeny from all\n";

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? Config::get(Config::SRC_DIR) . '/wfo-uploads';
    }

    /**
     * @return string the UUID the content is stored under
     * @throws RuntimeException when the content can't be written
     */
    public function store(string $content): string
    {
        $this->prepareDirectory();
        $name = $this->uuid();
        if (@file_put_contents($this->directory . '/' . $name, $content, LOCK_EX) === false) {
            throw new ScheduleFileStoreException("Couldn't store the file");
        }
        return $name;
    }

    /**
     * null when the name is not a UUID or there is no such file
     */
    public function read(string $storedName): ?string
    {
        if (preg_match(self::UUID_PATTERN, $storedName) !== 1) {
            return null;
        }
        $path = $this->directory . '/' . $storedName;
        if (!is_file($path)) {
            return null;
        }
        $content = @file_get_contents($path);
        return $content === false ? null : $content;
    }

    private function prepareDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new ScheduleFileStoreException("Couldn't store the file");
        }
        foreach (['.htaccess' => self::HTACCESS, 'index.html' => ''] as $file => $content) {
            if (!is_file($this->directory . '/' . $file)) {
                if (@file_put_contents($this->directory . '/' . $file, $content) === false) {
                    throw new ScheduleFileStoreException("Couldn't store the file");
                }
            }
        }
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
