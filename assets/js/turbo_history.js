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

"use strict";

import {session} from "@hotwired/turbo";

/**
 * Keeps the browser history usable, as almost all pages of Part-DB are shown inside of turbo frames, for which Turbo
 * handles some cases differently than for normal page visits.
 */
class TurboHistoryHelper {
    constructor() {
        this.avoidDuplicateEntries();

        document.addEventListener('turbo:frame-load', this.onFrameLoad.bind(this));

        //The number of times the user went back or forward, and its value when a frame requested its current page
        this.popCount = 0;
        this.requestedAt = new WeakMap();
        window.addEventListener('popstate', (event) => {
            //Clicks on anchors trigger this event too, but have no turbo state and do not leave the page
            if (event.state?.turbo) {
                this.popCount++;
            }
        });
        document.addEventListener('turbo:before-fetch-request', this.onBeforeFetchRequest.bind(this));
        document.addEventListener('turbo:before-fetch-response', this.onBeforeFetchResponse.bind(this));
    }

    onBeforeFetchRequest(event) {
        if (isNavigationFrame(event.target)) {
            this.requestedAt.set(event.target, this.popCount);
        }
    }

    /**
     * If the user goes back while a frame still waits for its response, Turbo would show the requested page anyway.
     * Ignore the response in this case, like browsers do it for a cancelled navigation.
     * @param {CustomEvent} event
     */
    onBeforeFetchResponse(event) {
        if (isNavigationFrame(event.target) && this.requestedAt.get(event.target) !== this.popCount) {
            event.preventDefault();
        }
    }

    /**
     * Turbo adds a new history entry for every response shown in a frame, even if it leads to the page which is already
     * shown (e.g. after saving a form). The back button would then only show the same page again, once for every save.
     * Replace the current entry in this case, like browsers (and Turbo outside of frames) do it.
     */
    avoidDuplicateEntries() {
        const turboHistory = session.history;
        const update = turboHistory.update;

        turboHistory.update = function (method, location, ...args) {
            if (method === history.pushState && isCurrentPage(location)) {
                method = history.replaceState;
            }

            return update.call(this, method, location, ...args);
        };
    }

    /**
     * Turbo changes the URL before the content of the frame is rendered. If the user goes back in between, the URL is the
     * one of the previous page, but the frame still shows the new page, and Turbo cancels the loading of the previous one.
     * Load the page the URL refers to in this case.
     * @param {Event} event
     */
    onFrameLoad(event) {
        const frame = event.target;
        if (!frame.src || !isNavigationFrame(frame)) {
            return;
        }

        const url = new URL(frame.src, document.baseURI);
        if (url.pathname !== window.location.pathname || url.search !== window.location.search) {
            window.location.reload();
        }
    }
}

/**
 * Checks if the given element is a frame, which changes the URL of the page (e.g. the main content).
 * @param {Element} element
 * @returns {boolean}
 */
function isNavigationFrame(element) {
    return element.localName === 'turbo-frame' && element.hasAttribute('data-turbo-action');
}

/**
 * Checks if the given URL is the one of the current page. The anchor of the current page is ignored, if the URL has none, as
 * it only contains the selected tab.
 * @param {URL} url
 * @returns {boolean}
 */
function isCurrentPage(url) {
    const current = new URL(window.location.href);
    if (!url.hash) {
        current.hash = '';
    }

    return url.href === current.href;
}

export default new TurboHistoryHelper();
