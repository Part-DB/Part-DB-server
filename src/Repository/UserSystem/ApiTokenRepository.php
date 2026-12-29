<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\Repository\UserSystem;

use App\Entity\UserSystem\ApiToken;
use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<ApiToken>
 */
class ApiTokenRepository extends EntityRepository
{
    /**
     * Finds the API token entity belonging to the given plain text token.
     */
    public function findByPlainToken(#[\SensitiveParameter] string $plain_token): ?ApiToken
    {
        return $this->findOneBy(['token_hash' => ApiToken::hashToken($plain_token)]);
    }
}
