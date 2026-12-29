<?php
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

declare(strict_types=1);

namespace App\Form;

use App\Form\Type\AttachmentTypeType;
use App\Settings\SystemSettings\AttachmentsSettings;
use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\Attachments\Attachment;
use App\Services\Attachments\AttachmentManager;
use App\Services\Attachments\AttachmentSubmitHandler;
use App\Validator\Constraints\UrlOrBuiltin;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Url;
use Symfony\Contracts\Translation\TranslatorInterface;

class AttachmentFormType extends AbstractType
{
    public function __construct(
        protected AttachmentManager $attachment_helper,
        protected UrlGeneratorInterface $urlGenerator,
        protected Security $security,
        protected AttachmentSubmitHandler $submitHandler,
        protected TranslatorInterface $translator,
        protected AttachmentsSettings $settings,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'attachment.edit.name',
                'required' => false,
                'empty_data' => '',
            ])
            ->add('attachment_type', AttachmentTypeType::class, [
                'label' => 'attachment.edit.attachment_type',
                'disable_not_selectable' => true,
                'attachment_filter_class' => $options['data_class'] ?? null,
                'allow_add' => $this->security->isGranted('@attachment_types.create'),
            ]);

        $builder->add('showInTable', CheckboxType::class, [
            'required' => false,
            'label' => 'attachment.edit.show_in_table',
        ]);

        $builder->add('secureFile', CheckboxType::class, [
            'required' => false,
            'label' => 'attachment.edit.secure_file',
            'mapped' => false,
            'disabled' => !$this->security->isGranted('@attachments.show_private'),
            'help' => 'attachment.edit.secure_file.help',
        ]);

        $builder->add('url', TextType::class, [
            'label' => 'attachment.edit.url',
            'required' => false,
            'attr' => [
                'data-controller' => 'elements--attachment-autocomplete',
                'data-autocomplete' => $this->urlGenerator->generate('typeahead_builtInRessources',
                    ['query' => '__QUERY__']),
                //Disable browser autocomplete
                'autocomplete' => 'off',
            ],
            'help' => 'attachment.edit.url.help',
            'constraints' => [
                $options['allow_builtins'] ? new UrlOrBuiltin() : new Url(),
            ],
        ]);

        $builder->add('downloadURL', CheckboxType::class, [
            'required' => false,
            'label' => 'attachment.edit.download_url',
            'mapped' => false,
            'disabled' => !$this->settings->allowDownloads,
        ]);

        $builder->add('file', FileType::class, [
            'label' => 'attachment.edit.file',
            'mapped' => false,
            'required' => false,
            'attr' => [
                /*'class' => 'file',
                'data-show-preview' => 'false',
                'data-show-upload' => 'false',*/
            ],
            'constraints' => [
                //new AllowedFileExtension(),
                new File(maxSize: $options['max_file_size']),
            ],
        ]);


        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $attachment = $form->getData();

            $file_form = $form->get('file');
            $file = $file_form->getData();

            if (!$attachment instanceof Attachment) {
                return;
            }

            if (!$file instanceof UploadedFile) {
                //When no file was uploaded, but a URL was entered, try to determine the attachment name from the URL
                if ((trim($attachment->getName()) === '') && ($attachment->getURL() !== null && $attachment->getURL() !== '')) {
                    $name = AttachmentSubmitHandler::getFilenameFromURL($attachment->getURL());
                    //Not every URL has a path with a filename (e.g. https://example.com)
                    $attachment->setName($name !== '' ? $name : (string) $attachment->getHost());
                }

                return;
            }

            //Ensure that the file extension is allowed for the selected attachment type
            if ($attachment->getAttachmentType()
                && !$this->submitHandler->isValidFileExtension($attachment->getAttachmentType(), $file)) {
                $event->getForm()->get('file')->addError(
                    new FormError($this->translator->trans('validator.file_ext_not_allowed'))
                );
            }

            //If the name is empty, use the original file name as attachment name
            if ($attachment->getName() === '') {
                $attachment->setName($file->getClientOriginalName());
            }
        }, 100000);

        //Check the secure file checkbox, if file is in securefile location
        $builder->get('secureFile')->addEventListener(
            FormEvents::PRE_SET_DATA,
            static function (FormEvent $event): void {
                $attachment = $event->getForm()->getParent()->getData();
                if ($attachment instanceof Attachment) {
                    $event->setData($attachment->isSecure());
                }
            }
        );

        //If the attachment should be downloaded by default (and is download allowed at all), register a listener,
        // which sets the downloadURL checkbox to true for new attachments
        if ($this->settings->downloadByDefault && $this->settings->allowDownloads) {
            $non_downloadable_urls = $options['non_downloadable_urls'];

            $builder->addEventListener(FormEvents::POST_SET_DATA, function (FormEvent $event) use ($non_downloadable_urls): void {
                $form = $event->getForm();
                $attachment = $form->getData();

                if (!$attachment instanceof Attachment && $attachment !== null) {
                    return;
                }

                //If the attachment was not created yet and is actually downloadable, set the downloadURL checkbox to true
                if (($attachment === null || $attachment->getId() === null)
                    && ($attachment === null
                        || !in_array($attachment->getExternalPath(), $non_downloadable_urls, true))) {
                    $checkbox = $form->get('downloadURL');
                    //Ensure that the checkbox is not disabled
                    if ($checkbox->isDisabled()) {
                        return;
                    }
                    //Set the checkbox
                    $checkbox->setData(true);
                }
            });
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Attachment::class,
            'max_file_size' => $this->settings->maxFileSize,
            'allow_builtins' => true,
            //The external URLs which a local copy can never be downloaded from (e.g. tracking redirects of an info
            //provider, which reject non-browser requests). Attachments with such an URL are not pre-selected for
            //download, so the user is not shown a download error on every save. See FileDTO::$downloadable.
            'non_downloadable_urls' => [],
            //The url field writes to external_path (via setURL()), so show the violations of that property on the url field
            'error_mapping' => [
                'external_path' => 'url',
            ],
        ]);

        $resolver->setAllowedTypes('non_downloadable_urls', 'string[]');
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['max_upload_size'] = $this->submitHandler->getMaximumEffectiveUploadSize();
    }

    public function getBlockPrefix(): string
    {
        return 'attachment';
    }
}
