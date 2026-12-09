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

namespace App\Mcp\DTO;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Input for the add_part_attachment MCP tool. Exactly one of url or data must be given.
 */
readonly class AddPartAttachmentInput
{
    public function __construct(
        #[Assert\NotNull]
        #[Assert\Positive]
        public int $partId,
        /** @var int The ID of the attachment type (see list_attachment_types) */
        #[Assert\NotNull]
        #[Assert\Positive]
        public int $attachmentTypeId,
        /** @var string|null The URL of the file. Mutually exclusive with data. */
        public ?string $url = null,
        /** @var string|null The base64-encoded file content. Mutually exclusive with url, requires filename. */
        public ?string $data = null,
        /** @var string|null The filename (incl. extension) of the file given in data */
        public ?string $filename = null,
        /** @var string|null The display name of the attachment. If omitted, it is derived from the URL or filename. */
        #[Assert\Length(max: 255)]
        public ?string $name = null,
        /** @var bool If true, Part-DB downloads the file from url and stores a local copy. Ignored for data. */
        public bool $download = false,
        /** @var bool If true, the file is stored in the private attachment storage (only for downloaded/uploaded files) */
        public bool $private = false,
        /** @var bool If true, the attachment becomes the part's main picture even if the part already has one */
        public bool $setAsMainPicture = false,
        /** @var string|null Optional message for the audit log */
        public ?string $logComment = null,
    ) {
    }

    #[Assert\Callback]
    public function validateSource(ExecutionContextInterface $context): void
    {
        $hasUrl = $this->url !== null && $this->url !== '';
        $hasData = $this->data !== null && $this->data !== '';

        if ($hasUrl === $hasData) {
            $context->buildViolation('Exactly one of "url" or "data" must be given.')
                ->atPath('url')
                ->addViolation();
        }

        if ($hasData && ($this->filename === null || $this->filename === '')) {
            $context->buildViolation('"filename" is required when "data" is given.')
                ->atPath('filename')
                ->addViolation();
        }
    }
}
