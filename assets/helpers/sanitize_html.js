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


import DOMPurify from 'dompurify';

const CONFIG = {
    //Data attributes must not survive, as user content could use them to start any of our Stimulus controllers (or Turbo/Bootstrap features)
    ALLOW_DATA_ATTR: false,
    //User content must not be able to submit requests in the name of the viewer or restyle the page.
    //Input elements are kept, as they are needed for the checkboxes of markdown task lists.
    FORBID_TAGS: ['form', 'button', 'select', 'textarea', 'style'],
};

/**
 * Sanitizes HTML originating from user content (e.g. rendered markdown), so that it can be safely inserted into the page.
 * @param {string} html
 * @param {string[]} forbidTags Additional tags which should be removed
 * @returns {string}
 */
export function sanitizeUserHtml(html, forbidTags = []) {
    return DOMPurify.sanitize(html, {...CONFIG, FORBID_TAGS: [...CONFIG.FORBID_TAGS, ...forbidTags]});
}
