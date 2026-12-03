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

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Fork patch (webhooks): one HTTP POST of a JSON body.
 *
 * Headers sent: Content-Type, User-Agent, X-OrangeHRM-Event, X-OrangeHRM-Delivery (unique per
 * delivery, the same on retries), X-OrangeHRM-Timestamp (Unix seconds), X-OrangeHRM-Signature
 * (`sha256=` + HMAC-SHA256 of "<timestamp>.<body>" with the secret) and the webhook's own secret
 * header carrying the secret. Redirects are not followed. Only 2xx counts as delivered.
 */
class WebhookSender
{
    public const HEADER_EVENT = 'X-OrangeHRM-Event';
    public const HEADER_DELIVERY = 'X-OrangeHRM-Delivery';
    public const HEADER_TIMESTAMP = 'X-OrangeHRM-Timestamp';
    public const HEADER_SIGNATURE = 'X-OrangeHRM-Signature';
    public const USER_AGENT = 'OrangeHRM-Webhook/1.0';
    public const CONNECT_TIMEOUT = 5;
    public const TIMEOUT = 10;
    private const MAX_ERROR_LENGTH = 500;

    private ?Client $client;

    /** @var callable(string): string[] */
    private $resolver;

    /**
     * @param Client|null $client
     * @param callable|null $resolver host name => IP addresses (tests)
     */
    public function __construct(?Client $client = null, ?callable $resolver = null)
    {
        $this->client = $client;
        $this->resolver = $resolver ?? [HostAllowlist::class, 'resolve'];
    }

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * @return string|null error when the URL cannot be used, null when it is fine
     */
    public static function validateUrl(string $url, HostAllowlist $allowlist, ?callable $resolver = null): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'Enter an http or https URL';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'User name and password in the URL are not allowed';
        }
        if ($allowlist->check($parts['host'], $resolver ?? [HostAllowlist::class, 'resolve']) === null) {
            return 'The host is not in the webhook allowlist';
        }
        return null;
    }

    public function send(
        string $url,
        string $secretHeader,
        string $secret,
        string $eventType,
        string $deliveryId,
        string $body,
        HostAllowlist $allowlist,
        ?int $timestamp = null
    ): WebhookSendResult {
        $error = self::validateUrl($url, $allowlist, $this->resolver);
        if ($error !== null) {
            return new WebhookSendResult(false, null, $error);
        }
        $parts = parse_url($url);
        $timestamp ??= time();
        $options = [
            'headers' => [
                'Content-Type' => 'application/json',
                'User-Agent' => self::USER_AGENT,
                self::HEADER_EVENT => $eventType,
                self::HEADER_DELIVERY => $deliveryId,
                self::HEADER_TIMESTAMP => (string)$timestamp,
                self::HEADER_SIGNATURE => self::sign($secret, $timestamp, $body),
                $secretHeader => $secret,
            ],
            'body' => $body,
            'http_errors' => false,
            'allow_redirects' => false,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::TIMEOUT,
        ];
        $pinned = $allowlist->check($parts['host'], $this->resolver);
        if (!empty($pinned) && defined('CURLOPT_RESOLVE')) {
            $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
            $address = strpos($pinned[0], ':') !== false ? '[' . $pinned[0] . ']' : $pinned[0];
            $options['curl'] = [CURLOPT_RESOLVE => [$parts['host'] . ':' . $port . ':' . $address]];
        }
        try {
            $response = $this->getClient()->post($url, $options);
        } catch (GuzzleException $e) {
            return new WebhookSendResult(false, null, $this->clean($e->getMessage(), $secret));
        }
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return new WebhookSendResult(true, $status, null);
        }
        $responseBody = trim(substr((string)$response->getBody(), 0, self::MAX_ERROR_LENGTH));
        return new WebhookSendResult(
            false,
            $status,
            $this->clean('HTTP ' . $status . ($responseBody === '' ? '' : ': ' . $responseBody), $secret)
        );
    }

    private function clean(string $message, string $secret): string
    {
        if ($secret !== '') {
            $message = str_replace($secret, '***', $message);
        }
        return mb_substr($message, 0, self::MAX_ERROR_LENGTH);
    }

    private function getClient(): Client
    {
        return $this->client ??= new Client();
    }
}
