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
 * Fork patch (webhooks): the events a webhook can subscribe to.
 *
 * To add one: add a constant and a label here, then queue it from a subscriber of the OrangeHRM
 * event with WebhookService::queue() (see OrangeHRM\Leave\Subscriber\LeaveWebhookSubscriber).
 */
final class WebhookEvents
{
    public const LEAVE_APPLIED = 'leave.applied';
    public const LEAVE_ASSIGNED = 'leave.assigned';
    public const LEAVE_APPROVED = 'leave.approved';
    public const LEAVE_REJECTED = 'leave.rejected';
    public const LEAVE_CANCELLED = 'leave.cancelled';

    /** Sent only by "Send Test"; not subscribable */
    public const TEST = 'webhook.test';

    /**
     * Event type => label shown on the admin page
     */
    public const SUBSCRIBABLE = [
        self::LEAVE_APPLIED => 'Leave applied by an employee',
        self::LEAVE_ASSIGNED => 'Leave assigned by an admin or supervisor',
        self::LEAVE_APPROVED => 'Leave approved',
        self::LEAVE_REJECTED => 'Leave rejected',
        self::LEAVE_CANCELLED => 'Leave cancelled',
    ];
}
