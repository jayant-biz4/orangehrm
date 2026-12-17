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

namespace OrangeHRM\Tests\Wfo\Controller;

use OrangeHRM\Core\Controller\Common\NoRecordsFoundController;
use OrangeHRM\Core\Controller\Exception\RequestForwardableException;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Tests\Util\TestCase;
use OrangeHRM\Wfo\Controller\ScheduleUploadController;

/**
 * The upload id the schedule upload detail page takes from its route
 * @group Wfo
 * @group Controller
 */
class ScheduleUploadControllerTest extends TestCase
{
    public function testValidId(): void
    {
        $this->assertSame(7, ScheduleUploadController::validId('7'));
        $this->assertSame(7, ScheduleUploadController::validId(7));
        foreach (['0', '-3', 'abc', '', '1.5', '99999999999999999999', ['7'], null, 0] as $value) {
            $this->assertNull(ScheduleUploadController::validId($value), var_export($value, true));
        }
    }

    public function testBadIdForwardsToNoRecordsPage(): void
    {
        foreach ([null, 'abc', '0'] as $id) {
            $request = new Request();
            if ($id !== null) {
                $request->attributes->set('id', $id);
            }
            try {
                (new ScheduleUploadController())->preRender($request);
                $this->fail('A bad id must not render the page');
            } catch (RequestForwardableException $e) {
                $this->assertSame(NoRecordsFoundController::class . '::handle', $e->getController());
            }
        }
    }

    public function testGoodIdPassesTheIdAsProp(): void
    {
        $request = new Request();
        $request->attributes->set('id', '12');
        $controller = new ScheduleUploadController();
        $controller->preRender($request);
        $component = $controller->getComponent();
        $this->assertSame('wfo-schedule-upload', $component->getName());
        $props = $component->getProps();
        $this->assertCount(1, $props);
        $this->assertSame('upload-id', $props[0]->getName());
        $this->assertEquals(12, $props[0]->getValue());
    }
}
