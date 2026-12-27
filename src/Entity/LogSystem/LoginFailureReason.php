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

/**
 * The reason why a login was rejected.
 */
enum LoginFailureReason: string
{
    /** The user does not exist, or the password is wrong */
    case PASSWORD = 'password';
    case TWO_FACTOR = 'two_factor';
    case SECURITY_KEY = 'security_key';
    case SSO = 'sso';
    case API_TOKEN = 'api_token';
    /** The credentials were correct, but the user is not allowed to log in (e.g. disabled) */
    case ACCOUNT = 'account';
    /** There were too many failed logins before, so the credentials were not checked */
    case THROTTLED = 'throttled';

    public function getTranslationKey(): string
    {
        return 'log.login_failed.reason.'.$this->value;
    }
}
