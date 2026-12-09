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

namespace App\DataTables\Column;

use App\Services\Formatters\MarkdownParser;
use Omines\DataTablesBundle\Column\AbstractColumn;
use Symfony\Component\OptionsResolver\OptionsResolver;

class MarkdownColumn extends AbstractColumn
{
    /**
     * Default maximum number of characters of the raw markdown that are parsed and rendered per cell.
     */
    public const DEFAULT_MAX_LENGTH = 512;

    public function __construct(protected MarkdownParser $markdown)
    {
    }

    /**
     * The normalize function is responsible for converting parsed and processed data to a datatables-appropriate type.
     *
     * @param mixed $value The single value of the column
     * @return string
     */
    public function normalize(mixed $value): string
    {
        $value = (string) $value;

        $maxLength = $this->options['maxLength'];
        if ($maxLength !== null && mb_strlen($value) > $maxLength) {
            $value = rtrim(mb_substr($value, 0, $maxLength)) . '…';
        }

        return $this->markdown->markForRendering($value, true);
    }

    protected function configureOptions(OptionsResolver $resolver): static
    {
        parent::configureOptions($resolver);

        //Longer texts are truncated, to avoid overwhelming the server and browser with huge table cells. Null disables the limit.
        $resolver
            ->setDefault('maxLength', self::DEFAULT_MAX_LENGTH)
            ->setAllowedTypes('maxLength', ['int', 'null'])
            ->setAllowedValues('maxLength', static fn (?int $value) => $value === null || $value > 0)
        ;

        return $this;
    }
}
