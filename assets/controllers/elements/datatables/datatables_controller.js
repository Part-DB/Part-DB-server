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

import {Controller} from "@hotwired/stimulus";

//Styles
import 'datatables.net-bs5/css/dataTables.bootstrap5.css'
import 'datatables.net-buttons-bs5/css/buttons.bootstrap5.css'
import 'datatables.net-fixedheader-bs5/css/fixedHeader.bootstrap5.css'
import 'datatables.net-responsive-bs5/css/responsive.bootstrap5.css';

//Do not include the colReorder styles, as they are not needed as the border styles are weird, when changing sorting of a column
//import 'datatables.net-colreorder-bs5/css/colReorder.bootstrap5.css';

//Use our own styles for the select extension which fit the bootstrap theme better
//import 'datatables.net-select-bs5/css/select.bootstrap5.css';
import '../../../css/components/datatables_select_bs5.css';

//JS
import 'datatables.net-bs5';
import 'datatables.net-buttons-bs5';
import 'datatables.net-buttons/js/buttons.colVis.js';
import 'datatables.net-fixedheader-bs5';
import 'datatables.net-colreorder-bs5';
import 'datatables.net-responsive-bs5';
import 'datatables.net-select-bs5';

import {initDataTables} from '../../../js/lib/datatables';


const EVENT_DT_LOADED = 'dt:loaded';

export default class extends Controller {

    static targets = ['dt'];

    static values = {
        stateSaveTag: String
    };

    /** The datatable instance associated with this controller instance */
    _dt = null;

    /** Identifies the current connection of the controller. Null if it is disconnected */
    _connection = null;

    getStateSaveKey() {
        let key = 'dt_state_'

        if(this.stateSaveTagValue) { //If a tag is provided, use it to store the state
            key += this.stateSaveTagValue;
        } else { //Otherwise generate one from the current url
            key += window.location.pathname;
        }

        return key;
    }

    /**
     * Returns true, if the table requests a certain ordering: either by its URL (e.g. the one chosen in the quick search)
     * or by a fixed order of the page (e.g. the sort order of a custom view).
     * This ordering takes precedence over the saved one and must not replace it.
     * @returns {boolean}
     */
    hasRequestedOrder() {
        if (this.element.dataset.dtFixedOrder === 'true') {
            return true;
        }

        const url = this.element.dataset.dtUrl ?? '';
        const query = url.includes('?') ? url.substring(url.indexOf('?') + 1) : '';

        return new URLSearchParams(query).has('sort');
    }

    stateSaveCallback(settings, data) {
        if (this.hasRequestedOrder()) {
            //Keep the ordering the user has chosen for the tables, instead of saving the one requested by the URL
            const saved_order = this._loadSavedState()?.order;
            if (saved_order) {
                data.order = saved_order;
            } else {
                delete data.order;
            }
        }

        localStorage.setItem( this.getStateSaveKey(), JSON.stringify(data) );
    }

    _loadSavedState() {
        const json = localStorage.getItem(this.getStateSaveKey());
        if(json === null || json === undefined) {
            return null;
        }

        return JSON.parse(json);
    }

    stateLoadCallback() {
        const data = this._loadSavedState();

        if (data) {
            //Do not save the start value (current page), as we want to always start at the first page on a page reload
            delete data.start;

            //The ordering requested by the URL takes precedence over the saved one
            if (this.hasRequestedOrder()) {
                delete data.order;
            }
        }

        return data;
    }

    connect() {
        const settings = JSON.parse(this.element.dataset.dtSettings);
        if(!settings) {
            throw new Error("No settings provided for datatable!");
        }

        //Add url info, as the one available in the history is not enough, as Turbo may have not changed it yet
        settings.url = this.element.dataset.dtUrl;

        //Add initial_order info to the settings, so that the order on the initial page load is the one saved in the state
        const saved_state = this.stateLoadCallback();
        if (saved_state !== null && !this.hasRequestedOrder()) {
            //The state has no order, if it was only saved on a page with an ordering requested by the URL
            const raw_order = saved_state.order ?? [];

            settings.initial_order = raw_order.map((order) => {
                //Skip if direction is empty, as this is the default, otherwise datatables server is confused when the order is sent in the request, but the initial order is set to an empty direction
                if (order[1] === '') {
                    return null;
                }

                //The saved order index is visual (post-reorder). If colReorder state
                //exists, map it back to the original column index so the server sorts
                //the correct column. colReorder[visualIndex] == originalIndex.
                let columnIndex = order[0];
                if (saved_state.colReorder) {
                    columnIndex = saved_state.colReorder[columnIndex];
                }

                return {
                    column: columnIndex,
                    dir: order[1]
                }
            });

            //Remove null values from the initial_order array
            settings.initial_order = settings.initial_order.filter(order => order !== null);
        }

        //Add initial_length info to the settings, so that the page length of the initial load matches the one saved in the state.
        //Otherwise the server returns the default page length, while datatables shows the saved length in the UI.
        if (saved_state !== null && Number.isInteger(saved_state.length)) {
            settings.initial_length = saved_state.length;
        }

        let options = {
            colReorder: true,
            responsive: true,
            fixedHeader: {
                header: window.innerWidth >= 768, //Only enable fixedHeaders on devices with big screen. Fixes scrolling issues on smartphones.
                headerOffset: document.getElementById('navbar')?.offsetHeight
            },
            buttons: [{
                "extend": 'colvis',
                'className': 'mr-2 btn-outline-secondary',
                'columns': ':not(.no-colvis)',
                "text": "<i class='fa fa-cog'></i>"
            }],


            rowCallback: this._rowCallback.bind(this),
            stateSave: true,
            stateDuration: 0, //Keep the state forever, by default datatables ignores states older than 2 hours
            stateSaveCallback: this.stateSaveCallback.bind(this),
            stateLoadCallback: this.stateLoadCallback.bind(this),
        };

        if(this.isSelectable()) {
            options.select = {
                style:    'multi+shift',
                selector: 'td.dt-select',
            };
        }

        //The controller can be disconnected (and even connected again), before the table is loaded
        const connection = {};
        this._connection = connection;

        const promise = initDataTables(this.dtTarget, settings, options, () => this._connection !== connection)
            //Register error handler
            .catch(err => {
                console.error("Error initializing datatables: " + err);
                return null;
            });

        //Calls the callback only, if the table was really created
        const onLoaded = (callback) => promise.then((dt) => {
            if (dt) {
                callback(dt);
            }
        });

        //Fix height of the length selector
        onLoaded((dt) => {
            //Find all length selectors (select with name dt_length), which are inside a label
            const lengthSelectors = document.querySelectorAll('label select[name="dt_length"]');
            //And remove the surrounding label, while keeping the select with all event handlers
            lengthSelectors.forEach((selector) => {
                selector.parentElement.replaceWith(selector);
            });

            //Find all column visibility buttons (button with buttons-colvis class) and remove the btn-secondary class
            const colVisButtons = document.querySelectorAll('button.buttons-colvis');
            colVisButtons.forEach((button) => {
                button.classList.remove('btn-secondary');
            });
        });

        //Dispatch an event to let others know that the datatables has been loaded
        onLoaded((dt) => {
            const event = new CustomEvent(EVENT_DT_LOADED, {bubbles: true});
            this.element.dispatchEvent(event);

            this._dt = dt;
        });

        //Register event handlers
        onLoaded((dt) => {
            //Deselect all rows before registering the event handler
            dt.rows().deselect();

            dt.on('select.dt deselect.dt', this._onSelectionChange.bind(this));

            //A redraw (e.g. by changing the page, sorting or searching) replaces the rows without triggering a deselect
            //event. So the selection has to be updated here too, otherwise actions would use rows that are not shown anymore
            dt.on('draw.dt', (e) => this._onSelectionChange(e, dt, null));
        });

        onLoaded((dt) => {
            //Recalculate the fixed header offset, as the navbar should be rendered now
            dt.fixedHeader.headerOffset(document.getElementById('navbar')?.offsetHeight);
        });

        //Allow to further configure the datatable
        onLoaded(this._afterLoaded.bind(this));


        console.debug('Datatables inited.');
    }

    disconnect() {
        //Do not create the table anymore, if it is still loading
        this._connection = null;

        //Destroy the datatable element
        this._dt?.destroy();
        this._dt = null;
        console.debug("Datatables destroyed.");
    }

    _rowCallback(row, data, index) {
        //Set the row class based on the optional $$rowClass column data, can be used to color the rows

        //Check if we have a level, then change color of this row
        if (data.$$rowClass) {
            data.$$rowClass.split(' ').filter(Boolean).forEach((cls) => row.classList.add(cls));
        }
    }

    _onSelectionChange(e, dt, items ) {
        //Empty by default but can be overridden by child classes
    }

    _afterLoaded(dt) {
        //Empty by default but can be overridden by child classes
    }

    /**
     * Check if this datatable has selection feature enabled
     */
    isSelectable()
    {
        return this.element.dataset.select ?? false;
    }

    invertSelection() {
        //Do nothing if the datatable is not selectable
        if(!this.isSelectable() || !this._dt) {
            return;
        }

        //Invert the selected rows on the datatable
        const selected_rows = this._dt.rows({selected: true});
        this._dt.rows().select();
        selected_rows.deselect();
    }

}
