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

namespace OrangeHRM\Tests\Wfo\Service;

use DateTime;
use DateTimeZone;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\WfoAttachment;
use OrangeHRM\Entity\WfoAttachmentAccess;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Wfo\Authorization\WfoRoleResolver;
use OrangeHRM\Wfo\Service\AttachmentService;

/**
 * Exceptions inserted directly for the employees of WfoEvaluation.yaml; user 90 is employee 6 (WFO HR in tests
 * that mock the role resolver), user 91 employee 3
 * @group Wfo
 * @group Service
 */
class AttachmentServiceTest extends KernelTestCase
{
    public const NOW_UTC = '2027-01-12 06:00:00';
    public const NOW_UTC_ISO = '2027-01-12T06:00:00Z';
    /**
     * The ESS role populate() had to create, removed again by cleanUp()
     */
    private static ?int $createdRoleId = null;

    public const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        self::populate($this);
        self::actAs($this, 3, 91);
    }

    protected function tearDown(): void
    {
        self::cleanUp($this);
        parent::tearDown();
    }

    public static function populate(KernelTestCase $test): void
    {
        $connection = $test->getEntityManager()->getConnection();
        EvaluationServiceTest::populate($connection);
        self::truncate();
        $connection->executeStatement('DELETE FROM ohrm_user WHERE id IN (90, 91)');
        $roleId = $connection->fetchOne("SELECT id FROM ohrm_user_role WHERE name = 'ESS'");
        if ($roleId === false) {
            $connection->insert('ohrm_user_role', ['name' => 'ESS', 'display_name' => 'ESS', 'is_assignable' => 1, 'is_predefined' => 1]);
            $roleId = $connection->lastInsertId();
            self::$createdRoleId = (int)$roleId;
        }
        $connection->insert('ohrm_user', ['id' => 90, 'user_role_id' => $roleId, 'emp_number' => 6, 'user_name' => 'wfo-hr-90', 'user_password' => 'x', 'status' => 1, 'deleted' => 0]);
        $connection->insert('ohrm_user', ['id' => 91, 'user_role_id' => $roleId, 'emp_number' => 3, 'user_name' => 'wfo-ess-91', 'user_password' => 'x', 'status' => 1, 'deleted' => 0]);
    }

    public static function cleanUp(KernelTestCase $test): void
    {
        $connection = $test->getEntityManager()->getConnection();
        EvaluationServiceTest::cleanUp($connection);
        self::truncate();
        $connection->executeStatement('DELETE FROM ohrm_user WHERE id IN (90, 91)');
        if (self::$createdRoleId !== null) {
            $connection->delete('ohrm_user_role', ['id' => self::$createdRoleId]);
            self::$createdRoleId = null;
        }
    }

    private static function truncate(): void
    {
        TestDataService::truncateSpecificTables([WfoAttachmentAccess::class, WfoAttachment::class, WfoException::class]);
    }

    /**
     * @param string[] $wfoRoles WfoRoleResolver::ROLE_HR and/or ROLE_VIEWER
     */
    public static function actAs(KernelTestCase $test, ?int $empNumber, ?int $userId, array $wfoRoles = []): void
    {
        $authUser = $test->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn($userId);
        $authUser->method('getEmpNumber')->willReturn($empNumber);
        $helper = $test->getMockBuilder(DateTimeHelperService::class)->onlyMethods(['getNow'])->getMock();
        $helper->method('getNow')->willReturn(new DateTime(self::NOW_UTC, new DateTimeZone('UTC')));
        $resolver = $test->getMockBuilder(WfoRoleResolver::class)->onlyMethods(['isHr', 'isViewer', 'isPlanner'])->getMock();
        $resolver->method('isHr')->willReturn(in_array(WfoRoleResolver::ROLE_HR, $wfoRoles, true));
        $resolver->method('isViewer')->willReturn(in_array(WfoRoleResolver::ROLE_VIEWER, $wfoRoles, true));
        $resolver->method('isPlanner')->willReturn(in_array(WfoRoleResolver::ROLE_PLANNER, $wfoRoles, true));
        $test->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::DATETIME_HELPER_SERVICE => $helper,
            Services::WFO_ROLE_RESOLVER => $resolver,
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::USER_SERVICE => new UserService(),
        ]);
    }

    public static function insertException(KernelTestCase $test, int $empNumber, string $date, string $status = WfoException::STATUS_PENDING): int
    {
        $connection = $test->getEntityManager()->getConnection();
        $connection->insert('ohrm_wfo_exception', [
            'emp_number' => $empNumber,
            'date' => $date,
            'category' => WfoException::CATEGORY_PERSONAL,
            'reason' => 'Doctor visit',
            'status' => $status,
            'raised_by_hr' => 0,
            'created_at' => '2027-01-10 00:00:00',
        ]);
        return (int)$connection->lastInsertId();
    }

    public static function pdf(int $padding = 0): string
    {
        return "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n" . str_repeat(' ', $padding) . "%%EOF\n";
    }

    public static function png(): string
    {
        return base64_decode(self::PNG_BASE64);
    }

    private function getException(int $id): WfoException
    {
        return $this->getEntityManager()->find(WfoException::class, $id);
    }

    private function add(int $exceptionId, string $fileName, string $content): array
    {
        return (new AttachmentService())->addExceptionAttachment($this->getException($exceptionId), $fileName, $content);
    }

    private function assertRefused(callable $fn, string $message, string $key = 'attachment'): void
    {
        try {
            $fn();
            $this->fail('InvalidParamException expected');
        } catch (InvalidParamException $e) {
            $this->assertSame($message, $e->getErrorBag()[$key]->getMessage());
            // The API's 422 carries it, so the page shows the reason
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function testAddStoresTheTypeFinfoDetects(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        $pdf = $this->add($id, 'note.pdf', self::pdf());
        $png = $this->add($id, 'scan.PNG', self::png());
        $jpeg = $this->add($id, 'photo.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9");

        $this->assertSame(['application/pdf', 'image/png', 'image/jpeg'], [$pdf['fileType'], $png['fileType'], $jpeg['fileType']]);
        $this->assertSame(strlen(self::pdf()), $pdf['fileSize']);
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT emp_number, owner_type, owner_id, file_name, content, created_by FROM ohrm_wfo_attachment WHERE id = ?',
            [$pdf['id']]
        );
        $this->assertEquals(
            ['emp_number' => 3, 'owner_type' => 'EXCEPTION', 'owner_id' => $id, 'file_name' => 'note.pdf', 'content' => self::pdf(), 'created_by' => 91],
            $row
        );
    }

    /**
     * Review Focus 4: a file that claims to be an image (name and client type) but is PHP or HTML is refused
     */
    public function testFinfoDecidesTheType(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        $this->assertRefused(fn () => $this->add($id, 'shell.png', "<?php system(\$_GET['c']); ?>\n"), AttachmentService::TYPE_MESSAGE);
        $this->assertRefused(fn () => $this->add($id, 'page.png', "<html><body><script>alert(1)</script></body></html>\n"), AttachmentService::TYPE_MESSAGE);
        // a real type that disagrees with the extension, and one not allowed
        $this->assertRefused(fn () => $this->add($id, 'scan.pdf', self::png()), AttachmentService::TYPE_MESSAGE);
        $this->assertRefused(fn () => $this->add($id, 'notes.txt', "plain text\n"), AttachmentService::TYPE_MESSAGE);
        $this->assertSame(0, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_attachment'));
    }

    public function testSizeLimitComesFromTheSetting(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.attachment_max_mb'");
        $connection->insert('hs_hr_config', ['name' => 'wfo.attachment_max_mb', 'value' => '1']);
        try {
            $id = self::insertException($this, 3, '2027-01-07');
            $limit = 1024 * 1024;
            $this->assertSame($limit, (new AttachmentService())->getMaxBytes());
            $this->assertRefused(
                fn () => $this->add($id, 'big.pdf', self::pdf($limit + 1 - strlen(self::pdf()))),
                sprintf(AttachmentService::SIZE_MESSAGE, 1)
            );
            $this->assertSame($limit, $this->add($id, 'max.pdf', self::pdf($limit - strlen(self::pdf())))['fileSize']);
        } finally {
            $connection->executeStatement("DELETE FROM hs_hr_config WHERE name = 'wfo.attachment_max_mb'");
        }
    }

    public function testSixthFileIsRefused(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        for ($i = 1; $i <= AttachmentService::MAX_FILES; $i++) {
            $this->add($id, "file$i.pdf", self::pdf());
        }
        $this->assertRefused(fn () => $this->add($id, 'file6.pdf', self::pdf()), AttachmentService::COUNT_MESSAGE);
        // another exception has its own five
        $other = self::insertException($this, 3, '2027-01-12');
        $this->assertSame('one.pdf', $this->add($other, 'one.pdf', self::pdf())['fileName']);
    }

    public function testFileNameLosesItsPathAndIsCutKeepingTheExtension(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        $this->assertSame('report.pdf', $this->add($id, '../../etc/report.pdf', self::pdf())['fileName']);
        $this->assertSame('scan.pdf', $this->add($id, 'C:\\Users\\me\\scan.pdf', self::pdf())['fileName']);
        $long = $this->add($id, str_repeat('ä', 120) . '.pdf', self::pdf())['fileName'];
        $this->assertSame(100, mb_strlen($long));
        $this->assertStringEndsWith('ä.pdf', $long);
    }

    public function testListIsMetadataOnly(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        $this->add($id, 'a.pdf', self::pdf());
        $this->add($id, 'b.png', self::png());
        $this->getEntityManager()->clear();

        $list = (new AttachmentService())->getExceptionAttachments($this->getException($id));
        $this->assertSame(['a.pdf', 'b.png'], array_column($list, 'fileName'));
        $this->assertArrayNotHasKey('content', $list[0]);
        // and nothing loaded the content into the unit of work
        foreach ($this->getEntityManager()->getUnitOfWork()->getIdentityMap() as $class => $entities) {
            $this->assertNotSame(WfoAttachment::class, $class);
        }
    }

    public function testAddAndDeleteOnlyWhilePending(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        $first = $this->add($id, 'a.pdf', self::pdf())['id'];
        $second = $this->add($id, 'b.pdf', self::pdf())['id'];
        $service = new AttachmentService();

        $this->assertSame([$first], $service->deleteExceptionAttachments($this->getException($id), [$first]));
        $this->assertSame(
            [$second],
            array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT id FROM ohrm_wfo_attachment'))
        );

        $this->getEntityManager()->getConnection()->update('ohrm_wfo_exception', ['status' => WfoException::STATUS_APPROVED_WAIVED], ['id' => $id]);
        $this->assertRefused(
            fn () => $service->deleteExceptionAttachments($this->getException($id), [$second]),
            AttachmentService::NOT_PENDING_MESSAGE,
            'status'
        );
        $this->assertRefused(
            fn () => $this->add($id, 'late.pdf', self::pdf()),
            AttachmentService::NOT_PENDING_MESSAGE,
            'status'
        );
        $this->assertSame(1, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_attachment'));
    }

    public function testDeleteOfAnotherExceptionsAttachmentIsNotFound(): void
    {
        $mine = self::insertException($this, 3, '2027-01-07');
        $other = self::insertException($this, 3, '2027-01-12');
        $otherFile = $this->add($other, 'a.pdf', self::pdf())['id'];
        $mineFile = $this->add($mine, 'b.pdf', self::pdf())['id'];
        try {
            (new AttachmentService())->deleteExceptionAttachments($this->getException($mine), [$mineFile, $otherFile]);
            $this->fail('RecordNotFoundException expected');
        } catch (RecordNotFoundException $e) {
            $this->assertSame(2, (int)$this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM ohrm_wfo_attachment'));
        }
    }

    public function testReadContentWritesOneAccessRow(): void
    {
        $id = self::insertException($this, 3, '2027-01-07');
        $file = $this->add($id, 'a.pdf', self::pdf())['id'];
        $this->assertSame(self::pdf(), (new AttachmentService())->readContent($file, WfoAttachmentAccess::ACTION_DOWNLOAD));
        $this->assertEquals(
            [['attachment_id' => $file, 'user_id' => 91, 'action' => 'DOWNLOAD', 'accessed_at' => self::NOW_UTC]],
            $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT attachment_id, user_id, action, accessed_at FROM ohrm_wfo_attachment_access'
            )
        );
    }
}
