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

namespace OrangeHRM\Leave\Subscriber;

use OrangeHRM\Admin\Traits\Service\WebhookServiceTrait;
use OrangeHRM\Admin\Webhook\WebhookEvents;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveRequest;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Framework\Logger\LoggerFactory;
use OrangeHRM\Leave\Event\LeaveAllocate;
use OrangeHRM\Leave\Event\LeaveApply;
use OrangeHRM\Leave\Event\LeaveEvent;
use OrangeHRM\Leave\Event\LeaveStatusChange;
use OrangeHRM\Leave\Traits\Service\LeaveRequestServiceTrait;
use Throwable;

/**
 * Fork patch (webhooks): queue leave events for webhooks. The events fire after the leave change
 * is committed. Nothing here may throw into the leave flow.
 */
class LeaveWebhookSubscriber extends AbstractEventSubscriber
{
    use WebhookServiceTrait;
    use LeaveRequestServiceTrait;

    private const STATUS_CHANGE_TYPES = [
        LeaveEvent::APPROVE => WebhookEvents::LEAVE_APPROVED,
        LeaveEvent::REJECT => WebhookEvents::LEAVE_REJECTED,
        LeaveEvent::CANCEL => WebhookEvents::LEAVE_CANCELLED,
    ];

    public static function getSubscribedEvents(): array
    {
        return [
            LeaveEvent::APPLY => [['onAllocate', -10]],
            LeaveEvent::ASSIGN => [['onAllocate', -10]],
            LeaveEvent::APPROVE => [['onStatusChange', -10]],
            LeaveEvent::REJECT => [['onStatusChange', -10]],
            LeaveEvent::CANCEL => [['onStatusChange', -10]],
        ];
    }

    public function onAllocate(LeaveAllocate $event): void
    {
        try {
            $leaveRequest = $event->getDetailedLeaveRequest();
            $this->getWebhookService()->queue(
                $event instanceof LeaveApply ? WebhookEvents::LEAVE_APPLIED : WebhookEvents::LEAVE_ASSIGNED,
                $this->buildData($leaveRequest->getLeaveRequest(), $leaveRequest->getLeaves(), $event->getPerformer())
            );
        } catch (Throwable $e) {
            $this->logError($e);
        }
    }

    public function onStatusChange(LeaveStatusChange $event, string $eventName): void
    {
        try {
            $leaves = $event->getLeaves();
            if (empty($leaves) || !isset(self::STATUS_CHANGE_TYPES[$eventName])) {
                return;
            }
            $this->getWebhookService()->queue(
                self::STATUS_CHANGE_TYPES[$eventName],
                $this->buildData($leaves[0]->getLeaveRequest(), $leaves, $event->getPerformer())
            );
        } catch (Throwable $e) {
            $this->logError($e);
        }
    }

    /**
     * @param LeaveRequest $leaveRequest
     * @param Leave[] $leaves the leave days of the request this event is about (for a status change,
     *     only the days that changed)
     * @param User $performer
     * @return array
     */
    public function buildData(LeaveRequest $leaveRequest, array $leaves, User $performer): array
    {
        $statusNames = $this->getLeaveRequestService()->getAllLeaveStatusesAssoc();
        $employee = $leaveRequest->getEmployee();
        $days = [];
        $total = 0.0;
        $dates = [];
        foreach ($leaves as $leave) {
            $date = $leave->getDate()->format('Y-m-d');
            $dates[] = $date;
            $total += (float)$leave->getLengthDays();
            $days[] = [
                'id' => $leave->getId(),
                'date' => $date,
                'lengthDays' => (float)$leave->getLengthDays(),
                'status' => $statusNames[$leave->getStatus()] ?? (string)$leave->getStatus(),
            ];
        }
        sort($dates);
        $performerEmployee = $performer->getEmployee();
        return [
            'leaveRequest' => [
                'id' => $leaveRequest->getId(),
                'employee' => [
                    'empNumber' => $employee->getEmpNumber(),
                    'employeeId' => $employee->getEmployeeId(),
                    'firstName' => $employee->getFirstName(),
                    'lastName' => $employee->getLastName(),
                ],
                'leaveType' => [
                    'id' => $leaveRequest->getLeaveType()->getId(),
                    'name' => $leaveRequest->getLeaveType()->getName(),
                ],
                // Day the leave was applied or assigned (requests saved before this fork patch hold the from date)
                'dateApplied' => $leaveRequest->getDateApplied()->format('Y-m-d'),
                'fromDate' => $dates[0] ?? null,
                'toDate' => empty($dates) ? null : end($dates),
                'lengthDays' => round($total, 4),
                'leaves' => $days,
            ],
            'actor' => [
                'userId' => $performer->getId(),
                'userName' => $performer->getUserName(),
                'empNumber' => $performerEmployee === null ? null : $performerEmployee->getEmpNumber(),
            ],
        ];
    }

    private function logError(Throwable $e): void
    {
        LoggerFactory::getLogger('webhook')->error('Could not queue leave webhook: ' . $e->getMessage());
    }
}
