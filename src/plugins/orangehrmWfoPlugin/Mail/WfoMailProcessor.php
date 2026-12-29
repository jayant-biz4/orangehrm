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

namespace OrangeHRM\Wfo\Mail;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use OrangeHRM\Core\Mail\AbstractRecipient;
use OrangeHRM\Core\Mail\MailProcessor;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Entity\WfoRoleRule;
use OrangeHRM\Framework\Event\Event;
use OrangeHRM\Wfo\Dao\WfoRoleRuleDao;
use OrangeHRM\Wfo\Service\HometownManagerResolver;
use OrangeHRM\Wfo\Service\HometownService;

/**
 * Fork patch (WFO)
 * Recipients and template values of the WFO emails (technical spec §10, plan ruling 5):
 * - `hr`: the HR role rules expanded to employees with a work email, each once, without the person who acted;
 * - `employee`: the employee the request or miss belongs to, when they have a work email and are not terminated;
 * - `managers`: the employee's supervisors and DM (HometownManagerResolver) with a work email, not terminated,
 *   without the person who acted; for a SUBMITTED event also without the WFO HR holders (they get the HR mail).
 * Links are absolute only when `instance.base_url` is set; the templates say where to go otherwise.
 */
class WfoMailProcessor implements MailProcessor
{
    use ConfigServiceTrait;

    public const RECIPIENT_HR = 'hr';
    public const RECIPIENT_EMPLOYEE = 'employee';
    public const RECIPIENT_MANAGERS = 'managers';

    // manager mail events (HometownService::EVENT_*) and how the mail words them
    private const EVENT_LABELS = [
        HometownService::EVENT_SUBMITTED => 'applied for a home-town period',
        HometownService::EVENT_RECORDED => 'had a home-town period recorded',
        HometownService::EVENT_APPROVED => 'had a home-town period approved',
        HometownService::EVENT_REJECTED => 'had a home-town request rejected',
        HometownService::EVENT_ENDED => 'had a home-town period ended early',
        HometownService::EVENT_CANCELLED => 'had a home-town period cancelled',
        HometownService::EVENT_EMPLOYEE_CANCELLED => 'cancelled their home-town request',
    ];

    // events for which WFO HR also gets an HR mail, so a manager who is WFO HR gets only that one
    private const HR_MAILED_EVENTS = [HometownService::EVENT_SUBMITTED, HometownService::EVENT_EMPLOYEE_CANCELLED];

    public const MY_WFO_PATH = '/wfo/viewMyWfo';
    // WFO › Requests (step 3 Task 8)
    public const REQUESTS_PATH = '/wfo/viewRequests';
    // the Requests page opens its Home town tab for this query (home-town mails to HR)
    public const HOMETOWN_REQUESTS_PATH = '/wfo/viewRequests?tab=hometown';
    public const DATE_FORMAT = 'D, j M Y';

    private const STATUS_LABELS = [
        WfoException::STATUS_PENDING => 'Pending',
        WfoHometownRequest::STATUS_INFO_REQUESTED => 'Needs information',
        // home-town requests (the other statuses are spelled as for exceptions)
        WfoHometownRequest::STATUS_APPROVED => 'Approved',
        WfoException::STATUS_APPROVED_MAKEUP => 'Approved (make-up)',
        WfoException::STATUS_APPROVED_WAIVED => 'Approved (waived)',
        WfoException::STATUS_REJECTED => 'Rejected',
        WfoException::STATUS_CANCELLED => 'Cancelled',
    ];

    private ?WfoRoleRuleDao $wfoRoleRuleDao = null;
    private ?HometownManagerResolver $managerResolver = null;

    public function getManagerResolver(): HometownManagerResolver
    {
        return $this->managerResolver ??= new HometownManagerResolver();
    }

    public function getWfoRoleRuleDao(): WfoRoleRuleDao
    {
        return $this->wfoRoleRuleDao ??= new WfoRoleRuleDao();
    }

    /**
     * @inheritDoc
     */
    public function getRecipients(string $emailName, string $recipientRole, string $performerRole, Event $event): array
    {
        $event = $this->assertEvent($event);
        switch ($recipientRole) {
            case self::RECIPIENT_HR:
                $performerEmpNumber = $event->getPerformer()?->getEmpNumber();
                $employees = array_filter(
                    $this->getWfoRoleRuleDao()->getEmployeesWithRole(WfoRoleRule::ROLE_HR),
                    fn (Employee $employee) => $employee->getEmpNumber() !== $performerEmpNumber
                );
                break;
            case self::RECIPIENT_EMPLOYEE:
                $employee = $event->getEmployee();
                // nothing to a past employee
                $employees = (string)$employee->getWorkEmail() === '' || $employee->getEmployeeTerminationRecord() !== null
                    ? []
                    : [$employee];
                break;
            case self::RECIPIENT_MANAGERS:
                $performerEmpNumber = $event->getPerformer()?->getEmpNumber();
                $excluded = [$performerEmpNumber => true];
                if (in_array($event->getDetail('event'), self::HR_MAILED_EVENTS, true)) {
                    foreach ($this->getWfoRoleRuleDao()->getEmployeesWithRole(WfoRoleRule::ROLE_HR) as $hr) {
                        $excluded[$hr->getEmpNumber()] = true;
                    }
                }
                $employees = array_filter(
                    $this->getManagerResolver()->getManagers($event->getEmployee()),
                    fn (Employee $manager) => !isset($excluded[$manager->getEmpNumber()])
                        && (string)$manager->getWorkEmail() !== ''
                        && $manager->getEmployeeTerminationRecord() === null
                );
                break;
            default:
                $employees = [];
        }
        return array_values(array_map(fn (Employee $employee) => new WfoRecipient($employee), $employees));
    }

    /**
     * @inheritDoc
     */
    public function getReplacements(
        string $emailName,
        AbstractRecipient $recipient,
        string $recipientRole,
        string $performerRole,
        Event $event
    ): array {
        $event = $this->assertEvent($event);
        $status = $event->getDetail('status');
        $category = $event->getDetail('category');
        return [
            'recipientFirstName' => $recipient instanceof WfoRecipient ? $recipient->getFirstName() : $recipient->getName(),
            'recipientFullName' => $recipient->getName(),
            'employeeName' => $event->getEmployee()->getDecorator()->getFirstAndLastNames(),
            'performerName' => $event->getPerformer()?->getDecorator()->getFirstAndLastNames() ?? 'WFO HR',
            'date' => $this->formatDate($event->getDate()),
            'category' => $category === null ? null : ucfirst(strtolower($category)),
            'reason' => $event->getDetail('reason'),
            'status' => self::STATUS_LABELS[$status] ?? $status,
            'comment' => $event->getDetail('comment'),
            'note' => $event->getDetail('note'),
            'reply' => $event->getDetail('reply'),
            'eventLabel' => $this->getEventLabel($event->getDetail('event')),
            'makeupDate' => $this->formatDate($event->getDetail('makeupDate')),
            'raisedByHr' => (bool)$event->getDetail('raisedByHr'),
            'windowEnd' => $this->formatDate($event->getDetail('windowEnd')),
            'daysLeft' => $event->getDetail('daysLeft'),
            'homeTown' => $event->getDetail('homeTown'),
            'fromDate' => $this->formatDate($event->getDetail('fromDate')),
            'toDate' => $this->formatDate($event->getDetail('toDate')),
            'cancelledDates' => $this->formatDates($event->getDetail('cancelledDates') ?? []),
            'releasedDates' => $this->formatDates($event->getDetail('releasedDates') ?? []),
            'link' => $this->getLink($this->getLinkPath($emailName, $recipientRole)),
        ];
    }

    private function getEventLabel(?string $managerEvent): ?string
    {
        if ($managerEvent === null) {
            return null;
        }
        return self::EVENT_LABELS[$managerEvent]
            ?? throw new InvalidArgumentException('Unknown home-town manager mail event `' . $managerEvent . '`');
    }

    private function getLinkPath(string $emailName, string $recipientRole): string
    {
        if ($recipientRole === self::RECIPIENT_MANAGERS) {
            return self::HOMETOWN_REQUESTS_PATH;
        }
        if ($recipientRole !== self::RECIPIENT_HR) {
            return self::MY_WFO_PATH;
        }
        return str_starts_with($emailName, 'wfo.hometown.') ? self::HOMETOWN_REQUESTS_PATH : self::REQUESTS_PATH;
    }

    private function getLink(string $path): ?string
    {
        $baseUrl = $this->getConfigService()->getInstanceBaseUrl();
        return $baseUrl === null ? null : rtrim($baseUrl, '/') . $path;
    }

    private function formatDate(?DateTimeInterface $date): ?string
    {
        return $date?->format(self::DATE_FORMAT);
    }

    /**
     * @param string[] $dates Y-m-d
     * @return string[]
     */
    private function formatDates(array $dates): array
    {
        return array_map(fn (string $date) => (new DateTimeImmutable($date))->format(self::DATE_FORMAT), $dates);
    }

    private function assertEvent(Event $event): WfoMailEvent
    {
        if (!$event instanceof WfoMailEvent) {
            throw new InvalidArgumentException(
                'Expected instance of `' . WfoMailEvent::class . '` got `' . get_class($event) . '`'
            );
        }
        return $event;
    }
}
