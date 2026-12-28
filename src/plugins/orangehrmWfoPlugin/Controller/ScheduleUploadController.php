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
use OrangeHRM\Core\Controller\Common\NoRecordsFoundController;
use OrangeHRM\Core\Controller\Exception\RequestForwardableException;
use OrangeHRM\Core\Vue\Component;
use OrangeHRM\Core\Vue\Prop;
use OrangeHRM\Framework\Http\Request;

/**
 * Fork patch (WFO): the detail page of one schedule upload (WFO HR and WFO Planner, by the scheduleUpload screen)
 */
class ScheduleUploadController extends AbstractVueController
{
    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        $id = self::validId($request->attributes->get('id'));
        if ($id === null) {
            throw new RequestForwardableException(NoRecordsFoundController::class . '::handle');
        }
        $component = new Component('wfo-schedule-upload');
        $component->addProp(new Prop('upload-id', Prop::TYPE_NUMBER, $id));
        $this->setComponent($component);
    }

    /**
     * @param mixed $value the `id` of the route
     * @return int|null the value when it is a positive integer, else null
     */
    public static function validId($value): ?int
    {
        if (is_int($value)) {
            $value = (string)$value;
        }
        if (!is_string($value) || !ctype_digit($value) || strlen($value) > 9 || (int)$value < 1) {
            return null;
        }
        return (int)$value;
    }
}
