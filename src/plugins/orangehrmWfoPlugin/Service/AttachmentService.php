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

namespace OrangeHRM\Wfo\Service;

use finfo;
use InvalidArgumentException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Api\V2\Exception\RecordNotFoundException;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\WfoAttachment;
use OrangeHRM\Entity\WfoAttachmentAccess;
use OrangeHRM\Entity\WfoException;
use OrangeHRM\Entity\WfoHometownRequest;
use OrangeHRM\Wfo\Dao\WfoAttachmentDao;
use OrangeHRM\Wfo\Traits\Service\WfoClockTrait;
use Throwable;

/**
 * Fork patch (WFO)
 * Files of exceptions and home-town requests, stored like ohrm_claim_attachment (NFR-10, T-R29): PDF, PNG or
 * JPEG as detected by finfo, agreeing with the extension; at most `wfo.attachment_max_mb` each and MAX_FILES per
 * owner; added and removed only while the exception is pending (a home-town request: pending, or also approved for
 * WFO HR). Who may call is decided by the endpoints (owner on /my, WfoHr otherwise) and by the file route.
 */
class AttachmentService
{
    use AuthUserTrait;
    use EntityManagerHelperTrait;
    use WfoClockTrait;

    public const MAX_FILES = 5;
    public const DEFAULT_MAX_MB = 5;
    public const FILE_NAME_MAX_LENGTH = 100;
    /**
     * extension => the type finfo must detect
     */
    public const TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ];
    public const INLINE_TYPES = ['image/png', 'image/jpeg'];

    public const TYPE_MESSAGE = 'Only PDF, PNG and JPEG files can be attached';
    public const SIZE_MESSAGE = 'The file can be at most %d MB';
    public const COUNT_MESSAGE = 'At most 5 files can be attached';
    public const NOT_PENDING_MESSAGE = 'Attachments can only be added or removed while the exception is pending';
    public const HOMETOWN_NOT_PENDING_MESSAGE = 'Attachments can only be added or removed while the request is pending or needs information';
    public const HOMETOWN_FINAL_MESSAGE = 'Attachments can not be changed once the request is rejected or cancelled';

    private ?WfoAttachmentDao $wfoAttachmentDao = null;
    private ?WfoSettingsService $wfoSettingsService = null;
    private ?WfoEmployeeLock $wfoEmployeeLock = null;

    public function getWfoAttachmentDao(): WfoAttachmentDao
    {
        return $this->wfoAttachmentDao ??= new WfoAttachmentDao();
    }

    public function getWfoSettingsService(): WfoSettingsService
    {
        return $this->wfoSettingsService ??= new WfoSettingsService();
    }

    public function getWfoEmployeeLock(): WfoEmployeeLock
    {
        return $this->wfoEmployeeLock ??= new WfoEmployeeLock();
    }

    public function getMaxBytes(): int
    {
        $value = $this->getWfoSettingsService()->getConfig(WfoSettingsService::CONFIG_ATTACHMENT_MAX_MB);
        $mb = $value === '' ? self::DEFAULT_MAX_MB : max(1, (int)$value);
        return $mb * 1024 * 1024;
    }

    /**
     * Metadata only, oldest first
     * @return array[] see WfoAttachmentDao::getAttachmentMetadata
     */
    public function getExceptionAttachments(WfoException $exception): array
    {
        return $this->getWfoAttachmentDao()
            ->getAttachmentMetadata(WfoAttachment::OWNER_EXCEPTION, $exception->getId());
    }

    /**
     * @return array the new attachment's metadata
     * @throws InvalidParamException
     */
    public function addExceptionAttachment(WfoException $exception, string $fileName, string $content): array
    {
        return $this->addAttachment(
            WfoAttachment::OWNER_EXCEPTION,
            $exception->getId(),
            $exception->getEmployee(),
            fn () => $this->assertPending($exception),
            $fileName,
            $content
        );
    }

    /**
     * @param int[] $ids all must be the exception's (else 404)
     * @return int[] the deleted ids
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function deleteExceptionAttachments(WfoException $exception, array $ids): array
    {
        return $this->deleteAttachments(
            WfoAttachment::OWNER_EXCEPTION,
            $exception->getId(),
            $exception->getEmployee()->getEmpNumber(),
            fn () => $this->assertPending($exception),
            $ids
        );
    }

    /**
     * Metadata only, oldest first
     * @return array[] see WfoAttachmentDao::getAttachmentMetadata
     */
    public function getHometownAttachments(WfoHometownRequest $request): array
    {
        return $this->getWfoAttachmentDao()
            ->getAttachmentMetadata(WfoAttachment::OWNER_HOMETOWN, $request->getId());
    }

    /**
     * The employee adds while the request is pending; WFO HR while it is pending or approved
     * @return array the new attachment's metadata
     * @throws InvalidParamException
     */
    public function addHometownAttachment(WfoHometownRequest $request, string $fileName, string $content, bool $byHr): array
    {
        return $this->addAttachment(
            WfoAttachment::OWNER_HOMETOWN,
            $request->getId(),
            $request->getEmployee(),
            fn () => $this->assertHometownEditable($request, $byHr),
            $fileName,
            $content
        );
    }

    /**
     * Same states as addHometownAttachment()
     * @param int[] $ids all must be the request's (else 404)
     * @return int[] the deleted ids
     * @throws InvalidParamException|RecordNotFoundException
     */
    public function deleteHometownAttachments(WfoHometownRequest $request, array $ids, bool $byHr): array
    {
        return $this->deleteAttachments(
            WfoAttachment::OWNER_HOMETOWN,
            $request->getId(),
            $request->getEmployee()->getEmpNumber(),
            fn () => $this->assertHometownEditable($request, $byHr),
            $ids
        );
    }

    /**
     * @param callable $assertState run under the employee lock; throws when the owner can't change
     * @throws InvalidParamException
     */
    private function addAttachment(
        string $ownerType,
        int $ownerId,
        Employee $employee,
        callable $assertState,
        string $fileName,
        string $content
    ): array {
        $fileName = $this->cleanFileName($fileName);
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (!isset(self::TYPES[$extension]) || self::TYPES[$extension] !== $type) {
            throw $this->invalidParam(self::TYPE_MESSAGE);
        }
        $maxBytes = $this->getMaxBytes();
        if (strlen($content) > $maxBytes) {
            throw $this->invalidParam(sprintf(self::SIZE_MESSAGE, intdiv($maxBytes, 1024 * 1024)));
        }
        $dao = $this->getWfoAttachmentDao();
        $id = $this->getWfoEmployeeLock()->run(
            $employee->getEmpNumber(),
            function () use ($dao, $ownerType, $ownerId, $employee, $assertState, $fileName, $type, $content) {
                $assertState();
                if ($dao->countAttachments($ownerType, $ownerId) >= self::MAX_FILES) {
                    throw $this->invalidParam(self::COUNT_MESSAGE);
                }
                $attachment = new WfoAttachment();
                $attachment->setEmployee($employee);
                $attachment->setOwnerType($ownerType);
                $attachment->setOwnerId($ownerId);
                $attachment->setFileName($fileName);
                $attachment->setFileType($type);
                $attachment->setFileSize(strlen($content));
                $attachment->setContent($content);
                $attachment->setCreatedAt($this->getWfoClock()->nowUtc());
                $attachment->setCreatedBy($this->getUserReference());
                $dao->saveAttachment($attachment);
                // the content stays out of this request's memory once saved
                $this->getEntityManager()->detach($attachment);
                return $attachment->getId();
            }
        );
        return $dao->getAttachmentMetadataById($id);
    }

    /**
     * @param callable $assertState run under the employee lock
     * @param int[] $ids
     * @return int[]
     * @throws InvalidParamException|RecordNotFoundException
     */
    private function deleteAttachments(
        string $ownerType,
        int $ownerId,
        int $empNumber,
        callable $assertState,
        array $ids
    ): array {
        $dao = $this->getWfoAttachmentDao();
        return $this->getWfoEmployeeLock()->run(
            $empNumber,
            function () use ($dao, $ownerType, $ownerId, $assertState, $ids) {
                $assertState();
                $ids = array_values(array_unique(array_map('intval', $ids)));
                $owned = $dao->getOwnedIds($ownerType, $ownerId, $ids);
                if ($ids === [] || count($owned) !== count($ids)) {
                    throw new RecordNotFoundException();
                }
                $dao->deleteAttachments($ownerType, $ownerId, $ids);
                return $ids;
            }
        );
    }

    /**
     * @throws InvalidParamException
     */
    private function assertPending(WfoException $exception): void
    {
        $this->getEntityManager()->refresh($exception);
        if ($exception->getStatus() !== WfoException::STATUS_PENDING) {
            throw $this->invalidParam(self::NOT_PENDING_MESSAGE, 'status');
        }
    }

    /**
     * @throws InvalidParamException
     */
    private function assertHometownEditable(WfoHometownRequest $request, bool $byHr): void
    {
        $this->getEntityManager()->refresh($request);
        $allowed = $byHr ? WfoHometownRequest::ACTIVE_STATUSES : [
            WfoHometownRequest::STATUS_PENDING,
            WfoHometownRequest::STATUS_INFO_REQUESTED,
        ];
        if (!in_array($request->getStatus(), $allowed, true)) {
            throw $this->invalidParam(
                $byHr ? self::HOMETOWN_FINAL_MESSAGE : self::HOMETOWN_NOT_PENDING_MESSAGE,
                'status'
            );
        }
    }

    /**
     * The file content, with one access row written in the same transaction (FR-8.2)
     * @param string $action WfoAttachmentAccess::ACTION_VIEW or ACTION_DOWNLOAD
     */
    public function readContent(int $id, string $action): string
    {
        $this->beginTransaction();
        try {
            $access = new WfoAttachmentAccess();
            $access->setAttachment($this->getReference(WfoAttachment::class, $id));
            $access->setUser($this->getUserReference());
            $access->setAction($action);
            $access->setAccessedAt($this->getWfoClock()->nowUtc());
            $dao = $this->getWfoAttachmentDao();
            $dao->saveAccess($access);
            $content = $dao->getContent($id) ?? throw new RecordNotFoundException();
            $this->commitTransaction();
            return $content;
        } catch (Throwable $e) {
            $this->rollBackTransaction();
            throw $e;
        }
    }

    /**
     * Without any path, control characters cut out, at most 100 characters keeping the extension
     */
    private function cleanFileName(string $fileName): string
    {
        $fileName = preg_replace('/[\x00-\x1F\x7F]/u', '', $fileName) ?? '';
        $fileName = preg_replace('#^.*[/\\\\]#', '', $fileName) ?? '';
        if (mb_strlen($fileName) <= self::FILE_NAME_MAX_LENGTH) {
            return $fileName;
        }
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $suffix = $extension === '' ? '' : '.' . $extension;
        $stem = mb_substr($fileName, 0, mb_strlen($fileName) - mb_strlen($suffix));
        return mb_substr($stem, 0, self::FILE_NAME_MAX_LENGTH - mb_strlen($suffix)) . $suffix;
    }

    private function getUserReference(): ?User
    {
        $userId = $this->getAuthUser()->getUserId();
        return $userId === null ? null : $this->getReference(User::class, $userId);
    }

    private function invalidParam(string $message, string $key = 'attachment'): InvalidParamException
    {
        // The message too, so the API's 422 names the reason for the page to show
        return new InvalidParamException([$key => new InvalidArgumentException($message)], $message);
    }
}
