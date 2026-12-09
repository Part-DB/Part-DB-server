<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a stock operation is not possible (anymore) with the current stock: e.g. not enough stock is available
 * (not reserved for planned builds) to withdraw the requested amount, a planned build can not be covered by the stock,
 * or a part lot was changed or deleted by a concurrent request. Nothing was changed when this is thrown.
 * As it is an HTTP exception, it results in a "409 Conflict" response with the message (and an error result for MCP
 * tools) if it is not handled, instead of a server error.
 */
class StockConflictException extends ConflictHttpException
{
}
