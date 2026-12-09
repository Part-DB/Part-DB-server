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

const ORDER_EVENT = 'order.customViewSave';

/**
 * Keeps the sort order of the form to save a custom view in sync with the current order of the parts table on the page:
 * it is preselected, and follows every change of the order of the table, until the user chooses an order in the form.
 */
export default class extends Controller {
    static targets = ['column', 'direction'];

    _userChose = false;

    /** The tables, whose order is watched */
    _watched = new Set();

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

        for (const api of this._watched) {
            api.off(ORDER_EVENT);
        }
        this._watched.clear();
    }

    /**
     * Called, when the user changes the order in the form: from then on the order of the table is not applied anymore.
     * Changes of the form done by this controller do not trigger this, as they do not dispatch a change event.
     */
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

        //A table can be reported more than once (it can be loaded before and after the controller connected)
        api.off(ORDER_EVENT);
        api.on(ORDER_EVENT, () => this._applyOrder(api));
        this._watched.add(api);

        this._applyOrder(api);
    }

    _applyOrder(api) {
        if (this._userChose) {
            return;
        }

        const order = api.order();
        if (!order.length || !order[0][1]) {
            this._select('', 'asc');
            return;
        }

        const [index, direction] = order[0];
        //The data source of the columns of the parts table is their name
        const column = api.column(index).dataSrc();
        const option = Array.from(this.columnTarget.options).find((option) => option.value === column);
        if (option) {
            this._select(column, direction);
        } else {
            //The table is sorted by a column, which can not be saved: do not show an outdated order
            this._select('', 'asc');
        }
    }

    _select(column, direction) {
        //The column select is replaced by a TomSelect (elements--select controller), which does not notice a change
        //of the value of the original select element
        const tomSelect = this.columnTarget.tomselect;
        if (tomSelect) {
            tomSelect.setValue(column, true);
        } else {
            this.columnTarget.value = column;
        }

        this.directionTarget.value = direction;
    }
}
