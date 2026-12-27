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
 * Attached to the built-in label sheet select. Copies the geometry of the selected sheet into the label options
 * fields right away, and dispatches input/change events, so the label editor's preview (see PartDBLabelPreview.js)
 * shows the real size before the form is submitted. The sheet data comes from data-label-sheets (see
 * LabelOptionsType). The custom (empty) choice keeps the current values.
 */
export default class extends Controller {
    apply() {
        const sheets = JSON.parse(this.element.dataset.labelSheets || '{}');
        const values = sheets[this.element.value];
        const form = this.element.form;
        if (!values || !form) {
            return;
        }

        for (const [name, value] of Object.entries(values)) {
            const field = form.querySelector(`[name$="[${name}]"]`);
            if (!field) {
                continue;
            }
            field.value = value;
            field.dispatchEvent(new Event('input', {bubbles: true}));
            field.dispatchEvent(new Event('change', {bubbles: true}));
        }
    }
}
