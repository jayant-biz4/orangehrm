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

use DateTimeImmutable;
use OrangeHRM\Core\Controller\AbstractVueController;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Vue\Component;
use OrangeHRM\Core\Vue\Prop;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Wfo\Service\AttachmentService;
use OrangeHRM\Wfo\Traits\Service\ExceptionServiceTrait;

/**
 * Fork patch (WFO): the WFO Exceptions page: the employee applies for (FR-7.1–7.3), edits and lists their exceptions;
 * Exempt employees see that they can't apply. `?date=Y-m-d` preselects the date, `?id=` opens that exception to edit
 */
class ApplyExceptionController extends AbstractVueController
{
    use AuthUserTrait;
    use ExceptionServiceTrait;

    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        $component = new Component('wfo-apply-exception');
        $empNumber = $this->getAuthUser()->getEmpNumber();
        $service = $this->getExceptionService();
        $exempt = $empNumber !== null && $service->isExempt($empNumber);
        $dates = $empNumber === null || $exempt ? [] : $service->getApplicableDates($empNumber);
        $component->addProp(new Prop('exempt', Prop::TYPE_BOOLEAN, $exempt));
        $component->addProp(new Prop('dates', Prop::TYPE_ARRAY, $dates));
        $date = self::validDate($request->query->get('date'));
        if ($date !== null) {
            $component->addProp(new Prop('date', Prop::TYPE_STRING, $date));
        }
        $id = self::validId($request->query->get('id'));
        if ($id !== null) {
            $component->addProp(new Prop('id', Prop::TYPE_NUMBER, $id));
        }
        $component->addProp(new Prop('max-file-size', Prop::TYPE_NUMBER, (new AttachmentService())->getMaxBytes()));
        $this->setComponent($component);
    }

    /**
     * @param mixed $value the `date` query value
     * @return string|null the value when it is a real Y-m-d date, else null
     */
    public static function validDate($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * @param mixed $value the `id` query value
     * @return int|null the value when it is a positive integer, else null
     */
    public static function validId($value): ?int
    {
        if (!is_string($value) || !ctype_digit($value) || strlen($value) > 9 || (int)$value < 1) {
            return null;
        }
        return (int)$value;
    }
}
