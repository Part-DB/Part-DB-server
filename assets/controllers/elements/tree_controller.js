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

import {BSTreeView, BS5Theme, FAIconTheme, EVENT_INITIALIZED} from "@jbtronics/bs-treeview";
import "@jbtronics/bs-treeview/styles/bs-treeview.css";
import {prefetchLater, cancelPrefetch} from "../../helpers/turbo_prefetch";

export default class extends Controller {
    static targets = [ "tree" ];

    /** @type {string} */
    _url = null;
    /** @type {BSTreeViewNode[]} */
    _data = null;

    /** @type {boolean} */
    _showTags = false;

    /**
     * @type {BSTreeView}
     * @private
     */
    _tree = null;

    _frame = "frame";

    /** @type {number} The number of the last request for the tree data */
    _loadId = 0;

    /** @type {BSTreeViewNode|null} */
    _hoveredNode = null;

    _treeListenersRegistered = false;
    _prefetchListenersRegistered = false;

    connect() {
        const treeElement = this.treeTarget;
        if (!treeElement) {
            console.error("You need to define a tree target for the controller!");
            return;
        }

        this._url = this.element.dataset.treeUrl;
        this._data = this.element.dataset.treeData;
        this._frame = this.element.dataset.frame || "content"; //By default, navigate in the content frame, if a frame is defined

        if(this.element.dataset.treeShowTags === "true") {
            this._showTags = true;
        }

        this.reinitTree();
    }

    reinitTree()
    {
        //If the data source is changed while the old one is still loading, then only the data of the last one must be shown
        const loadId = ++this._loadId;

        //Fetch data and initialize tree
        this._getData()
            .then((data) => {
                if (loadId === this._loadId) {
                    this._fillTree(data);
                }
            })
            .catch((err) => {
                console.error("Could not load the tree data: " + err);
            });
    }

    setData(data) {
        this._data = data;
        this.reinitTree();
    }

    setURL(url) {
        this._url = url;
        this.reinitTree();
    }

    _fillTree(data) {
        if(this._tree) {
            this._tree.remove();
        }

        const BS53Theme = {
            getOptions() {
                return {
                    onhoverColor: 'var(--bs-secondary-bg)',
                };
            }
        }

        this._tree = new BSTreeView(this.treeTarget, {
            levels: 1,
            showTags: this._showTags,
            data: data,
            showIcon: true,
            preventUnselect: true,
            allowReselect: true,
            onNodeSelected: (event) => {
                const node = event.detail.node;
                if (node.href) {
                    const url = node.href;
                    // Turbo.visit with a frame target bypasses turbo:before-visit, so dispatch it
                    // manually so that dirty-form guards can intercept it.
                    const beforeVisitEvent = new CustomEvent('turbo:before-visit', {
                        bubbles: true,
                        cancelable: true,
                        detail: { url, frame: this._frame },
                    });
                    document.dispatchEvent(beforeVisitEvent);
                    if (!beforeVisitEvent.defaultPrevented) {
                        window.Turbo.visit(url, {action: "advance", frame: this._frame});
                    }
                }
            },
        }, [BS5Theme, BS53Theme, FAIconTheme]);

        this._registerTreeListeners();
        this._registerPrefetchListeners();
    }

    /**
     * The listeners are registered on the tree target element, which persists when the tree is reinitialized, so this
     * must be done only once.
     * @private
     */
    _registerTreeListeners()
    {
        if (this._treeListenersRegistered) {
            return;
        }
        this._treeListenersRegistered = true;

        this.treeTarget.addEventListener(EVENT_INITIALIZED, (event) => {
            /** @type {BSTreeView} */
            const treeView = event.detail.treeView;
            treeView.revealNode(treeView.getSelected());
        });

        //Allows us to open the links in a new tab with a right click
        this.treeTarget.addEventListener("contextmenu", this._onContextMenu.bind(this));
    }

    /**
     * Prefetch the target page of a node when hovering it, similar to what Turbo does for normal links.
     * The tree nodes are no <a> elements, so Turbo's link prefetching does not work for them.
     * @private
     */
    _registerPrefetchListeners()
    {
        //The listeners are delegated on the tree target element, which persists when the tree is reinitialized
        if (this._prefetchListenersRegistered) {
            return;
        }
        this._prefetchListenersRegistered = true;

        this.treeTarget.addEventListener("mouseover", (event) => {
            //_domToNode throws if the target is not inside a node (e.g. empty space of the tree)
            const node = (this._tree && event.target.closest("li.list-group-item"))
                ? this._tree._domToNode(event.target) : null;
            if (node === this._hoveredNode) {
                return;
            }
            this._hoveredNode = node;

            if (node && node.href) {
                prefetchLater(node.href, this._frame);
            } else {
                cancelPrefetch();
            }
        });

        this.treeTarget.addEventListener("mouseleave", () => {
            this._hoveredNode = null;
            cancelPrefetch();
        });
    }

    _onContextMenu(event)
    {
        //Find the node that was clicked and open link in new tab
        const node = this._tree._domToNode(event.target);
        if(node && node.href) {
            event.preventDefault();
            window.open(node.href, '_blank');
        }
    }

    collapseAll() {
        //These actions can be triggered (button click / search input) before the tree data has
        //finished loading asynchronously, at which point this._tree is still null.
        if (!this._isInitialized()) {
            return;
        }
        this._tree.collapseAll({silent: true});
    }

    expandAll() {
        if (!this._isInitialized()) {
            return;
        }
        this._tree.expandAll({silent: true});
    }

    searchInput(event) {
        if (!this._isInitialized()) {
            return;
        }

        const data = event.target.value;
        //Do nothing if no data was passed

        this._tree.collapseAll({silent: true});
        this._tree.search(data);

        //Rereveal the selected node again
        this._tree.revealNode(this._tree.getSelected());
    }

    /**
     * Check if the tree is already initialized (meaning bootstrap treeview was called on the object)
     * @private
     */
    _isInitialized() {
       return this._tree !== null;
    }

    async _getData() {
        //If a url is defined, fetch the data from the url
        if (this._url) {
            const response = await fetch(this._url);
            if (!response.ok) {
                throw new Error(`The server answered with status ${response.status}`);
            }
            return response.json();
        }

        //Otherwise load the data provided via the data attribute
        return this._data;
    }
}
