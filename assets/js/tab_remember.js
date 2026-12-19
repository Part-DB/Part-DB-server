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

"use strict";

import {Tab, Dropdown, Collapse} from "bootstrap";

/**
 * This listener keeps track of which tab is currently selected (using hash and localstorage) and will try to open
 * that tab on reload. That means that if the user changes something, he does not have to switch back to the tab
 * where he was before submit.
 */
class TabRememberHelper {
    constructor() {
        document.addEventListener("turbo:load", this.onLoad.bind(this));

        document.addEventListener("turbo:frame-render", this.handleSymfonyValidationErrors.bind(this));

        //Registered only once, as the document (and its listeners) is kept across turbo page visits
        document.addEventListener('shown.bs.tab', this.onTabChange.bind(this));

        //Turbo drops the anchor of links, which are followed inside a turbo frame (like the main content), so we remember it
        document.addEventListener('turbo:click', this.onTurboClick.bind(this));

        //Capture is important here, as invalid events normally does not bubble
        document.addEventListener("invalid", this.onInvalid.bind(this), {capture: true});
    }

    handleSymfonyValidationErrors(event) {
        const responseCode = event.detail.fetchResponse.response.status;

        //We only care about 422 (symfony validation error)
        if(responseCode !== 422) {
            return;
        }

        this.revealFirstValidationError();
    }

    revealFirstValidationError() {
        // Symfony validation errors can occur on inputs or as standalone error blocks.
        const inputErrors = document.getElementsByClassName('is-invalid');
        const blockErrors = document.getElementsByClassName('form-error-message');
        const firstElement = [...inputErrors, ...blockErrors][0] ?? null;

        if (!firstElement) {
            return false;
        }

        this.revealElementOnTab(firstElement);
        this.revealElementInCollapse(firstElement);

        return true;
    }

    /**
     * This functions is called when the browser side input validation fails on an input, jump to the tab to show this up
     * @param event
     */
    onInvalid(event) {
        this.revealElementInCollapse(event.target);
        this.revealElementOnTab(event.target);
        this.revealElementInDropdown(event.target);
    }

    revealElementInCollapse(element) {
        let collapse = element.closest('.collapse');

        if(collapse) {
            let bs_collapse = Collapse.getOrCreateInstance(collapse);
            bs_collapse.show();
        }
    }

    revealElementInDropdown(element) {
        let dropdown = element.closest('.dropdown-menu');

        if(dropdown) {
            let bs_dropdown = Dropdown.getOrCreateInstance(dropdown);
            bs_dropdown.show();
        }
    }

    revealElementOnTab(element) {
        let parent = element.closest('.tab-pane');

        //Iterate over each parent tab and show it
        while(parent) {
            //Invoker can either be a button or a element
            let tabInvoker = document.querySelector("button[data-content='#" + parent.id + "']")
                ?? document.querySelector("button[data-bs-target='#" + parent.id + "']")
                ?? document.querySelector("a[href='#" + parent.id + "']");
            //A pane has no own invoker, if it is shown as part of a combined tab
            if (tabInvoker) {
                Tab.getOrCreateInstance(tabInvoker).show();
            }

            parent = parent.parentElement.closest('.tab-pane');
        }
    }

    onLoad(event) {
        //Always consumed, so that it can not be applied to a later page
        const clickedAnchor = this.consumeClickedAnchor();

        // Validation errors take precedence over the remembered tab after a full-page invalid form response.
        if (!this.revealFirstValidationError()) {
            //Determine which tab should be shown (use hash if specified, otherwise use localstorage)
            const target = location.hash || clickedAnchor || localStorage.getItem('activeTab');
            const activeTab = target ? this.findTabInvoker(target) : null;

            if (activeTab) {
                //Reveal our tab selector (needed for nested tabs)
                this.revealElementOnTab(activeTab);

                //Finally show the active tab itself
                Tab.getOrCreateInstance(activeTab).show();
            }
        }
    }

    /**
     * Remembers the anchor of a followed link (e.g. "#bom-tab-pane"), as turbo does not keep it in the URL, when the link
     * is followed inside a turbo frame.
     * @param {CustomEvent} event
     */
    onTurboClick(event) {
        const url = new URL(event.detail.url, window.location.href);
        this.clickedAnchor = url.hash.length > 1 ? {pathname: url.pathname, hash: url.hash} : null;
    }

    /**
     * Returns the anchor of the link, that lead to the current page (if any). It is only returned once.
     * @returns {string|null}
     */
    consumeClickedAnchor() {
        const anchor = this.clickedAnchor;
        this.clickedAnchor = null;

        return anchor && anchor.pathname === window.location.pathname ? anchor.hash : null;
    }

    /**
     * Find the element which toggles the tab with the given target (e.g. "#pane-id")
     * @param {string} target
     * @returns {Element|null}
     */
    findTabInvoker(target) {
        const escaped = CSS.escape(target);
        return document.querySelector('[data-bs-toggle][href="' + escaped + '"], [data-bs-toggle][data-bs-target="' + escaped + '"]');
    }

    onTabChange(event) {
        const tab = event.target;

        //Tabs can either be links (href) or buttons (data-bs-target)
        const tab_name = tab.getAttribute('href') ?? tab.getAttribute('data-bs-target');
        if (!tab_name || !tab_name.startsWith('#')) {
            return;
        }

        if (history.replaceState) {
            //Keep the state of the history entry: turbo stores in it how to restore the page. Without it, turbo
            //only changes the URL but not the page content, when the user navigates back to this entry.
            history.replaceState(history.state, '', tab_name)
        } else {
            location.hash = tab_name
        }
        localStorage.setItem('activeTab', tab_name)
    }

}

export default new TabRememberHelper();
