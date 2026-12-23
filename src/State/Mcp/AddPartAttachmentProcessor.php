<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\State\Mcp;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Part;
use App\Mcp\DTO\AddPartAttachmentInput;
use App\Services\Attachments\AttachmentManager;
use App\Services\Attachments\AttachmentReverseSearch;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Services\Attachments\FileTypeFilterTools;
use App\Services\LogSystem\EventCommentHelper;
use App\Settings\AISettings\McpSettings;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Adds an attachment to a part from a URL (optionally downloaded by the server) or from base64-encoded data.
 * All file handling (download, size limits, the allow-downloads setting, local network protection, SVG
 * sanitizing, blacklisted extensions, main picture selection) is delegated to AttachmentSubmitHandler, so the
 * result is the same as adding the attachment in the web UI or via the REST API.
 */
final class AddPartAttachmentProcessor implements ProcessorInterface
{
    use McpToolErrorHandling;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly AttachmentSubmitHandler $attachmentSubmitHandler,
        private readonly EventCommentHelper $eventCommentHelper,
        private readonly McpSettings $mcpSettings,
        private readonly AttachmentManager $attachmentManager,
        private readonly AttachmentReverseSearch $attachmentReverseSearch,
        private readonly FileTypeFilterTools $fileTypeFilterTools,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Part|CallToolResult
    {
        return $this->runCatchingExpectedErrors(function () use ($data) {
            $this->mcpSettings->assertEditingEnabled();

            return $this->addAttachment($data);
        });
    }

    private function addAttachment(mixed $data): Part
    {
        if (!$data instanceof AddPartAttachmentInput) {
            throw new \InvalidArgumentException('Expected AddPartAttachmentInput');
        }

        $part = $this->entityManager->find(Part::class, $data->partId);
        if (!$part instanceof Part) {
            throw new NotFoundHttpException(sprintf('Part with id %d not found.', $data->partId));
        }

        $type = $this->entityManager->find(AttachmentType::class, $data->attachmentTypeId);
        if (!$type instanceof AttachmentType) {
            throw new NotFoundHttpException(sprintf('Attachment type with id %d not found.', $data->attachmentTypeId));
        }
        //Same restriction as the attachment type choice in the web form (e.g. "Avatars" is only for users)
        if (!$type->isAllowedForTarget(PartAttachment::class)) {
            throw new BadRequestHttpException(sprintf('Attachment type with id %d can not be used for part attachments.', $data->attachmentTypeId));
        }

        $attachment = new PartAttachment();
        $attachment->setAttachmentType($type);
        $attachment->setName($data->name ?? $this->deriveName($data));
        if ($data->url !== null && $data->url !== '') {
            $attachment->setURL($data->url);
        }
        $part->addAttachment($attachment);

        //Explicit per-object check (mapped to "edit" on the part by AttachmentVoter), in addition to the McpTool's
        //`security` expression, which can not check a specific part
        if (!$this->authorizationChecker->isGranted('create', $attachment)) {
            throw new AccessDeniedException(sprintf('You are not allowed to add attachments to part with id %d.', $part->getID()));
        }

        if ($data->private && !$this->authorizationChecker->isGranted('@attachments.show_private')) {
            throw new AccessDeniedException('You are not allowed to create private attachments.');
        }

        //Validate before touching any files, so that e.g. an unsafe URL scheme is rejected before a download
        $this->validator->validate($attachment);

        //Same restriction as for uploads in the web form: The file must match the filter of the attachment type.
        //Like there, downloaded files are not checked.
        if ($data->data !== null && $data->data !== '' && !$this->fileTypeFilterTools->isExtensionAllowed(
            $type->getFiletypeFilter(), pathinfo($data->filename ?? '', PATHINFO_EXTENSION))) {
            throw new BadRequestHttpException(sprintf(
                'Attachment type with id %d does not allow this file type. The filename must match the filter "%s".',
                $data->attachmentTypeId, $type->getFiletypeFilter()));
        }

        $upload = new AttachmentUpload(
            file: null,
            //An empty data string means "no data" (validateSource() treats it that way too), not an empty file
            data: $data->data === '' ? null : $data->data,
            filename: $data->filename,
            downloadUrl: $data->download,
            private: $data->private,
            becomePreviewIfEmpty: true,
        );

        try {
            $this->attachmentSubmitHandler->handleUpload($attachment, $upload);
        } catch (\RuntimeException $e) {
            //Download disabled, download failed, file too big, ... - all things the caller can act on
            throw new BadRequestHttpException('Could not add attachment: '.$e->getMessage(), $e);
        }

        if ($data->setAsMainPicture) {
            if (!$attachment->isPicture()) {
                //handleUpload() already stored the uploaded/downloaded file, but the attachment won't be saved
                $file = $this->attachmentManager->attachmentToFile($attachment);
                if ($file instanceof \SplFileInfo) {
                    $this->attachmentReverseSearch->deleteIfNotUsed($file, 0);
                }
                throw new BadRequestHttpException('The attachment is not a picture, so it can not be the main picture.');
            }
            $part->setMasterPictureAttachment($attachment);
        }

        if ($data->logComment !== null && $data->logComment !== '' && !$this->eventCommentHelper->isMessageSet()) {
            $this->eventCommentHelper->setMessage($data->logComment);
        }

        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        return $part;
    }

    private function deriveName(AddPartAttachmentInput $data): string
    {
        if ($data->filename !== null && $data->filename !== '') {
            return $data->filename;
        }

        $path = parse_url($data->url ?? '', PHP_URL_PATH);
        $basename = is_string($path) ? basename($path) : '';

        return $basename !== '' ? urldecode($basename) : ($data->url ?? 'Attachment');
    }
}
