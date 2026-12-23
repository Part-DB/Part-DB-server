<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Form;

use App\Entity\LabelSystem\BarcodeType;
use App\Entity\LabelSystem\LabelProcessMode;
use App\Entity\LabelSystem\LabelSupportedElement;
use App\Services\LabelSystem\LabelSheetProvider;
use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\LabelSystem\LabelOptions;
use App\Form\Type\RichTextEditorType;
use App\Services\LabelSystem\LabelHTMLGenerator;
use App\Form\Type\TwigCodeEditorType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class LabelOptionsType extends AbstractType
{
    public function __construct(private readonly Security $security, private readonly LabelSheetProvider $sheetProvider)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('sheet', ChoiceType::class, [
            'label' => 'label_options.sheet.label',
            'help' => 'label_options.sheet.help_select',
            'required' => false,
            'placeholder' => 'label_options.sheet.custom',
            'empty_data' => '',
            'choices' => $this->sheetProvider->getChoices(),
            'choice_translation_domain' => false,
            'attr' => [
                'data-controller' => 'elements--select pages--label-sheet',
                'data-action' => 'change->pages--label-sheet#apply',
                //The geometry of every sheet, so the label editor can show the new size without a submit
                'data-label-sheets' => json_encode($this->getAllSheetFieldValues(), JSON_THROW_ON_ERROR),
            ],
        ]);

        //A selected built-in sheet overwrites the label size and geometry fields with its values,
        //so they show what is used and serve as starting point when switching to custom.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
            $data = $event->getData();
            $values = is_array($data) ? $this->getSheetFieldValues((string) ($data['sheet'] ?? '')) : null;
            if ($values === null) {
                return;
            }
            $event->setData(array_merge($data, $values));
        });

        $builder->add('width', NumberType::class, [
            'label' => 'label_options.page_size.label',
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.width.placeholder',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('height', NumberType::class, [
            'label' => false,
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.height.placeholder',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('grid_columns', NumberType::class, [
            'label' => 'label_options.page_nup.grid',
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.page_nup.columns',
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $builder->add('grid_rows', NumberType::class, [
            'label' => false,
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.page_nup.rows',
                'min' => 1,
                'step' => 1,
            ],
        ]);

        $builder->add('page_width', NumberType::class, [
            'label' => 'label_options.sheet.page_size',
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.width.placeholder',
                'title' => 'label_options.width.placeholder',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('page_height', NumberType::class, [
            'label' => false,
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.height.placeholder',
                'title' => 'label_options.height.placeholder',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('margin_top', NumberType::class, [
            'label' => 'label_options.sheet.margins',
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.sheet.margin_top',
                'title' => 'label_options.sheet.margin_top',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('margin_left', NumberType::class, [
            'label' => false,
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.sheet.margin_left',
                'title' => 'label_options.sheet.margin_left',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('horizontal_pitch', NumberType::class, [
            'label' => 'label_options.sheet.pitch',
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.sheet.horizontal_pitch',
                'title' => 'label_options.sheet.horizontal_pitch',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('vertical_pitch', NumberType::class, [
            'label' => false,
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.sheet.vertical_pitch',
                'title' => 'label_options.sheet.vertical_pitch',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        $builder->add('skip_count', NumberType::class, [
            'label' => 'label_options.page_nup.skip_label',
            'html5' => true,
            'attr' => [
                'placeholder' => 'label_options.page_nup.skip_placeholder',
                'min' => 0,
                'step' => 1,
            ],
        ]);

        $builder->add('supported_element', EnumType::class, [
            'label' => 'label_options.supported_elements.label',
            'class' => LabelSupportedElement::class,
            'choice_label' => fn(LabelSupportedElement $choice) => match($choice) {
                LabelSupportedElement::PART => 'part.label',
                LabelSupportedElement::PART_LOT => 'part_lot.label',
                LabelSupportedElement::STORELOCATION => 'storelocation.label',
            },
        ]);

        $builder->add('barcode_type', EnumType::class, [
            'label' => 'label_options.barcode_type.label',
            'empty_data' => 'none',
            'class' => BarcodeType::class,
            'choice_label' => fn(BarcodeType $choice) => match($choice) {
                BarcodeType::NONE => 'label_options.barcode_type.none',
                BarcodeType::QR => 'label_options.barcode_type.qr',
                BarcodeType::CODE128 => 'label_options.barcode_type.code128',
                BarcodeType::CODE39 => 'label_options.barcode_type.code39',
                BarcodeType::CODE93 => 'label_options.barcode_type.code93',
                BarcodeType::DATAMATRIX => 'label_options.barcode_type.datamatrix',
            },
            'group_by' => static function (BarcodeType $choice, $key, $value): ?string {
                if ($choice->is2D()) {
                    return 'label_options.barcode_type.2D';
                }
                if ($choice->is1D()) {
                    return 'label_options.barcode_type.1D';
                }

                return null;
            },
        ]);

        $builder->add('barcode_size', NumberType::class, [
            'label' => 'label_options.barcode_size.label',
            'help' => 'label_options.barcode_size.help',
            'html5' => true,
            'required' => false,
            'attr' => [
                'placeholder' => 'label_options.barcode_size.placeholder',
                'min' => 0,
                'step' => 'any',
            ],
        ]);

        //The "lines" field is added via an event listener instead of directly, because which form type (and
        //therefore which editor) it should use depends on the entity's current process_mode: The CKEditor
        //WYSIWYG editor treats its content as HTML and therefore escapes characters like <, > and & (e.g. in
        //"filter(v => v.id > 1)"), which corrupts Twig expressions. So we only use it in HTML/placeholder mode,
        //and use TwigCodeEditorType (with Twig syntax highlighting) in Twig mode instead. The
        //label_lines_mode Stimulus controller (data-action/data-controller below) takes care of swapping the
        //editor on the fly, when the user switches the mode without reloading the page.
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $data = $event->getData();
            $processMode = $data instanceof LabelOptions ? $data->getProcessMode() : LabelProcessMode::PLACEHOLDER;

            $fieldOptions = [
                'label' => 'label_profile.lines.label',
                'empty_data' => '',
                'attr' => [
                    'rows' => 4,
                    'data-controller' => 'pages--label-lines-mode',
                    'data-action' => 'label-lines-mode:change@document->pages--label-lines-mode#toggle',
                ],
            ];

            //Used by the label editor, to show the content and the barcode in the same size and position as on the label.
            //Set in both modes, as the editor can be switched to HTML mode without reloading the page.
            $fieldOptions['attr']['data-label-editor-parameters'] = json_encode(LabelHTMLGenerator::getLabelEditorParameters(), JSON_THROW_ON_ERROR);

            if ($processMode === LabelProcessMode::TWIG) {
                $formType = TwigCodeEditorType::class;
            } else {
                $formType = RichTextEditorType::class;
                $fieldOptions['mode'] = 'html-label';
                $fieldOptions['attr']['data-ck-class'] = 'ck-html-label';
            }

            $event->getForm()->add('lines', $formType, $fieldOptions);
        });

        $builder->add('additional_css', TextareaType::class, [
            'label' => 'label_options.additional_css.label',
            'empty_data' => '',
            'attr' => [
                'rows' => 4,
            ],
            'required' => false,
        ]);

        $builder->add('process_mode', EnumType::class, [
            'label' => 'label_options.lines_mode.label',
            'class' => LabelProcessMode::class,
            'choice_label' => fn(LabelProcessMode $choice) => match($choice) {
                LabelProcessMode::PLACEHOLDER => 'label_options.lines_mode.html',
                LabelProcessMode::TWIG => 'label.options.lines_mode.twig',
            },
            'help' => 'label_options.lines_mode.help',
            'help_html' => true,
            'expanded' => true,
            'attr' => [
                'class' => 'pt-2',
                'data-controller' => 'pages--label-lines-mode',
                'data-action' => 'change->pages--label-lines-mode#notify',
            ],
            'label_attr' => [
                'class' => 'radio-custom radio-inline',
            ],
            'disabled' => !$this->security->isGranted('@labels.use_twig'),
        ]);
    }
    
    /**
     * The option values a built-in sheet sets, or null if the key is not a known sheet (e.g. a custom geometry).
     * @return array<string, float|int>|null
     */
    private function getSheetFieldValues(string $key): ?array
    {
        $sheet = $this->sheetProvider->getSheet($key);
        if ($sheet === null) {
            return null;
        }

        $grid = $sheet['grid'];

        return [
            'width' => $sheet['label'][0],
            'height' => $sheet['label'][1],
            'page_width' => $sheet['page'][0],
            'page_height' => $sheet['page'][1],
            'grid_columns' => $grid['columns'],
            'grid_rows' => $grid['rows'],
            'margin_top' => $grid['top'],
            'margin_left' => $grid['left'],
            'horizontal_pitch' => $grid['pitch_x'],
            'vertical_pitch' => $grid['pitch_y'],
        ];
    }

    /**
     * The option values of all built-in sheets, keyed by the sheet key.
     * @return array<string, array<string, float|int>>
     */
    private function getAllSheetFieldValues(): array
    {
        $values = [];
        foreach (array_keys($this->sheetProvider->getSheets()) as $key) {
            $values[$key] = $this->getSheetFieldValues((string) $key);
        }

        return $values;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', LabelOptions::class);
    }
}
