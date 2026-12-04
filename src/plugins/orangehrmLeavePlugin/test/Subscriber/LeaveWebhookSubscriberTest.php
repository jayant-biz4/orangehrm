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

namespace OrangeHRM\Tests\Leave\Subscriber;

use DateTime;
use OrangeHRM\Admin\Service\WebhookService;
use OrangeHRM\Admin\Webhook\WebhookEvents;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveRequest;
use OrangeHRM\Entity\LeaveType;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WorkflowStateMachine;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Event\LeaveEvent;
use OrangeHRM\Leave\Event\LeaveApprove;
use OrangeHRM\Leave\Event\LeaveCancel;
use OrangeHRM\Leave\Event\LeaveReject;
use OrangeHRM\Leave\Service\LeaveRequestService;
use OrangeHRM\Leave\Subscriber\LeaveWebhookSubscriber;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * @group Leave
 * @group Webhook
 */
class LeaveWebhookSubscriberTest extends KernelTestCase
{
    private array $queued = [];

    protected function setUp(): void
    {
        $this->queued = [];
        $webhookService = $this->getMockBuilder(WebhookService::class)->onlyMethods(['queue'])->getMock();
        $webhookService->method('queue')->willReturnCallback(function (string $type, array $data) {
            $this->queued[] = [$type, $data];
            return 1;
        });
        $leaveRequestService = $this->getMockBuilder(LeaveRequestService::class)
            ->onlyMethods(['getAllLeaveStatusesAssoc'])
            ->getMock();
        $leaveRequestService->method('getAllLeaveStatusesAssoc')
            ->willReturn([-1 => 'REJECTED', 0 => 'CANCELLED', 1 => 'PENDING APPROVAL', 2 => 'SCHEDULED']);
        $this->createKernelWithMockServices([
            WebhookService::SERVICE_ID => $webhookService,
            Services::LEAVE_REQUEST_SERVICE => $leaveRequestService,
        ]);
    }

    private function leaves(int $status): array
    {
        $employee = new Employee();
        $employee->setEmpNumber(7);
        $employee->setEmployeeId('E007');
        $employee->setFirstName('Asha');
        $employee->setLastName('Rao');
        $leaveType = new LeaveType();
        $leaveType->setId(2);
        $leaveType->setName('Casual');
        $request = new LeaveRequest();
        $request->setId(55);
        $request->setEmployee($employee);
        $request->setLeaveType($leaveType);
        $request->setDateApplied(new DateTime('2026-12-04'));
        $leaves = [];
        foreach (['2026-12-11' => 0.5, '2026-12-10' => 1.0] as $date => $length) {
            $leave = new Leave();
            $leave->setId(count($leaves) + 100);
            $leave->setDate(new DateTime($date));
            $leave->setLengthDays($length);
            $leave->setStatus($status);
            $leave->setLeaveRequest($request);
            $leaves[] = $leave;
        }
        return $leaves;
    }

    private function performer(): User
    {
        $user = new User();
        $user->setId(1);
        $user->setUserName('admin');
        return $user;
    }

    public function testApprovalPayload(): void
    {
        $subscriber = new LeaveWebhookSubscriber();
        $subscriber->onStatusChange(
            new LeaveApprove($this->leaves(2), $this->createMock(WorkflowStateMachine::class), $this->performer()),
            LeaveEvent::APPROVE
        );
        $this->assertCount(1, $this->queued);
        [$type, $data] = $this->queued[0];
        $this->assertSame(WebhookEvents::LEAVE_APPROVED, $type);
        $this->assertSame(55, $data['leaveRequest']['id']);
        $this->assertSame(
            ['empNumber' => 7, 'employeeId' => 'E007', 'firstName' => 'Asha', 'lastName' => 'Rao'],
            $data['leaveRequest']['employee']
        );
        $this->assertSame(['id' => 2, 'name' => 'Casual'], $data['leaveRequest']['leaveType']);
        $this->assertSame('2026-12-04', $data['leaveRequest']['dateApplied']);
        $this->assertSame('2026-12-10', $data['leaveRequest']['fromDate']);
        $this->assertSame('2026-12-11', $data['leaveRequest']['toDate']);
        $this->assertSame(1.5, $data['leaveRequest']['lengthDays']);
        $this->assertSame('SCHEDULED', $data['leaveRequest']['leaves'][0]['status']);
        $this->assertSame(['userId' => 1, 'userName' => 'admin', 'empNumber' => null], $data['actor']);
        // No email or comments
        $this->assertStringNotContainsString('mail', json_encode($data));
        $this->assertStringNotContainsString('comment', json_encode($data));
    }

    public function testMapsRejectAndCancel(): void
    {
        $subscriber = new LeaveWebhookSubscriber();
        $workflow = $this->createMock(WorkflowStateMachine::class);
        $subscriber->onStatusChange(new LeaveReject($this->leaves(-1), $workflow, $this->performer()), LeaveEvent::REJECT);
        $subscriber->onStatusChange(new LeaveCancel($this->leaves(0), $workflow, $this->performer()), LeaveEvent::CANCEL);
        $this->assertSame([WebhookEvents::LEAVE_REJECTED, WebhookEvents::LEAVE_CANCELLED], array_column($this->queued, 0));
    }

    public function testErrorsDoNotEscape(): void
    {
        $subscriber = new LeaveWebhookSubscriber();
        // A leave without a request makes buildData fail; the subscriber must swallow it
        $leave = new Leave();
        $this->getContainer()->set(Services::HTTP_KERNEL, $this->createKernel());
        $subscriber->onStatusChange(
            new LeaveApprove([$leave], $this->createMock(WorkflowStateMachine::class), $this->performer()),
            LeaveEvent::APPROVE
        );
        $this->assertSame([], $this->queued);
    }
}
