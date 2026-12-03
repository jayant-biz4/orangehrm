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

namespace OrangeHRM\Admin\Webhook;

/**
 * Fork patch (webhooks): the hosts webhooks may call. An entry is a host name (exact match, no
 * wildcards), an IP address or a CIDR range.
 *
 * - A URL with an IP address is allowed when the address is in a listed IP or range.
 * - A URL with a host name is allowed when the name is listed, or when every address it resolves to
 *   is in a listed IP or range. In the second case the request is pinned to the checked address, so
 *   DNS cannot be switched to another address between the check and the request.
 * - An empty list allows nothing.
 */
class HostAllowlist
{
    /** @var string[] */
    private array $entries = [];

    /** @var string[] lower-case host names */
    private array $hostnames = [];

    /** @var array<array{0: string, 1: int}> packed network address and prefix length */
    private array $networks = [];

    /**
     * @param string[] $entries invalid entries are ignored
     */
    public function __construct(array $entries)
    {
        foreach ($entries as $entry) {
            $entry = strtolower(trim($entry));
            if ($entry === '' || !self::isValidEntry($entry) || in_array($entry, $this->entries, true)) {
                continue;
            }
            $this->entries[] = $entry;
            $network = self::parseNetwork($entry);
            if ($network !== null) {
                $this->networks[] = $network;
            } else {
                $this->hostnames[] = $entry;
            }
        }
    }

    /**
     * @param string|null $value entries separated by commas, spaces or new lines
     */
    public static function fromString(?string $value): self
    {
        return new self(preg_split('/[\s,]+/', (string)$value, -1, PREG_SPLIT_NO_EMPTY));
    }

    public function toString(): string
    {
        return implode(',', $this->entries);
    }

    /**
     * @return string[]
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    public function isEmpty(): bool
    {
        return empty($this->entries);
    }

    public static function isValidEntry(string $entry): bool
    {
        $entry = strtolower(trim($entry));
        if (self::parseNetwork($entry) !== null) {
            return true;
        }
        return strlen($entry) <= 253
            && preg_match('/^(?=.*[a-z])([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $entry) === 1;
    }

    /**
     * @param string $host host part of the URL
     * @param callable(string): string[] $resolver host name => IP addresses
     * @return string[]|null null when not allowed; otherwise the addresses to pin the request to
     *     (empty when no pinning is needed)
     */
    public function check(string $host, callable $resolver): ?array
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isAddressAllowed($host) ? [] : null;
        }
        if (in_array($host, $this->hostnames, true)) {
            return [];
        }
        if (empty($this->networks)) {
            return null;
        }
        $addresses = $resolver($host);
        if (empty($addresses)) {
            return null;
        }
        foreach ($addresses as $address) {
            if (!$this->isAddressAllowed($address)) {
                return null;
            }
        }
        return array_values($addresses);
    }

    public function isAddressAllowed(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        foreach ($this->networks as [$network, $prefix]) {
            if (strlen($network) === strlen($packed) && self::inNetwork($packed, $network, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolves A and AAAA records.
     *
     * @return string[]
     */
    public static function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private static function parseNetwork(string $entry): ?array
    {
        $parts = explode('/', $entry, 2);
        $packed = @inet_pton($parts[0]);
        if ($packed === false || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bits = strlen($packed) * 8;
        if (!isset($parts[1])) {
            return [$packed, $bits];
        }
        if (!ctype_digit($parts[1]) || (int)$parts[1] > $bits) {
            return null;
        }
        return [$packed, (int)$parts[1]];
    }

    private static function inNetwork(string $address, string $network, int $prefix): bool
    {
        $fullBytes = intdiv($prefix, 8);
        if (substr($address, 0, $fullBytes) !== substr($network, 0, $fullBytes)) {
            return false;
        }
        $remainingBits = $prefix % 8;
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($address[$fullBytes]) & $mask) === (ord($network[$fullBytes]) & $mask);
    }
}
