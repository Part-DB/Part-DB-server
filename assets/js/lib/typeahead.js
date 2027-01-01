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

/**
 * Encodes a search text to be used as last part of the path of a typeahead URL.
 *
 * Slashes stay unencoded, as webservers like Apache reject encoded ones in the path. But the browser removes path
 * segments like ".." before it sends the request, so the request would not search for the text anymore. The encoded
 * slashes are kept for such texts.
 *
 * @param {string} query
 * @returns {string}
 */
export function encodeQueryForPath(query) {
    const encoded = encodeURIComponent(query);
    if (query.split('/').some((segment) => segment === '.' || segment === '..')) {
        return encoded;
    }

    return encoded.replaceAll('%2F', '/');
}
