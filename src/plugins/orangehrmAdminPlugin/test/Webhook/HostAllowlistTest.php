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

namespace OrangeHRM\Tests\Admin\Webhook;

use OrangeHRM\Admin\Webhook\HostAllowlist;
use PHPUnit\Framework\TestCase;

/**
 * @group Admin
 * @group Webhook
 */
class HostAllowlistTest extends TestCase
{
    private function resolver(array $map): callable
    {
        return static fn (string $host) => $map[$host] ?? [];
    }

    public function testEmptyAllowsNothing(): void
    {
        $allowlist = HostAllowlist::fromString('');
        $this->assertTrue($allowlist->isEmpty());
        $this->assertNull($allowlist->check('hooks.example.com', $this->resolver(['hooks.example.com' => ['1.2.3.4']])));
        $this->assertNull($allowlist->check('1.2.3.4', $this->resolver([])));
    }

    public function testListedHostNameIsAllowedWithoutPinning(): void
    {
        $allowlist = HostAllowlist::fromString('Hooks.Example.com');
        $this->assertSame([], $allowlist->check('hooks.example.com', $this->resolver([])));
        $this->assertSame([], $allowlist->check('HOOKS.EXAMPLE.COM', $this->resolver([])));
    }

    public function testHostNameMatchIsExact(): void
    {
        $allowlist = HostAllowlist::fromString('example.com');
        $this->assertNull($allowlist->check('evil-example.com', $this->resolver([])));
        $this->assertNull($allowlist->check('hooks.example.com', $this->resolver([])));
        $this->assertNull($allowlist->check('example.com.evil.net', $this->resolver([])));
    }

    public function testIpLiteralMustBeInList(): void
    {
        $allowlist = HostAllowlist::fromString('10.0.0.0/24, 192.168.1.10');
        $this->assertSame([], $allowlist->check('10.0.0.42', $this->resolver([])));
        $this->assertSame([], $allowlist->check('192.168.1.10', $this->resolver([])));
        $this->assertNull($allowlist->check('10.0.1.1', $this->resolver([])));
        $this->assertNull($allowlist->check('192.168.1.11', $this->resolver([])));
        $this->assertNull($allowlist->check('169.254.169.254', $this->resolver([])));
    }

    public function testHostNameResolvingIntoRangeIsPinned(): void
    {
        $allowlist = HostAllowlist::fromString('10.0.0.0/8');
        $resolver = $this->resolver(['hr.internal' => ['10.1.2.3'], 'mixed.internal' => ['10.1.2.3', '8.8.8.8']]);
        $this->assertSame(['10.1.2.3'], $allowlist->check('hr.internal', $resolver));
        // Every address must be allowed
        $this->assertNull($allowlist->check('mixed.internal', $resolver));
        // Unresolvable
        $this->assertNull($allowlist->check('nowhere.internal', $resolver));
    }

    public function testIpv6(): void
    {
        $allowlist = HostAllowlist::fromString('fd00::/8 ::1');
        $this->assertSame([], $allowlist->check('[::1]', $this->resolver([])));
        $this->assertSame([], $allowlist->check('fd12:3456::1', $this->resolver([])));
        $this->assertNull($allowlist->check('fe80::1', $this->resolver([])));
        // IPv4 entry does not match an IPv6 address of the same bytes
        $this->assertFalse(HostAllowlist::fromString('0.0.0.0/0')->isAddressAllowed('::1'));
    }

    public function testCidrBoundaries(): void
    {
        $allowlist = HostAllowlist::fromString('172.16.0.0/12');
        $this->assertTrue($allowlist->isAddressAllowed('172.16.0.1'));
        $this->assertTrue($allowlist->isAddressAllowed('172.31.255.255'));
        $this->assertFalse($allowlist->isAddressAllowed('172.32.0.0'));
        $this->assertFalse($allowlist->isAddressAllowed('172.15.255.255'));
    }

    public function testInvalidEntriesAreIgnoredAndDuplicatesDropped(): void
    {
        $allowlist = HostAllowlist::fromString("hooks.example.com\n10.0.0.0/33 *.example.com http://x hooks.example.com 10.0.0.1");
        $this->assertSame(['hooks.example.com', '10.0.0.1'], $allowlist->getEntries());
        $this->assertSame('hooks.example.com,10.0.0.1', $allowlist->toString());
    }

    public function testIsValidEntry(): void
    {
        $this->assertTrue(HostAllowlist::isValidEntry('hooks.example.com'));
        $this->assertTrue(HostAllowlist::isValidEntry('localhost'));
        $this->assertTrue(HostAllowlist::isValidEntry('10.0.0.0/8'));
        $this->assertTrue(HostAllowlist::isValidEntry('2001:db8::/32'));
        $this->assertFalse(HostAllowlist::isValidEntry('*.example.com'));
        $this->assertFalse(HostAllowlist::isValidEntry('10.0.0.0/40'));
        $this->assertFalse(HostAllowlist::isValidEntry('https://example.com'));
        $this->assertFalse(HostAllowlist::isValidEntry('-bad.example.com'));
    }
}
