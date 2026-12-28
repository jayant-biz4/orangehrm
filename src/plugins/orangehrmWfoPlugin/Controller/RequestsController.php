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

namespace OrangeHRM\Wfo\Controller;

use OrangeHRM\Core\Controller\AbstractVueController;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Vue\Component;
use OrangeHRM\Core\Vue\Prop;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Wfo\Service\AttachmentService;
use OrangeHRM\Wfo\Traits\Service\WfoRoleResolverTrait;

/**
 * Fork patch (WFO): WFO › Requests (FR-7.10). WfoHr and WfoViewer reach this page, and supervisors, who see only
 * the Home town tab (their direct reportees' requests); only WfoHr decides, cancels, raises and records. The URL is
 * linked from the emails (WfoMailProcessor::REQUESTS_PATH)
 */
class RequestsController extends AbstractVueController
{
    use AuthUserTrait;
    use WfoRoleResolverTrait;

    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        $component = new Component('wfo-requests');
        $userId = $this->getAuthUser()->getUserId();
        $resolver = $this->getWfoRoleResolver();
        $isHr = $userId !== null && $resolver->isHr($userId);
        $isViewer = $userId !== null && $resolver->isViewer($userId);
        $component->addProp(new Prop('is-hr', Prop::TYPE_BOOLEAN, $isHr));
        $component->addProp(new Prop('is-viewer', Prop::TYPE_BOOLEAN, $isViewer));
        // A supervisor-only user (direct reportees' home-town requests) has no Exceptions tab
        $component->addProp(new Prop('can-see-exceptions', Prop::TYPE_BOOLEAN, $isHr || $isViewer));
        $component->addProp(new Prop('max-file-size', Prop::TYPE_NUMBER, (new AttachmentService())->getMaxBytes()));
        $component->addProp(new Prop('auth-emp-number', Prop::TYPE_NUMBER, $this->getAuthUser()->getEmpNumber()));
        $this->setComponent($component);
    }
}
