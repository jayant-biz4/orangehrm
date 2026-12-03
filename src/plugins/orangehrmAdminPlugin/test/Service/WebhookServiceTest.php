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

namespace OrangeHRM\Tests\Admin\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Admin\Dao\WebhookDao;
use OrangeHRM\Admin\Service\WebhookService;
use OrangeHRM\Admin\Webhook\HostAllowlist;
use OrangeHRM\Admin\Webhook\WebhookEvents;
use OrangeHRM\Admin\Webhook\WebhookSender;
use OrangeHRM\Admin\Webhook\WebhookSendResult;
use OrangeHRM\Entity\Webhook;
use OrangeHRM\Entity\WebhookDelivery;
use OrangeHRM\Framework\Services;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * @group Admin
 * @group Webhook
 */
class WebhookServiceTest extends KernelTestCase
{
    private function webhook(bool $enabled = true): Webhook
    {
        $webhook = new Webhook();
        $webhook->setId(3);
        $webhook->setName('HR automation');
        $webhook->setUrl('https://hooks.example.com/');
        $webhook->setSecretHeader('X-Webhook-Secret');
        $webhook->setStoredSecret('a-long-shared-secret-value');
        $webhook->setEvents([WebhookEvents::LEAVE_APPLIED]);
        $webhook->setEnabled($enabled);
        return $webhook;
    }

    private function delivery(Webhook $webhook, int $attempts = 0, string $type = WebhookEvents::LEAVE_APPLIED): WebhookDelivery
    {
        $delivery = new WebhookDelivery();
        $delivery->setWebhook($webhook);
        $delivery->setEventId('d1');
        $delivery->setEventType($type);
        $delivery->setPayload('{}');
        $delivery->setAttempts($attempts);
        $delivery->setCreatedAt(new DateTime('now', new DateTimeZone('UTC')));
        return $delivery;
    }

    private function service(WebhookSendResult $result, ?int &$sends = null): WebhookService
    {
        $sends = 0;
        $sender = $this->getMockBuilder(WebhookSender::class)->onlyMethods(['send'])->getMock();
        $sender->method('send')->willReturnCallback(function () use ($result, &$sends) {
            $sends++;
            return $result;
        });
        $dao = $this->getMockBuilder(WebhookDao::class)->onlyMethods(['saveDelivery'])->getMock();
        $dao->method('saveDelivery')->willReturnArgument(0);
        $service = $this->getMockBuilder(WebhookService::class)->onlyMethods(['getAllowlist'])->getMock();
        $service->method('getAllowlist')->willReturn(HostAllowlist::fromString('hooks.example.com'));
        $service->setWebhookSender($sender);
        $service->setWebhookDao($dao);
        return $service;
    }

    public function testSuccess(): void
    {
        $service = $this->service(new WebhookSendResult(true, 200, null), $sends);
        $delivery = $service->deliver($this->delivery($this->webhook()), HostAllowlist::fromString('hooks.example.com'));
        $this->assertSame(1, $sends);
        $this->assertSame(WebhookDelivery::STATUS_SUCCESS, $delivery->getStatus());
        $this->assertSame(1, $delivery->getAttempts());
        $this->assertSame(200, $delivery->getResponseCode());
        $this->assertNull($delivery->getNextAttemptAt());
        $this->assertNotNull($delivery->getLastAttemptAt());
    }

    public function testFailureIsRetriedWithGrowingDelay(): void
    {
        $service = $this->service(new WebhookSendResult(false, 503, 'HTTP 503'));
        $allowlist = HostAllowlist::fromString('hooks.example.com');
        foreach ([1 => 1, 2 => 5, 3 => 15, 6 => 720] as $attempt => $minutes) {
            $before = new DateTime('now', new DateTimeZone('UTC'));
            $delivery = $service->deliver($this->delivery($this->webhook(), $attempt - 1), $allowlist);
            $this->assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
            $this->assertSame($attempt, $delivery->getAttempts());
            $this->assertSame('HTTP 503', $delivery->getError());
            $delay = $delivery->getNextAttemptAt()->getTimestamp() - $before->getTimestamp();
            $this->assertGreaterThanOrEqual($minutes * 60, $delay);
            $this->assertLessThan($minutes * 60 + 5, $delay);
        }
    }

    public function testFailsAfterLastAttempt(): void
    {
        $service = $this->service(new WebhookSendResult(false, null, 'timeout'));
        $delivery = $service->deliver(
            $this->delivery($this->webhook(), WebhookService::MAX_ATTEMPTS - 1),
            HostAllowlist::fromString('hooks.example.com')
        );
        $this->assertSame(WebhookDelivery::STATUS_FAILED, $delivery->getStatus());
        $this->assertSame(WebhookService::MAX_ATTEMPTS, $delivery->getAttempts());
        $this->assertNull($delivery->getNextAttemptAt());
    }

    public function testTestEventIsNotRetried(): void
    {
        $service = $this->service(new WebhookSendResult(false, 500, 'HTTP 500'));
        $delivery = $service->deliver(
            $this->delivery($this->webhook(false), 0, WebhookEvents::TEST),
            HostAllowlist::fromString('hooks.example.com')
        );
        $this->assertSame(WebhookDelivery::STATUS_FAILED, $delivery->getStatus());
    }

    public function testDisabledWebhookIsNotCalled(): void
    {
        $service = $this->service(new WebhookSendResult(true, 200, null), $sends);
        $delivery = $service->deliver($this->delivery($this->webhook(false)), HostAllowlist::fromString('hooks.example.com'));
        $this->assertSame(0, $sends);
        $this->assertSame(WebhookDelivery::STATUS_FAILED, $delivery->getStatus());
        $this->assertSame('Webhook is disabled', $delivery->getError());
    }

    public function testResendStartsOver(): void
    {
        $service = $this->service(new WebhookSendResult(false, 500, 'HTTP 500'));
        $delivery = $this->delivery($this->webhook(), WebhookService::MAX_ATTEMPTS);
        $delivery->setStatus(WebhookDelivery::STATUS_FAILED);
        $delivery = $service->resend($delivery);
        $this->assertSame(1, $delivery->getAttempts());
        $this->assertSame(WebhookDelivery::STATUS_PENDING, $delivery->getStatus());
    }

    public function testQueueNeverThrows(): void
    {
        $dao = $this->getMockBuilder(WebhookDao::class)->onlyMethods(['getEnabledWebhooksForEvent'])->getMock();
        $dao->method('getEnabledWebhooksForEvent')->willThrowException(new \RuntimeException('table missing'));
        $kernel = $this->createKernel();
        $this->getContainer()->set(Services::HTTP_KERNEL, $kernel);
        $service = new WebhookService();
        $service->setWebhookDao($dao);
        $this->assertSame(0, $service->queue(WebhookEvents::LEAVE_APPLIED, []));
    }

    public function testUuid(): void
    {
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            WebhookService::uuid()
        );
    }
}
