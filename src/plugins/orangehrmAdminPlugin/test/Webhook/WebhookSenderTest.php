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

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OrangeHRM\Admin\Webhook\HostAllowlist;
use OrangeHRM\Admin\Webhook\WebhookSender;
use PHPUnit\Framework\TestCase;

/**
 * @group Admin
 * @group Webhook
 */
class WebhookSenderTest extends TestCase
{
    private const SECRET = 'a-long-shared-secret-value';
    private const BODY = '{"id":"d1","type":"leave.applied"}';

    private array $history = [];

    private function sender(array $responses, array $dns = []): WebhookSender
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new WebhookSender(new Client(['handler' => $stack]), static fn (string $host) => $dns[$host] ?? []);
    }

    private function send(WebhookSender $sender, string $url, string $allowlist = 'hooks.example.com')
    {
        return $sender->send(
            $url,
            'X-Webhook-Secret',
            self::SECRET,
            'leave.applied',
            'd1',
            self::BODY,
            HostAllowlist::fromString($allowlist),
            1700000000
        );
    }

    public function testSendsSignedPostWithSecretHeader(): void
    {
        $result = $this->send($this->sender([new Response(204)]), 'https://hooks.example.com/orangehrm');
        $this->assertTrue($result->isOk());
        $this->assertSame(204, $result->getResponseCode());
        $this->assertCount(1, $this->history);
        /** @var Request $request */
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(self::BODY, (string)$request->getBody());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame(self::SECRET, $request->getHeaderLine('X-Webhook-Secret'));
        $this->assertSame('leave.applied', $request->getHeaderLine('X-OrangeHRM-Event'));
        $this->assertSame('d1', $request->getHeaderLine('X-OrangeHRM-Delivery'));
        $this->assertSame('1700000000', $request->getHeaderLine('X-OrangeHRM-Timestamp'));
        $this->assertSame(
            'sha256=' . hash_hmac('sha256', '1700000000.' . self::BODY, self::SECRET),
            $request->getHeaderLine('X-OrangeHRM-Signature')
        );
        $options = $this->history[0]['options'];
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(WebhookSender::TIMEOUT, $options['timeout']);
        $this->assertArrayNotHasKey('curl', $options);
    }

    public function testHostNotAllowedIsNotCalled(): void
    {
        $result = $this->send($this->sender([new Response(200)]), 'https://evil.example.net/x');
        $this->assertFalse($result->isOk());
        $this->assertNull($result->getResponseCode());
        $this->assertSame('The host is not in the webhook allowlist', $result->getError());
        $this->assertCount(0, $this->history);
    }

    public function testRejectsOtherSchemesAndCredentials(): void
    {
        $sender = $this->sender([new Response(200), new Response(200)]);
        $this->assertSame('Enter an http or https URL', $this->send($sender, 'file:///etc/passwd')->getError());
        $this->assertSame('Enter an http or https URL', $this->send($sender, 'gopher://hooks.example.com/')->getError());
        $this->assertSame(
            'User name and password in the URL are not allowed',
            $this->send($sender, 'https://u:p@hooks.example.com/')->getError()
        );
        $this->assertCount(0, $this->history);
    }

    public function testHostAllowedByRangeIsPinnedToCheckedAddress(): void
    {
        $sender = $this->sender([new Response(200)], ['hr.internal' => ['10.1.2.3']]);
        $this->assertTrue($this->send($sender, 'http://hr.internal:8080/hook', '10.0.0.0/8')->isOk());
        $this->assertSame(
            [CURLOPT_RESOLVE => ['hr.internal:8080:10.1.2.3']],
            $this->history[0]['options']['curl']
        );
    }

    public function testNon2xxFailsWithShortReason(): void
    {
        $result = $this->send(
            $this->sender([new Response(500, [], str_repeat('x', 2000))]),
            'https://hooks.example.com/'
        );
        $this->assertFalse($result->isOk());
        $this->assertSame(500, $result->getResponseCode());
        $this->assertStringStartsWith('HTTP 500: xxx', $result->getError());
        $this->assertLessThanOrEqual(500, mb_strlen($result->getError()));
    }

    public function testRedirectIsAFailure(): void
    {
        $result = $this->send(
            $this->sender([new Response(302, ['Location' => 'http://169.254.169.254/'])]),
            'https://hooks.example.com/'
        );
        $this->assertFalse($result->isOk());
        $this->assertSame(302, $result->getResponseCode());
        $this->assertCount(1, $this->history);
    }

    public function testSecretIsNeverInTheError(): void
    {
        $result = $this->send(
            $this->sender([new Response(401, [], 'bad secret ' . self::SECRET)]),
            'https://hooks.example.com/'
        );
        $this->assertStringNotContainsString(self::SECRET, $result->getError());

        $sender = $this->sender([
            new ConnectException('Failed with ' . self::SECRET, new Request('POST', 'https://hooks.example.com/'))
        ]);
        $result = $this->send($sender, 'https://hooks.example.com/');
        $this->assertFalse($result->isOk());
        $this->assertStringNotContainsString(self::SECRET, $result->getError());
    }
}
