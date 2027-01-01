import {Controller} from "@hotwired/stimulus";

import "tom-select/dist/css/tom-select.bootstrap5.css";
import '../../css/components/tom-select_extensions.css';
import TomSelect from "tom-select";
import {marked} from "marked";
import {sanitizeUserHtml} from "../../helpers/sanitize_html";
import TomSelect_form_reset_handler from '../../tomselect/form_reset_handler/form_reset_handler'
import { encodeQueryForPath } from "../../js/lib/typeahead.js";

TomSelect.define('form_reset_handler', TomSelect_form_reset_handler)

/**
 * Cache of autocomplete responses shared between all part select instances (url -> {time, promise}),
 * so that focusing another part select does not need to refetch the same results.
 * Cleared on form submit and navigation (see below).
 */
const RESPONSE_CACHE_TTL_MS = 10 * 60 * 1000;
const MAX_CACHED_QUERY_LENGTH = 6;
const responseCache = new Map();

//Drop the cache as soon as a form is submitted or a navigation starts, as the data might have changed then
['turbo:before-visit', 'turbo:submit-start', 'submit'].forEach(eventName => {
    document.addEventListener(eventName, () => responseCache.clear(), true);
});

function cachedFetchJson(url) {
    const now = Date.now();
    const entry = responseCache.get(url);
    if (entry && now - entry.time < RESPONSE_CACHE_TTL_MS) {
        return entry.promise;
    }

    const promise = fetch(url).then(response => {
        if (!response.ok) {
            throw new Error('Request failed with status ' + response.status);
        }
        return response.json();
    });
    responseCache.set(url, {time: now, promise});
    //Do not cache failed requests
    promise.catch(() => {
        if (responseCache.get(url)?.promise === promise) {
            responseCache.delete(url);
        }
    });

    return promise;
}

export default class extends Controller {
    _tomSelect;

    connect() {

        //Check if tomselect is inside an modal and do not attach the dropdown to body in that case (as it breaks the modal)
        let dropdownParent = "body";
        if (this.element.closest('.modal')) {
            dropdownParent = null
        }

        let settings = {
            allowEmptyOption: true,
            plugins: ['dropdown_input', this.element.required ? null : 'clear_button', 'form_reset_handler'],
            searchField: ["name", "description", "category", "footprint"],
            valueField: "id",
            labelField: "name",
            dropdownParent: dropdownParent,
            selectOnTab: true,
            clearAfterSelect: true,
            preload: "focus",
            render: {
                item: (data, escape) => {
                    return '<span>' + (data.image ? "<img style='height: 1.5rem; margin-right: 5px;' src=\"" + escape(data.image) + "\"/>" : "") + escape(data.name) +  '</span>';
                },
                option: (data, escape) => {
                    if(data.text) {
                        return '<span>' + escape(data.text) + '</span>';
                    }

                    let tmp = '<div class="row m-0">' +
                        "<div class='col-2 p-0 d-flex align-items-center' style='max-width: 80px;'>" +
                        (data.image ? "<img class='typeahead-image' src=\"" + escape(data.image) + "\"/>" : "") +
                        "</div>" +
                        "<div class='col-10'>" +
                        '<h6 class="m-0">' + escape(data.name) + '</h6>' +
                        (data.description ? '<p class="m-0">' + sanitizeUserHtml(marked.parseInline(data.description)) + '</p>' : "") +
                        (data.category ? '<p class="m-0"><span class="fa-solid fa-tag fa-fw"></span> ' + escape(data.category) : "");

                    if (data.footprint) { //If footprint is defined for the part show it next to the category
                        tmp += ' <span class="fa-solid fa-microchip fa-fw"></span> ' + escape(data.footprint);
                    }

                    return tmp + '</p>' +
                        '</div></div>';
                }
            }
        };


        if (this.element.dataset.autocomplete) {
            const base_url = this.element.dataset.autocomplete;
            settings.valueField = "id";
            settings.load = (query, callback) => {
                //Slashes stay unencoded, as webservers like Apache reject encoded ones in the path
                const url = base_url.replace('__QUERY__', encodeQueryForPath(query));

                //Only share results for short search terms, longer ones are too specific to be reused
                const request = query.length <= MAX_CACHED_QUERY_LENGTH
                    ? cachedFetchJson(url)
                    : fetch(url).then(response => response.json());

                request
                    .then(json => {callback(json);})
                    .catch(() => {
                        callback()
                    });
            };


            this._tomSelect = new TomSelect(this.element, settings);
            //this._tomSelect.clearOptions();
        }
    }

    disconnect() {
        super.disconnect();
        //Destroy the TomSelect instance
        this._tomSelect?.destroy();
    }
}
