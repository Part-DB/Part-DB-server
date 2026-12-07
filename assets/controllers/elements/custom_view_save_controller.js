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
import DataTable from 'datatables.net';

/**
 * Preselects the sort order of the form to save a custom view with the current order of the parts table on the page,
 * until the user chooses one in the form.
 */
export default class extends Controller {
    static targets = ['column', 'direction'];

    _userChose = false;

    connect() {
        this._onTableLoaded = this._onTableLoaded.bind(this);
        document.addEventListener('dt:loaded', this._onTableLoaded);

        //The table may have been loaded already
        for (const table of DataTable.tables()) {
            this._watchTable(table);
        }
    }

    disconnect() {
        document.removeEventListener('dt:loaded', this._onTableLoaded);
    }

    userChose() {
        this._userChose = true;
    }

    _onTableLoaded(event) {
        const table = event.target.querySelector('table');
        if (table && DataTable.isDataTable(table)) {
            this._watchTable(table);
        }
    }

    _watchTable(table) {
        const api = new DataTable.Api(table);
        this._applyOrder(api);
        api.on('order', () => this._applyOrder(api));
    }

    _applyOrder(api) {
        if (this._userChose) {
            return;
        }

        const order = api.order();
        if (!order.length || !order[0][1]) {
            return;
        }

        const [index, direction] = order[0];
        //The data source of the columns of the parts table is their name
        const column = api.column(index).dataSrc();
        const option = Array.from(this.columnTarget.options).find((option) => option.value === column);
        if (option) {
            this.columnTarget.value = column;
            this.directionTarget.value = direction;
        }
    }
}
