<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\ApiPlatform;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Attachments\Attachment;
use App\Exceptions\AttachmentDownloadException;
use App\Exceptions\AttachmentUploadException;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Services\Attachments\FileTypeFilterTools;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * This state processor handles the upload property set on the deserialized attachment entity and
 * calls the upload handler service to handle the upload.
 */
final readonly class HandleAttachmentsUploadsProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private ProcessorInterface $removeProcessor,
        private AttachmentSubmitHandler $attachmentSubmitHandler,
        private FileTypeFilterTools $fileTypeFilterTools,
        private Security $security,
    ) {

    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($operation instanceof DeleteOperationInterface) {
            return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
        }

        //Check if the attachment has any upload data we need to handle
        //This have to happen before the persist processor is called, because the changes on the entity must be saved!
        if ($data instanceof Attachment && $data->getUpload()) {
            $upload = $data->getUpload();
            //Reset the upload data
            $data->setUpload(null);

            //Changing the privacy of an attachment (moving its file between public and private storage) requires the
            //show_private permission, just like in the web form. Otherwise, a user could make private files public.
            if ($upload->private !== null && $upload->private !== $data->isSecure()
                && !$this->security->isGranted('@attachments.show_private')) {
                throw new AccessDeniedHttpException('You are not allowed to change the privacy of attachments!');
            }

            //Same restriction as for uploads in the web form: The file must match the filter of the attachment type.
            //Like there, downloaded files are not checked.
            $filter = $data->getAttachmentType()?->getFiletypeFilter() ?? '';
            if ($upload->data !== null && !$this->fileTypeFilterTools->isExtensionAllowed($filter,
                pathinfo($upload->filename ?? '', PATHINFO_EXTENSION))) {
                throw new UnprocessableEntityHttpException(sprintf(
                    'The attachment type does not allow this file type. The filename must match the filter "%s".', $filter));
            }

            try {
                $this->attachmentSubmitHandler->handleUpload($data, $upload);
            } catch (AttachmentDownloadException|AttachmentUploadException $exception) {
                //If the file could not be stored, it is a problem of the server and not of the request
                if ($exception->getPrevious() instanceof IOExceptionInterface) {
                    throw $exception;
                }
                throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
