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

import {Controller} from "@hotwired/stimulus";


/**
 * Used to disable the extensive and wildcard search options, when Regex search is enabled.
 */
export default class extends Controller
{
    static targets = ["regex", "extensive", "wildcard"]

    connect() {

        this.regexTarget.addEventListener('change', () => {
            this.updateOthers()
        });

        //The regex option can be already enabled (e.g. restored from the local storage)
        this.updateOthers();
    }

    updateOthers() {
        let value = this.regexTarget.checked;
        let ext = this.extensiveTarget;
        let wild = this.wildcardTarget;
        if (value === null) {
            return;
        }

        if (value) {
            ext.disabled = 'disabled'
            wild.disabled = 'disabled'
        }
        else {
            ext.removeAttribute('disabled')
            wild.removeAttribute('disabled')
        }
    }
}
