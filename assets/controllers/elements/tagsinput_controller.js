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

import "tom-select/dist/css/tom-select.bootstrap5.css";
import '../../css/components/tom-select_extensions.css';
import TomSelect from "tom-select";

import TomSelect_click_to_edit from '../../tomselect/click_to_edit/click_to_edit'
import TomSelect_autoselect_typed from '../../tomselect/autoselect_typed/autoselect_typed'
import TomSelect_form_reset_handler from '../../tomselect/form_reset_handler/form_reset_handler'
import { encodeQueryForPath } from "../../js/lib/typeahead.js";

TomSelect.define('click_to_edit', TomSelect_click_to_edit)
TomSelect.define('autoselect_typed', TomSelect_autoselect_typed)
TomSelect.define('form_reset_handler', TomSelect_form_reset_handler)

export default class extends Controller {
    static values = {
        // Separator between tags in the underlying input value.
        // Use escape sequences like \n or \t for special characters.
        separator: { type: String, default: ',' },
    };

    _tomSelect;

    // Decode \n and \t escape sequences so the HTML attribute can carry them.
    get _separator() {
        return this.separatorValue.replace('\\n', '\n').replace('\\t', '\t');
    }

    connect() {
        let dropdownParent = "body";
        if (this.element.closest('.modal')) {
            dropdownParent = null
        }

        let settings = {
            plugins: {
                remove_button:{},
                'autoselect_typed': {},
                'click_to_edit': {},
                'form_reset_handler': {},
            },
            persistent: false,
            selectOnTab: true,
            createOnBlur: true,
            create: true,
            dropdownParent: dropdownParent,
            clearAfterSelect: true,
            delimiter: this._separator,
        };

        //Without a search term, the options of the preload URL are offered (e.g. all existing tags), as soon as the
        //input gets the focus
        const preload_url = this.element.dataset.preload;
        if (preload_url) {
            settings.preload = 'focus';
            settings.maxOptions = 500;
        }

        const disable_unselectable = this.element.dataset.disableUnselectable === 'true';

        if(this.element.dataset.autocomplete) {
            const base_url = this.element.dataset.autocomplete;
            settings.load = (query, callback) => {
                let url;
                if(query.length < 2){
                    if (!preload_url) {
                        callback();
                        return;
                    }
                    url = preload_url;
                } else {
                    //Slashes stay unencoded, as webservers like Apache reject encoded ones in the path
                    url = base_url.replace('__QUERY__', encodeQueryForPath(query));
                }

                fetch(url)
                    .then(response => response.json())
                    .then(json => {
                        //The tags which are not selectable can not be chosen, but are shown to explain why they are missing
                        const data = json.map(x => {
                            const selectable = x.selectable !== false || !disable_unselectable;
                            return {"value": x.name, "text": x.name, "disabled": !selectable};
                        });
                        callback(data);
                    }).catch(()=>{
                    callback();
                });
            }
        }

        this._tomSelect = new TomSelect(this.element, settings);
    }

    disconnect() {
        super.disconnect();
        //Destroy the TomSelect instance
        this._tomSelect.destroy();
    }
}
