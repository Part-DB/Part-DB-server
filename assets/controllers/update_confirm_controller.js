/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2025 Jan Böhmer (https://github.com/jbtronics)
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

import { Controller } from '@hotwired/stimulus';
import { ConfirmSwal } from '../helpers/swal';
import { trans } from '../translator';

const UPGRADE_GUIDE_URL = 'https://docs.part-db.de/upgrade/';

/**
 * Stimulus controller for update/downgrade confirmation dialogs.
 * Intercepts form submission and shows a confirmation dialog before proceeding.
 */
export default class extends Controller {
    static values = {
        isDowngrade: { type: Boolean, default: false },
        targetVersion: { type: String, default: '' },
        confirmUpdate: { type: String, default: 'Are you sure you want to update Part-DB?' },
        confirmDowngrade: { type: String, default: 'Are you sure you want to downgrade Part-DB?' },
        downgradeWarning: { type: String, default: 'WARNING: This version does not include the Update Manager.' },
        minUpdateManagerVersion: { type: String, default: '2.6.0' },
        //The currently installed version, used to detect major version updates
        currentVersion: { type: String, default: '' },
        //URL to the release notes of the target version, shown in the major update dialog
        releaseNotesUrl: { type: String, default: '' },
    };

    connect() {
        this.element.addEventListener('submit', this.handleSubmit.bind(this));
    }

    handleSubmit(event) {
        // Always prevent default first
        event.preventDefault();

        const targetClean = this.targetVersionValue.replace(/^v/, '');
        let message;

        if (this.isDowngradeValue) {
            // Check if downgrading to a version without Update Manager
            if (this.compareVersions(targetClean, this.minUpdateManagerVersionValue) < 0) {
                message = this.confirmDowngradeValue + '\n\n⚠️ ' + this.downgradeWarningValue;
            } else {
                message = this.confirmDowngradeValue;
            }
        } else {
            //Major updates might require manual steps, so show a special dialog with upgrade hints
            if (this.isMajorUpdate(targetClean)) {
                this.confirmMajorUpdate(targetClean);
                return;
            }

            message = this.confirmUpdateValue;
        }

        // Only submit if user confirms
        if (confirm(message)) {
            // Remove the event listener to prevent infinite loop, then submit
            this.element.removeEventListener('submit', this.handleSubmit.bind(this));
            this.element.submit();
        }
    }

    /**
     * Checks if the target version has a higher major version than the currently installed one.
     */
    isMajorUpdate(targetClean) {
        if (!this.currentVersionValue || !targetClean) {
            return false;
        }

        const currentMajor = parseInt(this.currentVersionValue.replace(/^v/, '').split('.')[0], 10);
        const targetMajor = parseInt(targetClean.split('.')[0], 10);

        if (isNaN(currentMajor) || isNaN(targetMajor)) {
            return false;
        }

        return targetMajor > currentMajor;
    }

    /**
     * Shows a confirmation dialog for major version updates, which requires the user to confirm that they have read
     * the upgrade hints. The form is only submitted, if the user confirms.
     */
    confirmMajorUpdate(targetClean) {
        const container = document.createElement('div');

        const message = document.createElement('p');
        message.textContent = trans('update_manager.major_update.message', {
            '%current%': this.currentVersionValue.replace(/^v/, ''),
            '%target%': targetClean,
        });
        container.appendChild(message);

        const links = document.createElement('p');
        links.appendChild(this.createLink(UPGRADE_GUIDE_URL, 'fa-book', trans('update_manager.major_update.upgrade_guide')));
        if (this.releaseNotesUrlValue) {
            links.appendChild(document.createElement('br'));
            links.appendChild(this.createLink(this.releaseNotesUrlValue, 'fa-file-alt', trans('update_manager.major_update.release_notes')));
        }
        container.appendChild(links);

        ConfirmSwal.fire({
            titleText: trans('update_manager.major_update.title', {'%target%': targetClean}),
            html: container,
            input: 'checkbox',
            inputValue: 0,
            inputPlaceholder: trans('update_manager.major_update.checkbox'),
            inputValidator: (checked) => checked ? undefined : trans('update_manager.major_update.checkbox_required'),
            confirmButtonText: trans('update_manager.major_update.confirm'),
            focusCancel: true,
        }).then(({isConfirmed}) => {
            if (isConfirmed) {
                this.element.submit();
            }
        });
    }

    createLink(href, icon, text) {
        const link = document.createElement('a');
        link.href = href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';

        const i = document.createElement('i');
        i.className = 'fas fa-fw ' + icon + ' me-1';
        link.appendChild(i);
        link.appendChild(document.createTextNode(text));

        return link;
    }

    /**
     * Compare two version strings (e.g., "2.5.0" vs "2.6.0")
     * Returns -1 if v1 < v2, 0 if equal, 1 if v1 > v2
     */
    compareVersions(v1, v2) {
        const parts1 = v1.split('.').map(Number);
        const parts2 = v2.split('.').map(Number);
        for (let i = 0; i < Math.max(parts1.length, parts2.length); i++) {
            const p1 = parts1[i] || 0;
            const p2 = parts2[i] || 0;
            if (p1 < p2) return -1;
            if (p1 > p2) return 1;
        }
        return 0;
    }
}
