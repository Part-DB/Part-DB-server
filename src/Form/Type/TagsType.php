<?php

declare(strict_types=1);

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

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A text field that is rendered as tag input by the tagsinput Stimulus controller, which suggests the existing tags.
 * The value is a comma separated string of tag names.
 */
class TagsType extends AbstractType
{
    public function __construct(private readonly UrlGeneratorInterface $urlGenerator)
    {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'required' => false,
            'empty_data' => '',
            'attr' => [],
            //Show the tags which are not selectable as disabled in the suggestions
            'disable_unselectable' => false,
        ]);
        $resolver->setAllowedTypes('disable_unselectable', 'bool');

        //Merge the attributes given by the user with the ones needed for the tag input
        $resolver->setNormalizer('attr', fn (Options $options, array $attr): array => $attr + [
            'class' => 'tagsinput',
            'data-controller' => 'elements--tagsinput',
            'data-autocomplete' => $this->urlGenerator->generate('typeahead_tags', ['query' => '__QUERY__']),
            'data-preload' => $this->urlGenerator->generate('typeahead_tags_all'),
        ] + ($options['disable_unselectable'] ? ['data-disable-unselectable' => 'true'] : []));
    }

    public function getParent(): string
    {
        return TextType::class;
    }
}
