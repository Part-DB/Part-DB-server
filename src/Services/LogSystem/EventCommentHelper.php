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

namespace App\Services\LogSystem;

use Symfony\Contracts\Service\ResetInterface;

/**
 * @see \App\Tests\Services\LogSystem\EventCommentHelperTest
 */
class EventCommentHelper implements ResetInterface
{
    protected const MAX_MESSAGE_LENGTH = 255;

    protected ?string $message = null;

    public function __construct()
    {
    }

    /**
     * Set the message that will be saved for all ElementEdited/Created/Deleted messages until the end of the request (or
     * until it is changed), even if the changes are saved in multiple steps.
     * Set to null if no message should be shown.
     */
    public function setMessage(?string $message): void
    {
        //Restrict the length of the string
        $this->message = $message ? mb_strimwidth($message, 0, self::MAX_MESSAGE_LENGTH, '...') : null;
    }

    /**
     * Returns the currently set message, or null if no message is set yet.
     */
    public function getMessage(): ?string
    {
        return $this->message;
    }

    /**
     * Clear the currently set message.
     */
    public function clearMessage(): void
    {
        $this->message = null;
    }

    /**
     * Check if a message is currently set.
     */
    public function isMessageSet(): bool
    {
        return is_string($this->message);
    }

    /**
     * Called automatically between two requests, so that the message is not used for the changes of the next request.
     */
    public function reset(): void
    {
        $this->message = null;
    }
}
