<?php

declare(strict_types=1);

/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
namespace App\Services\Parts;

use App\Entity\Attachments\AttachmentUpload;
use App\Entity\Parts\StorageLocation;
use App\Exceptions\AttachmentDownloadException;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Settings\SystemSettings\AttachmentsSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function Symfony\Component\Translation\t;

final readonly class PartsTableActionHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
        private AttachmentSubmitHandler $attachmentSubmitHandler,
        private AttachmentsSettings $attachmentsSettings,
    ) {
    }

    /**
     * Converts the given array to an array of Parts.
     *
     * @param string $ids a comma separated list of Part IDs
     *
     * @return Part[]
     */
    public function idStringToArray(string $ids): array
    {
        //Skip everything which is not an ID (e.g. empty strings), as PostgreSQL rejects them in integer columns
        $id_array = array_filter(explode(',', $ids), ctype_digit(...));

        $repo = $this->entityManager->getRepository(Part::class);

        return $repo->getElementsFromIDArray($id_array);
    }

    /**
     * @param Part[] $selected_parts
     * @return RedirectResponse|null Returns a redirect response if the user should be redirected to another page, otherwise null
     * //@param-out list<array{'part': Part, 'message': string|TranslatableInterface}>|array<void> $errors
     */
    public function handleAction(string $action, array $selected_parts, ?int $target_id, ?string $redirect_url = null, array &$errors = []): ?RedirectResponse
    {
        if ($action === 'add_to_project') {
            return new RedirectResponse(
                //If no project was selected, it can be chosen on the next page
                $this->urlGenerator->generate($target_id !== null ? 'project_add_parts' : 'project_add_parts_no_id', [
                    ...($target_id !== null ? ['id' => $target_id] : []),
                    'parts' => implode(',', array_map(static fn (Part $part) => $part->getID(), $selected_parts)),
                    '_redirect' => $redirect_url
                ])
            );
        }

        if ($action === 'generate_label' || $action === 'generate_label_lot') {
            //For parts we can just use the comma separated part IDs
            if ($action === 'generate_label') {
                $targets = implode(',', array_map(static fn (Part $part) => $part->getID(), $selected_parts));
            } else { //For lots we have to extract the part lots
                $targets = implode(',', array_map(static fn(Part $part): string => //We concat the lot IDs of every part with a comma (which are later concated with a comma too per part)
implode(',', array_map(static fn (PartLot $lot) => $lot->getID(), $part->getPartLots()->toArray())), $selected_parts));
            }

            return new RedirectResponse(
                $this->urlGenerator->generate($target_id !== 0 && $target_id !== null ? 'label_dialog_profile' : 'label_dialog', [
                    'profile' => $target_id,
                    'target_id' => $targets,
                    'generate' => '1',
                    'target_type' => $action === 'generate_label_lot' ? 'part_lot' : 'part',
                ])
            );
        }

        //When action starts with "export_" we have to redirect to the export controller
        $matches = [];
        if (preg_match('/^export_(json|yaml|xml|csv|csv_escaped|xlsx)$/', $action, $matches)) {
            $level = match ($target_id) {
                2 => 'extended',
                3 => 'full',
                default => 'simple',
            };

            //The IDs of many parts are too long for a URL: with this status code, the browser sends the submitted form
            //(which contains the IDs) again to the new URL
            return new RedirectResponse(
                $this->urlGenerator->generate('parts_export', [
                    'format' => $matches[1],
                    'level' => $level,
                ]),
                Response::HTTP_TEMPORARY_REDIRECT
            );
        }

        if ($action === 'bulk_info_provider_import') {
            $ids = implode(',', array_map(static fn (Part $part) => $part->getID(), $selected_parts));
            return new RedirectResponse(
                $this->urlGenerator->generate('bulk_info_provider_step1', [
                    'ids' => $ids,
                    '_redirect' => $redirect_url
                ])
            );
        }

        if ($action === 'bulk_info_provider_refresh') {
            //This creates a new job, so it must be a CSRF protected POST request: with this status code, the browser sends
            //the submitted form (with the IDs and the CSRF token) again to the new URL
            return new RedirectResponse(
                $this->urlGenerator->generate('bulk_info_provider_refresh'),
                Response::HTTP_TEMPORARY_REDIRECT
            );
        }

        if ($action === 'batch_edit_eda') {
            $ids = implode(',', array_map(static fn (Part $part) => $part->getID(), $selected_parts));
            return new RedirectResponse(
                $this->urlGenerator->generate('batch_eda_edit', [
                    'ids' => $ids,
                    '_redirect' => $redirect_url
                ])
            );
        }

        if ($action === 'generate_images') {
            $ids = implode(',', array_map(static fn (Part $part) => $part->getID(), $selected_parts));
            return new RedirectResponse(
                $this->urlGenerator->generate('tools_bulk_generate', [
                    'ids' => $ids,
                    '_redirect' => $redirect_url
                ])
            );
        }

        //The element, which should be assigned to the parts
        $target_class = match ($action) {
            'change_category' => Category::class,
            'change_footprint' => Footprint::class,
            'change_manufacturer' => Manufacturer::class,
            'change_unit' => MeasurementUnit::class,
            'change_location' => StorageLocation::class,
            default => null,
        };
        //Check the permission before looking the target up, so that it can not be found out which IDs exist without it
        $target_permission = match ($action) {
            'change_category' => '@categories.read',
            'change_footprint' => '@footprints.read',
            'change_manufacturer' => '@manufacturers.read',
            'change_unit' => '@measurement_units.read',
            'change_location' => '@storelocations.read',
            default => null,
        };
        if ($target_permission !== null) {
            $this->denyAccessUnlessGranted($target_permission);
        }
        $target = $target_class !== null && $target_id !== null ? $this->entityManager->find($target_class, $target_id) : null;
        //No target removes the current value (a category is always required), but a deleted element must not do that
        $target_missing = $target_class !== null && $target === null && ($target_id !== null || $action === 'change_category');

        //Iterate over the parts and apply the action to it:
        foreach ($selected_parts as $part) {
            if (!$part instanceof Part) {
                throw new InvalidArgumentException('$selected_parts must be an array of Part elements!');
            }

            //We modify parts, so you have to have the permission to modify it
            $this->denyAccessUnlessGranted('edit', $part);

            if ($target_missing) {
                $errors[] = [
                    'part' => $part,
                    'message' => t('parts.table.action_handler.error.target_not_found'),
                ];
                continue;
            }

            if ($target?->isNotSelectable()) {
                $errors[] = [
                    'part' => $part,
                    'message' => t('parts.table.action_handler.error.target_not_selectable', ['%target%' => $target->getFullPath()]),
                ];
                continue;
            }

            switch ($action) {
                case 'favorite':
                    $this->denyAccessUnlessGranted('change_favorite', $part);
                    $part->setFavorite(true);
                    break;
                case 'unfavorite':
                    $this->denyAccessUnlessGranted('change_favorite', $part);
                    $part->setFavorite(false);
                    break;
                case 'set_needs_review':
                    $this->denyAccessUnlessGranted('edit', $part);
                    $part->setNeedsReview(true);
                    break;
                case 'unset_needs_review':
                    $this->denyAccessUnlessGranted('edit', $part);
                    $part->setNeedsReview(false);
                    break;
                case 'delete':
                    $this->denyAccessUnlessGranted('delete', $part);
                    //A part with lots that still have active reservations for planned builds must not be deleted
                    if ($part->hasReservations()) {
                        $errors[] = [
                            'part' => $part,
                            'message' => t('part.delete.blocked_by_reservations'),
                        ];
                        break;
                    }
                    $this->entityManager->remove($part);
                    break;
                case 'change_category':
                    $this->denyAccessUnlessGranted('@categories.read');
                    $part->setCategory($target);
                    break;
                case 'change_footprint':
                    $this->denyAccessUnlessGranted('@footprints.read');
                    $part->setFootprint($target);
                    break;
                case 'change_manufacturer':
                    $this->denyAccessUnlessGranted('@manufacturers.read');
                    $part->setManufacturer($target);
                    break;
                case 'change_unit':
                    $this->denyAccessUnlessGranted('@measurement_units.read');
                    $part->setPartUnit($target);
                    break;
                case 'change_location':
                    $this->denyAccessUnlessGranted('@storelocations.read');
                    //Retrieve the first part lot and set the location for it
                    $part_lots = $part->getPartLots();
                    if ($part_lots->count() > 0) {
                        if ($part_lots->count() > 1) {
                            $errors[] = [
                                'part' => $part,
                                'message' => t('parts.table.action_handler.error.part_lots_multiple'),
                            ];
                            break;
                        }

                        $part_lot = $part_lots->first();
                        $part_lot->setStorageLocation($target);
                    } else { //Create a new part lot if there are none
                        $part_lot = new PartLot();
                        $part_lot->setPart($part);
                        $part_lot->setInstockUnknown(true); //We do not know how many parts are in stock, so we set it to true
                        $part_lot->setStorageLocation($target);
                        $this->entityManager->persist($part_lot);
                    }
                    break;
                case 'download_external_attachments':
                    $this->downloadExternalAttachments($part, $target_id, $errors);
                    break;

                default:
                    throw new InvalidArgumentException('The given action is unknown! ('.$action.')');
            }
        }

        return null;
    }

    /**
     * Downloads the files of all attachments of the given part, which only have an external URL, to the local storage.
     * The attachments keep their external URL, and stay public or private as they were.
     * @param int|null $attachmentTypeId Only download attachments of this attachment type, or all if null
     * @param list<array{part: Part, message: \Symfony\Contracts\Translation\TranslatableInterface}> $errors Failed downloads are added here
     */
    private function downloadExternalAttachments(Part $part, ?int $attachmentTypeId, array &$errors): void
    {
        if (!$this->attachmentsSettings->allowDownloads) {
            throw new AccessDeniedException('Download of attachments is not allowed!');
        }

        foreach ($part->getAttachments() as $attachment) {
            if (!$attachment->hasExternal() || $attachment->hasInternal()) {
                continue;
            }
            if ($attachmentTypeId !== null && $attachment->getAttachmentType()?->getID() !== $attachmentTypeId) {
                continue;
            }

            $this->denyAccessUnlessGranted('edit', $attachment);

            //Errors of a single download must not stop the others: The changes of the successful downloads are only
            //saved after the action is complete, otherwise their files would be left on disk without being referenced.
            try {
                $this->attachmentSubmitHandler->handleUpload($attachment, new AttachmentUpload(file: null, downloadUrl: true));
            } catch (AttachmentDownloadException|IOExceptionInterface $exception) {
                $errors[] = [
                    'part' => $part,
                    'message' => t('part_list.action.download_external_attachments.error', [
                        '%attachment%' => $attachment->getName(),
                        '%message%' => $exception->getMessage(),
                    ]),
                ];
            }
        }
    }

    /**
     * Throws an exception unless the attributes are granted against the current authentication token and optionally
     * supplied subject.
     *
     * @throws AccessDeniedException
     */
    private function denyAccessUnlessGranted(mixed $attributes, mixed $subject = null, string $message = 'Access Denied.'): void
    {
        if (!$this->security->isGranted($attributes, $subject)) {
            $exception = new AccessDeniedException($message);
            $exception->setAttributes($attributes);
            $exception->setSubject($subject);

            throw $exception;
        }
    }
}
