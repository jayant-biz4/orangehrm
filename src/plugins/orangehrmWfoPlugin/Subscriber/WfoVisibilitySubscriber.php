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

namespace OrangeHRM\Wfo\Subscriber;

use OrangeHRM\Authentication\Exception\ForbiddenException as PageForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Controller\PublicControllerInterface;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Wfo\Traits\Service\WfoVisibilityServiceTrait;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Fork patch (WFO): the one gate that keeps WFO pages (/wfo/...) and APIs (/api/v2/wfo/...) to the users the module
 * concerns (see WfoVisibilityService). A refused page or file gets core's Forbidden page (the exception
 * ScreenAuthorizationSubscriber forwards to ForbiddenController), an API call gets 403.
 * No WFO endpoint is exempt: the one outside caller, the WFO policy field on PIM > Add Employee, is a page prop
 * (SaveEmployeeController), not an API call.
 */
class WfoVisibilitySubscriber extends AbstractEventSubscriber
{
    use AuthUserTrait;
    use WfoVisibilityServiceTrait;

    private const PREFIXES = ['/wfo', '/api/v2/wfo'];

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => [
                ['onControllerEvent', 70000],
            ],
        ];
    }

    public function onControllerEvent(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->isWfoPath($event->getRequest()->getPathInfo())) {
            return;
        }
        if (($event->getController()[0] ?? null) instanceof PublicControllerInterface) {
            return;
        }
        $userId = $this->getAuthUser()->getUserId();
        // Not logged in: the authentication gate handles it
        if ($userId === null) {
            return;
        }
        if (!$this->getWfoVisibilityService()->canSeeWfo($userId)) {
            if (str_starts_with(rawurldecode($event->getRequest()->getPathInfo()), '/api/')) {
                throw new ForbiddenException('Unauthorized');
            }
            throw new PageForbiddenException();
        }
    }

    private function isWfoPath(string $path): bool
    {
        $path = rawurldecode($path);
        foreach (self::PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }
        return false;
    }
}
