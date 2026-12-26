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

namespace App\Message;

use App\Entity\LabelSystem\LabelSupportedElement;
use RemoteMessenger\Attribute\AsRemoteMessage;

/**
 * Asks a print agent to print labels. It contains no PDF: the agent fetches it via POST /api/labels/generate, which
 * takes the same profile, element type and IDs.
 */
#[AsRemoteMessage(self::TYPE)]
final readonly class PrintLabels
{
    /** The name of this message for the agents. An agent that handles it lists it in its capabilities. */
    public const TYPE = 'print_labels';

    /**
     * @param int $profileId The ID of the label profile to print with
     * @param LabelSupportedElement $elementType The type of the elements to print labels for
     * @param string $elementIds The IDs of the elements as range, e.g. "1,2,5-10"
     * @param int $sentBy The ID of the user who prints the labels, as others can print on a shared agent too
     * @param string|null $printer The ID of one of the agent's printers, or null to let the agent choose
     */
    public function __construct(
        public int $profileId,
        public LabelSupportedElement $elementType,
        public string $elementIds,
        public int $sentBy,
        public ?string $printer = null,
    ) {
    }
}
