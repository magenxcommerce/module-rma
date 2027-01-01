<?php
/**
 * Mage-OS
 * Copyright (c) Mage-OS Association (https://mage-os.org/)
 * SPDX-License-Identifier: MIT
 *
 * Forked from mage-os/module-rma 2.4.1 into Magenx_Rma / Magenx_RmaGraphQl;
 * identifiers renamed, GraphQL surface split into a sibling module.
 * Modified by MagenX: more files than allowed refuse the whole upload; pending uploads
 * are kept per uploader and pruned after a day; the stored size comes from the file;
 * a file never replaces another one of the same name in the folder of the RMA.
 */
declare(strict_types=1);

namespace Magenx\Rma\Service;

use Magento\Framework\Exception\FileSystemException;
use Magenx\Rma\Api\AttachmentRepositoryInterface;
use Magenx\Rma\Api\Data\AttachmentInterface;
use Magenx\Rma\Api\Data\AttachmentInterfaceFactory;
use Magenx\Rma\Helper\ModuleConfig;
use Magenx\Rma\Model\ResourceModel\Attachment\CollectionFactory as AttachmentCollectionFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\File\Mime;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\MediaStorage\Model\File\UploaderFactory;
use Magenx\Rma\Model\Config\Source\AllowedExtensions;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class AttachmentService
{
    const BASE_TMP_PATH = 'rma/tmp';
    const TMP_TTL_SECONDS = 86400;
    const BASE_PATH = 'rma/attachments';
    const BYTES_PER_KB = 1024;
    const BYTES_PER_MB = 1024 * 1024;

    protected WriteInterface $varDirectory;

    /**
     * @param Filesystem $filesystem
     * @param UploaderFactory $uploaderFactory
     * @param ModuleConfig $moduleConfig
     * @param AttachmentInterfaceFactory $attachmentFactory
     * @param AttachmentRepositoryInterface $attachmentRepository
     * @param AttachmentCollectionFactory $attachmentCollectionFactory
     * @param Mime $mime
     * @param JsonSerializer $jsonSerializer
     * @throws FileSystemException
     */
    public function __construct(
        Filesystem $filesystem,
        protected readonly UploaderFactory $uploaderFactory,
        protected readonly ModuleConfig $moduleConfig,
        protected readonly AttachmentInterfaceFactory $attachmentFactory,
        protected readonly AttachmentRepositoryInterface $attachmentRepository,
        protected readonly AttachmentCollectionFactory $attachmentCollectionFactory,
        protected readonly Mime $mime,
        protected readonly JsonSerializer $jsonSerializer
    ) {
        $this->varDirectory = $filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
    }

    /**
     * Pending uploads live in a folder per uploader (e.g. "admin_5"), so one admin cannot
     * claim another's pending file by naming it, and a save only finds its own uploads.
     *
     * @param string $scope
     * @return string Path relative to var/
     */
    protected function tmpDir(string $scope): string
    {
        $scope = preg_replace('/[^a-z0-9_]/i', '', $scope);

        return $scope === '' ? self::BASE_TMP_PATH : self::BASE_TMP_PATH . '/' . $scope;
    }

    /**
     * Removes this uploader's pending files older than TMP_TTL_SECONDS: uploads that
     * were never attached otherwise stay on disk forever.
     *
     * @param string $scope
     * @return void
     */
    protected function pruneTmp(string $scope): void
    {
        $dir = $this->tmpDir($scope);

        try {
            if (!$this->varDirectory->isExist($dir)) {
                return;
            }
            $cutoff = time() - self::TMP_TTL_SECONDS;
            foreach ($this->varDirectory->read($dir) as $path) {
                $modified = (int)($this->varDirectory->stat($path)['mtime'] ?? 0);
                if ($this->varDirectory->isFile($path) && $modified < $cutoff) {
                    $this->varDirectory->delete($path);
                }
            }
        } catch (\Exception) {
            // Cleanup is best effort; it never blocks an upload.
            return;
        }
    }

    /**
     * @param string $fileId
     * @param int $storeId
     * @param string $scope Uploader folder, see tmpDir()
     * @return array
     * @throws LocalizedException
     */
    public function uploadToTmp(string $fileId, int $storeId = 0, string $scope = ''): array
    {
        $maxBytes = $this->moduleConfig->getMaxAttachmentFileSizeBytes($storeId);

        // phpcs:ignore Magento2.Security.Superglobal.SuperglobalUsageError -- size pre-check only; the upload itself goes through uploaderFactory below.
        if (isset($_FILES[$fileId]['size']) && $_FILES[$fileId]['size'] > $maxBytes) {
            throw new LocalizedException(
                __('File exceeds the maximum allowed size of %1 MB.', $this->moduleConfig->getMaxAttachmentFileSize($storeId))
            );
        }

        $uploader = $this->uploaderFactory->create(['fileId' => $fileId]);
        $uploader->setAllowedExtensions($this->moduleConfig->getAllowedAttachmentExtensions($storeId));
        $uploader->setAllowRenameFiles(true);
        $uploader->setFilesDispersion(false);

        if (!$uploader->checkMimeType($this->getAllowedMimeTypes($storeId))) {
            throw new LocalizedException(__('File type not allowed.'));
        }

        $this->pruneTmp($scope);
        $tmpDir = $this->tmpDir($scope);
        $tmpPath = $this->varDirectory->getAbsolutePath($tmpDir);
        $result = $uploader->save($tmpPath);

        if (!$result) {
            throw new LocalizedException(__('File cannot be saved to the temporary folder.'));
        }

        $fullPath = $tmpPath . '/' . $result['file'];
        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged -- size of a just-written local temp file; no store abstraction involved.
        $fileSize = (int)filesize($fullPath);

        if ($fileSize > $maxBytes) {
            $this->varDirectory->delete($tmpDir . '/' . $result['file']);
            throw new LocalizedException(
                __('File exceeds the maximum allowed size of %1 MB.', $this->moduleConfig->getMaxAttachmentFileSize($storeId))
            );
        }

        return [
            'file' => $result['file'],
            'name' => $result['name'] ?? $result['file'],
            'size' => $fileSize,
            'type' => $result['type'] ?? '',
            'tmp_path' => $tmpDir . '/' . $result['file'],
        ];
    }

    /**
     * @param int $rmaId
     * @param array $tmpFiles
     * @param int|null $commentId
     * @param int $storeId
     * @param string $scope Uploader folder the files were uploaded to, see tmpDir()
     * @return AttachmentInterface[]
     * @throws LocalizedException
     */
    public function moveFromTmpAndSave(
        int $rmaId,
        array $tmpFiles,
        ?int $commentId = null,
        int $storeId = 0,
        string $scope = ''
    ): array {
        $maxFiles = $this->moduleConfig->getMaxAttachmentFiles($storeId);

        // More files than allowed refuse the whole upload (PRD FR-M3, BR-40); silently
        // dropping the extra files lost them without telling anyone.
        if (count($tmpFiles) > $maxFiles) {
            throw new LocalizedException(__('You can attach at most %1 files at a time.', $maxFiles));
        }

        $saved = [];

        foreach ($tmpFiles as $tmpFile) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged -- string-level basename, used to strip any directory part from an untrusted name.
            $fileName = basename($tmpFile['file'] ?? '');
            if ($fileName === '') {
                continue;
            }

            $sourcePath = $this->tmpDir($scope) . '/' . $fileName;
            $destDir = self::BASE_PATH . '/' . $rmaId;

            if (!$this->varDirectory->isExist($sourcePath)) {
                continue;
            }

            $this->varDirectory->create($destDir);
            // renameFile() replaces an existing file, and an earlier comment may have
            // brought one of the same name. The customer still sees the original name.
            $destPath = $this->freePath($destDir, $fileName);
            $this->varDirectory->renameFile($sourcePath, $destPath);

            $absolutePath = $this->varDirectory->getAbsolutePath($destPath);
            $mimeType = $this->mime->getMimeType($absolutePath);

            $attachment = $this->attachmentFactory->create();
            $attachment->setRmaId($rmaId);
            $attachment->setCommentId($commentId);
            $attachment->setFileName($tmpFile['name'] ?? $fileName);
            $attachment->setFilePath($destPath);
            // The size comes from the stored file, not from the client's JSON.
            $attachment->setFileSize((int)($this->varDirectory->stat($destPath)['size'] ?? 0));
            $attachment->setMimeType($mimeType);

            $this->attachmentRepository->save($attachment);
            $saved[] = $attachment;
        }

        return $saved;
    }

    /**
     * @param string $dir
     * @param string $fileName
     * @return string Path in $dir that no file has yet: photo.jpg, photo_1.jpg, photo_2.jpg
     */
    private function freePath(string $dir, string $fileName): string
    {
        $dot = (int)strrpos($fileName, '.');
        $name = $dot > 0 ? substr($fileName, 0, $dot) : $fileName;
        $extension = $dot > 0 ? substr($fileName, $dot) : '';

        $path = $dir . '/' . $fileName;
        for ($index = 1; $this->varDirectory->isExist($path); $index++) {
            $path = $dir . '/' . $name . '_' . $index . $extension;
        }

        return $path;
    }

    /**
     * @param int $rmaId
     * @return AttachmentInterface[]
     */
    public function getByRmaId(int $rmaId): array
    {
        $collection = $this->attachmentCollectionFactory->create();
        $collection->addFieldToFilter(AttachmentInterface::RMA_ID, $rmaId);
        $collection->setOrder(AttachmentInterface::CREATED_AT, 'ASC');

        return $collection->getItems();
    }

    /**
     * @param int $commentId
     * @return AttachmentInterface[]
     */
    public function getByCommentId(int $commentId): array
    {
        $collection = $this->attachmentCollectionFactory->create();
        $collection->addFieldToFilter(AttachmentInterface::COMMENT_ID, $commentId);
        $collection->setOrder(AttachmentInterface::CREATED_AT, 'ASC');

        return $collection->getItems();
    }

    /**
     * @param int[] $commentIds
     * @return AttachmentInterface[]
     */
    public function getByCommentIds(array $commentIds): array
    {
        $collection = $this->attachmentCollectionFactory->create();
        $collection->addFieldToFilter(AttachmentInterface::COMMENT_ID, ['in' => $commentIds]);
        $collection->setOrder(AttachmentInterface::CREATED_AT, 'ASC');

        return $collection->getItems();
    }

    /**
     * @param AttachmentInterface $attachment
     * @return string
     * @throws LocalizedException
     */
    public function getAbsolutePath(AttachmentInterface $attachment): string
    {
        $resolved = $this->varDirectory->getAbsolutePath($attachment->getFilePath());
        $basePath = rtrim($this->varDirectory->getAbsolutePath(self::BASE_PATH), '/') . '/';

        if (!str_starts_with($resolved, $basePath)) {
            throw new LocalizedException(__('Invalid attachment path.'));
        }

        return $resolved;
    }

    /**
     * @param AttachmentInterface $attachment
     * @return void
     * @throws LocalizedException
     */
    public function deleteAttachment(AttachmentInterface $attachment): void
    {
        // Resolve through getAbsolutePath() rather than deleting the stored path
        // directly: it is the guard that asserts the path is still inside
        // BASE_PATH, so a tampered file_path row cannot reach the rest of var/.
        $this->getAbsolutePath($attachment);

        $filePath = $attachment->getFilePath();

        $this->attachmentRepository->delete($attachment);

        // Attachments saved before names were kept apart can share one file.
        if (!$this->isPathInUse($filePath) && $this->varDirectory->isExist($filePath)) {
            $this->varDirectory->delete($filePath);
        }
    }

    /**
     * @param string $filePath
     * @return bool
     */
    private function isPathInUse(string $filePath): bool
    {
        $collection = $this->attachmentCollectionFactory->create();
        $collection->addFieldToFilter(AttachmentInterface::FILE_PATH, $filePath);

        return $collection->getSize() > 0;
    }

    /**
     * @param string $json
     * @param int $rmaId
     * @param int|null $commentId
     * @param int $storeId
     * @return void
     * @throws LocalizedException
     * @param string $scope Uploader folder, see tmpDir()
     */
    public function saveFromJson(
        string $json,
        int $rmaId,
        ?int $commentId = null,
        int $storeId = 0,
        string $scope = ''
    ): void {
        if ($json === '' || $json === '[]') {
            return;
        }

        $tmpFiles = $this->jsonSerializer->unserialize($json);
        if (!is_array($tmpFiles) || empty($tmpFiles)) {
            return;
        }

        $this->moveFromTmpAndSave($rmaId, $tmpFiles, $commentId, $storeId, $scope);
    }

    /**
     * @param AttachmentInterface $attachment
     * @param FileFactory $fileFactory
     * @return ResponseInterface
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function createDownloadResponse(
        AttachmentInterface $attachment,
        FileFactory $fileFactory
    ): ResponseInterface {
        $filePath = $this->getAbsolutePath($attachment);

        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged -- local temp path already resolved through Filesystem; a plain existence check is enough.
        if (!file_exists($filePath)) {
            throw new NoSuchEntityException(__('File not found.'));
        }

        return $fileFactory->create(
            $attachment->getFileName(),
            ['type' => 'filename', 'value' => $filePath],
            DirectoryList::VAR_DIR,
            $attachment->getMimeType()
        );
    }

    /**
     * @param int $bytes
     * @return string
     */
    public function formatFileSize(int $bytes): string
    {
        if ($bytes < self::BYTES_PER_KB) {
            return $bytes . ' B';
        }

        if ($bytes < self::BYTES_PER_MB) {
            return round($bytes / self::BYTES_PER_KB, 1) . ' KB';
        }

        return round($bytes / self::BYTES_PER_MB, 1) . ' MB';
    }

    /**
     * Returns the MIME types permitted for the configured extensions.
     *
     * @param int $storeId
     * @return string[]
     */
    private function getAllowedMimeTypes(int $storeId = 0): array
    {
        $allowed = [];
        foreach ($this->moduleConfig->getAllowedAttachmentExtensions($storeId) as $ext) {
            if (isset(AllowedExtensions::EXTENSION_MIME_MAP[$ext])) {
                array_push($allowed, ...AllowedExtensions::EXTENSION_MIME_MAP[$ext]);
            }
        }

        return array_unique($allowed);
    }

    /**
     * @param AttachmentInterface $attachment
     * @return array
     */
    public function toArray(AttachmentInterface $attachment): array
    {
        return [
            'entity_id' => $attachment->getEntityId(),
            'rma_id' => $attachment->getRmaId(),
            'comment_id' => $attachment->getCommentId(),
            'file_name' => $attachment->getFileName(),
            'file_size' => $attachment->getFileSize(),
            'file_size_label' => $this->formatFileSize((int)$attachment->getFileSize()),
            'mime_type' => $attachment->getMimeType(),
            'created_at' => $attachment->getCreatedAt(),
        ];
    }
}
