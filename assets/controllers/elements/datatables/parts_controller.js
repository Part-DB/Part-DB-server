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

import DatatablesController from "./datatables_controller.js";
// eslint-disable-next-line no-unused-vars
import TomSelect from "tom-select";

import {ConfirmSwal} from "../../../helpers/swal";

/**
 * This is the datatables controller for parts lists
 */
export default class extends DatatablesController {

    static targets = ['dt', 'selectPanel', 'selectIDs', 'selectCount', 'selectTargetPicker'];

    _confirmed = false;
    /** True as soon as the target picker was initialized for the action that is selected by default */
    _targetPickerInitialized = false;
    /** @type {AbortController|null} Aborts the request for the targets of the previously selected action */
    _targetRequest = null;

    disconnect() {
        this._targetRequest?.abort();
        this._targetRequest = null;
        super.disconnect?.();
    }

    isSelectable() {
        //Parts controller is always selectable
        return true;
    }

    _onSelectionChange(e, dt, items) {
        const selected_elements = dt.rows({selected: true});
        const count = selected_elements.count();

        const selectPanel = this.selectPanelTarget;

        //Hide/Unhide panel with the selection tools
        if (count > 0) {
            selectPanel.classList.remove('d-none');
            selectPanel.classList.add('sticky-select-bar');

            //The browser fires no change event for the action selected by default, but it can need a target too
            if (!this._targetPickerInitialized) {
                this._targetPickerInitialized = true;
                this._loadTargetPicker(selectPanel.querySelector('select[name="action"]'));
            }
        } else {
            selectPanel.classList.add('d-none');
            selectPanel.classList.remove('sticky-select-bar');
        }

        //Update selection count text
        this.selectCountTarget.innerText = count;

        //Fill selection ID input
        let selected_ids_string = selected_elements.data().map(function(value, index) {
            return value['id']; }
        ).join(",");

        this.selectIDsTarget.value = selected_ids_string;
    }

    updateOptions(select_element, json)
    {
        //Clear options
        select_element.innerHTML = null;
        //$(select_element).selectpicker('destroy');

        //Retrieve the select controller instance
        const select_controller = this.application.getControllerForElementAndIdentifier(select_element, 'elements--structural-entity-select');
        /** @var {TomSelect} tom_select */
        const tom_select = select_controller.getTomSelect();

        tom_select.clear();
        tom_select.clearOptions();

        tom_select.addOptions(json, false);

        //Select the first selectable element if there is one (so category select is not empty)
        const first = json.find((option) => !option.disabled);
        if (first) {
            tom_select.setValue(first.value);
        }

        select_element.nextElementSibling.classList.toggle('d-none', json.length === 0);

        //$(select_element).selectpicker('show');

    }

    updateTargetPicker(event) {
        this._targetPickerInitialized = true;
        this._loadTargetPicker(event.target);
    }

    _loadTargetPicker(element) {
        //Extract the url from the selected option
        const selected_option = element?.options[element.options.selectedIndex];
        if (!selected_option) {
            return;
        }
        const url = selected_option.dataset.url;

        const select_target = this.selectTargetPickerTarget;

        //Remove the targets of the previous action (this also hides the picker), so that they can not be submitted with the new one
        this._targetRequest?.abort();
        this._targetRequest = null;
        this.updateOptions(select_target, []);

        //The form must not be submitted before the user can see the target
        const submit_button = this.selectPanelTarget.querySelector('button[type="submit"]');
        submit_button.disabled = Boolean(url);

        if (url) {
            const request = new AbortController();
            this._targetRequest = request;

            fetch(url, {signal: request.signal})
                .then(async (response) => {
                    if (!response.ok) {
                        throw Object.assign(new Error(`Request to ${url} failed with status ${response.status}`), {
                            status: response.status,
                            statusText: response.statusText,
                            responseText: await response.text(),
                        });
                    }
                    return response.json().catch((error) => {
                        //The server was reachable, so this must not be reported as network error
                        throw Object.assign(error, {status: response.status, responseText: ''});
                    });
                })
                .then((json) => {
                    //Ignore the answer if another action was selected in the meantime
                    if (this._targetRequest !== request) {
                        return;
                    }
                    this.updateOptions(select_target, json);
                    submit_button.disabled = false;
                })
                .catch((error) => {
                    if (this._targetRequest !== request) {
                        return;
                    }
                    console.error(error);
                    //Let error_handler.js show the error. The action can not be submitted without its targets
                    document.dispatchEvent(new CustomEvent('dt:ajaxError', {
                        detail: {
                            status: error.status,
                            statusText: error.statusText,
                            url: url,
                            responseText: error.responseText,
                            error: error,
                        }
                    }));
                });
        }

        //If the selected option has a data-turbo attribute, set it to the form
        if (selected_option.dataset.turbo) {
            this.element.dataset.turbo = selected_option.dataset.turbo;
        } else {
            this.element.dataset.turbo = true;
        }
    }

    confirmDeletionAtSubmit(event) {
        //Only show the dialog when selected action is delete
        if (event.target.elements["action"].value !== "delete") {
            return;
        }

        //If a user has not already confirmed the deletion, just let turbo do its work
        if(this._confirmed) {
            this._confirmed = false;
            return;
        }

        //Prevent turbo from doing its work
        event.preventDefault();

        const message = this.element.dataset.deleteMessage;
        const title = this.element.dataset.deleteTitle;

        const form = this.element;
        const that = this;

        //Create a clone of the event with the same submitter, so we can redispatch it if needed
        //We need to do this that way, as we need the submitter info, just calling form.submit() would not work
        this._our_event = new SubmitEvent('submit', {
            submitter: event.submitter,
            bubbles: true, //This line is important, otherwise Turbo will not receive the event
        });

        ConfirmSwal.fire({
            titleText: title,
            text: message,
            icon: "warning"
        }).then(({isConfirmed}) => {
            //If the dialog was confirmed, then submit the form.
            if (isConfirmed) {
                that._confirmed = true;
                form.dispatchEvent(that._our_event);
            } else {
                that._confirmed = false;
            }
        });
    }
}

