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

import Swal from "../helpers/swal";
import {trans} from "../translator";

/**
 * If this class is imported the user is shown an error dialog if he calls an page via Turbo and an error is responded.
 * @type {ErrorHandlerHelper}
 */
class ErrorHandlerHelper {
    constructor() {
        console.log('Error Handler registered');

        //const content = document.getElementById('content');
        //It seems that the content element is unreliable for these events, so we use the document instead
        const content = document;
        //content.addEventListener('turbo:before-fetch-response', (event) => this.handleError(event));
        content.addEventListener('turbo:fetch-request-error', (event) => this.handleError(event));
        content.addEventListener('turbo:frame-missing', (event) => this.handleError(event));

        //Fired by our DataTables loader (js/lib/datatables.js) when a fetch request fails,
        //replacing the global jQuery `ajaxError` hook that used to cover these requests.
        document.addEventListener('dt:ajaxError', this.handleDataTablesAjaxError.bind(this));
    }

    _showAlert(statusText, statusCode, location, responseHTML)
    {
        const httpStatusToText = {
            '400': 'Bad Request',
            '401': 'Unauthorized',
            '402': 'Payment Required',
            '403': 'Forbidden',
            '404': 'Not Found',
            '405': 'Method Not Allowed',
            '406': 'Not Acceptable',
            '407': 'Proxy Authentication Required',
            '408': 'Request Timeout',
            '409': 'Conflict',
            '410': 'Gone',
            '411': 'Length Required',
            '412': 'Precondition Required',
            '413': 'Request Entry Too Large',
            '414': 'Request-URI Too Long',
            '415': 'Unsupported Media Type',
            '416': 'Requested Range Not Satisfiable',
            '417': 'Expectation Failed',
            '418': 'I\'m a teapot',
            '429': 'Too Many Requests',
            '500': 'Internal Server Error',
            '501': 'Not Implemented',
            '502': 'Bad Gateway',
            '503': 'Service Unavailable',
            '504': 'Gateway Timeout',
            '505': 'HTTP Version Not Supported',
        };

        //Status codes with an own message (error_handler.message.*)
        const explainedStatusCodes = ['400', '401', '403', '404', '408', '409', '429', '500', '502', '503', '504'];

        if (!statusText) {
            statusText = httpStatusToText[String(statusCode)] ?? trans('error_handler.unknown_error');
        }

        const title = `${statusText} <small class="text-muted fs-6">(HTTP ${statusCode})</small>`;
        const friendlyMsg = explainedStatusCodes.includes(String(statusCode))
            ? trans('error_handler.message.' + statusCode)
            : trans('error_handler.message.default');

        const short_location = location.length > 80
            ? location.substring(0, 80) + '…'
            : location;

        const msg = `
            <p class="mb-3">${friendlyMsg}</p>
            <p class="text-muted small mb-3">${trans('error_handler.persistent_hint')}</p>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#swal-error-details" aria-expanded="false">
                <i class="fas fa-code me-1"></i>${trans('error_handler.technical_details')}
            </button>
            <div class="collapse mt-2" id="swal-error-details">
                <iframe height="400" width="100%" id="error-iframe" style="border:1px solid var(--bs-border-color);border-radius:var(--bs-border-radius);"></iframe>
            </div>`;

        const footer = `<span class="text-muted small">${trans('error_handler.while_loading')}: <a href="${location}" class="text-muted text-decoration-none" style="opacity:0.7;">${short_location}</a></span>`;

        Swal.fire({
            icon: 'error',
            title: title,
            html: msg,
            footer: footer,
            width: '90%',
            confirmButtonText: `<i class="fas fa-rotate-right me-1"></i>${trans('error_handler.reload_page')}`,
            showCancelButton: true,
            cancelButtonText: trans('error_handler.close'),
            showCloseButton: true,
            reverseButtons: true,
            didOpen: () => {
                const dstFrame = document.getElementById('error-iframe');
                //@ts-ignore
                const dstDoc = dstFrame.contentDocument || dstFrame.contentWindow.document;
                dstDoc.write(responseHTML);
                dstDoc.close();
            },
        }).then((result) => {
            document.getElementById('content').classList.remove('loading-content');
            if (result.isConfirmed) {
                window.location.reload();
            }
        });
    }

    handleDataTablesAjaxError(event)
    {
        const {status, statusText, url, responseText, error} = event.detail;

        //Without a status, there was no response at all
        if (status === undefined) {
            this._handleNetworkError({error});
            return;
        }

        //Ignore status 422 as this means a symfony validation error occured and we need to show it to user. This is no (unexpected) error.
        if (status === 422) {
            return;
        }

        this._showAlert(statusText, status, url, responseText);
    }

    _handleNetworkError({request, error})
    {
        console.error('Request failed:', error);

        //The user did not request prefetched pages yet
        if (request?.headers?.['X-Sec-Purpose'] === 'prefetch') {
            return;
        }

        document.getElementById('content')?.classList.remove('loading-content');
        Swal.fire({
            icon: 'error',
            titleText: trans('error_handler.network_error.title'),
            text: trans('error_handler.network_error.message'),
        });
    }

    handleError(event) {
        //Prevent default error handling
        event.preventDefault();

        const response = event.detail.response;

        //If the server could not be reached at all, there is no response (turbo:fetch-request-error)
        if (!response) {
            this._handleNetworkError(event.detail);
            return;
        }

        //Ignore aborted requests.
        if (response.statusText === 'abort' || response.status == 0) {
            return;
        }

        //Ignore status 422 as this means a symfony validation error occured and we need to show it to user. This is no (unexpected) error.
        if (response.status == 422) {
            return;
        }

        //Skip 404 errors, on admin pages (as this causes a popup on deletion in firefox)
        if (response.status == 404 && event.target.id === 'admin-content-frame') {
            return;
        }


        if(!response.ok) {
            response.text().then(responseHTML => {
                this._showAlert(response.statusText, response.status, response.url, responseHTML);
            }).catch(err => {
                this._showAlert(response.statusText, response.status, response.url, '<pre>' + err + '</pre>');
            });
        }
    }
}

export default new ErrorHandlerHelper();
