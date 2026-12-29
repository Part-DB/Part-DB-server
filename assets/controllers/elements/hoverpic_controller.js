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
import {Popover} from "bootstrap";

export default class extends Controller {
    connect() {
        const thumbnail_url = this.element.dataset.thumbnail;

        //Pass elements instead of HTML strings, as the title is the name of an attachment or part, which can contain any characters
        const title = document.createElement('span');
        title.textContent = this.element.dataset.title ?? '';

        this._popover = Popover.getOrCreateInstance(this.element, {
            html: true,
            trigger: 'hover',
            placement: 'right',
            container: 'body',
            title: title.textContent ? title : '',
            //Created on demand, so that the image is only loaded when it is needed
            content: () => {
                const image = document.createElement('img');
                image.className = 'img-fluid';
                image.src = thumbnail_url;
                return image;
            }
        });

        this._popover.hide();
    }

    disconnect() {
        //Otherwise the popover would stay on the page forever, if the element is removed while it is shown
        this._popover?.dispose();
        this._popover = null;
    }
}