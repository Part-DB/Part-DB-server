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

namespace App\Entity\LogSystem;

use App\Helpers\IPAnonymizer;
use Doctrine\ORM\Mapping as ORM;

/**
 * This log entry is created when somebody tried to log in, but was rejected. The target is the user whose account was
 * used, if it exists. Unknown usernames are not saved, as people sometimes enter their password there by mistake.
 */
#[ORM\Entity]
class LoginFailedLogEntry extends AbstractLogEntry
{
    protected string $typeString = 'login_failed';

    public function __construct(string $ip_address, LoginFailureReason $reason, bool $anonymize = true)
    {
        parent::__construct();
        $this->level = LogLevel::WARNING;

        $this->extra['i'] = $anonymize ? IPAnonymizer::anonymize($ip_address) : $ip_address;
        $this->extra['r'] = $reason->value;
    }

    /**
     * Return the (anonymized) IP address the login was tried from.
     */
    public function getIPAddress(): string
    {
        return $this->extra['i'];
    }

    public function getReason(): LoginFailureReason
    {
        return LoginFailureReason::from($this->extra['r']);
    }

    /**
     * Whether further failed logins are not logged for some time, because there were too many of them.
     */
    public function isLimitReached(): bool
    {
        return $this->extra['l'] ?? false;
    }

    public function setLimitReached(): self
    {
        $this->extra['l'] = true;

        return $this;
    }
}
