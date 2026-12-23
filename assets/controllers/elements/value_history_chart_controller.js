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

import {Controller} from "@hotwired/stimulus";

const DAY_MS = 24 * 60 * 60 * 1000;
/** A snapshot value (e.g. the stock of a supplier) is shown as valid for at most this long after it was retrieved */
const MAX_SNAPSHOT_AGE_MS = 7 * DAY_MS;
/** The view settings are remembered in the browser, for all parts */
const STORAGE_KEY = "part_value_history_view";

/**
 * Each value (metric or parameter) gets the color of its position in the list of all values of the part, so it keeps
 * its color when other values are shown or hidden, and the same color is shown in the selection menu.
 */
const COLORS = ["#1f77b4", "#ff7f0e", "#2ca02c", "#d62728", "#9467bd", "#8c564b", "#e377c2", "#7f7f7f", "#bcbd22", "#17becf"];
/** Each value gets its own line pattern (by the same position), so the values can be told apart even if the colors repeat */
const DASHES = [[], [6, 4], [2, 3], [10, 3, 2, 3], [1, 6]];
/** The lines of the single suppliers of a value are lighter and darker shades of its color: [mix with, amount] */
const SHADES = [[null, 0], ["#ffffff", 0.35], ["#000000", 0.3], ["#ffffff", 0.6], ["#000000", 0.5]];

/**
 * Mixes the given color (like "#1f77b4") with another one by the given amount (0 = unchanged, 1 = the other color).
 */
function mixColor(color, other, amount) {
    const channels = (hex) => [1, 3, 5].map((offset) => parseInt(hex.slice(offset, offset + 2), 16));
    const mixed = channels(color).map((value, index) => Math.round(value + (channels(other)[index] - value) * amount));

    return "#" + mixed.map((value) => value.toString(16).padStart(2, "0")).join("");
}

/**
 * Shows the value history of a part (e.g. the stock and lead time of the suppliers, the own stock or parameters) as a
 * chart. Which values are shown, the time range, whether the suppliers are combined and the line style can be changed
 * in the chart, the choice is remembered in the browser. The defaults come from the settings.
 */
export default class extends Controller {
    static values = {
        url: String,
        csvUrl: String,
        defaults: Object,
        labels: Object,
    };

    static targets = ["canvas", "chartContainer", "empty", "noSelection", "error", "metricMenu", "metricCount", "rangeButton",
        "customRangeButton", "fromInput", "toInput", "combineButton", "lineStyleButton", "csvLink"];

    connect() {
        this._connected = true;
        this._renderId = (this._renderId ?? 0) + 1;
        this._view = this._loadView();
        this._groups = [];
        this._range = {from: null, to: null};
        this._updateControls();
        this._load();
    }

    disconnect() {
        this._connected = false;
        this._abortController?.abort();
        this._chart?.destroy();
        this._chart = null;
    }

    setRange(event) {
        this._view.days = parseInt(event.currentTarget.dataset.days, 10) || 0;
        this._view.from = null;
        this._view.to = null;
        this._saveView();
        this._updateControls();
        this._load();
    }

    setCustomRange() {
        this._view.from = this.fromInputTarget.value || null;
        this._view.to = this.toInputTarget.value || null;
        if (this._view.from === null && this._view.to === null) {
            //Back to the default range
            this._view.days = this.defaultsValue.days ?? 90;
        }
        this._saveView();
        this._updateControls();
        this._load();
    }

    setCombine(event) {
        this._view.combine = event.currentTarget.dataset.combine === "1";
        this._saveView();
        this._updateControls();
        this._render();
    }

    setLineStyle(event) {
        this._view.lineStyle = event.currentTarget.dataset.lineStyle === "linear" ? "linear" : "stepped";
        this._saveView();
        this._updateControls();
        this._render();
    }

    toggleMetric(event) {
        const id = event.currentTarget.value;
        //What is shown now becomes the choice of the user, so that changing one value does not hide the others
        for (const group of this._selectedGroups()) {
            if (!this._view.known.includes(group.id)) {
                this._view.known.push(group.id);
                this._view.selected.push(group.id);
            }
        }
        this._view.selected = this._view.selected.filter((selected) => selected !== id);
        if (event.currentTarget.checked) {
            this._view.selected.push(id);
        }
        if (!this._view.known.includes(id)) {
            this._view.known.push(id);
        }
        this._saveView();
        this._updateMetricSelection();
        this._render();
    }

    resetView() {
        localStorage.removeItem(STORAGE_KEY);
        this._view = this._loadView();
        this._updateControls();
        this._load();
    }

    _loadView() {
        const defaults = this.defaultsValue;
        const view = {
            days: defaults.days ?? 90,
            from: null,
            to: null,
            combine: defaults.combine ?? true,
            lineStyle: defaults.lineStyle ?? "stepped",
            //The metrics the user selected or deselected. The others are shown, if they are selected by default
            selected: [],
            known: [],
        };
        try {
            const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? "null");
            if (stored !== null && typeof stored === "object") {
                Object.assign(view, stored);
            }
        } catch {
            //Ignore invalid stored settings
        }

        return view;
    }

    _saveView() {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(this._view));
    }

    _isSelected(group) {
        if (this._view.known.includes(group.id)) {
            return this._view.selected.includes(group.id);
        }

        return (this.defaultsValue.metrics ?? []).includes(group.metric);
    }

    /**
     * Returns the groups (metrics or parameters) to show. If none of the selected or default ones has values for this
     * part, all of them are shown which the user did not deselect, so that the chart is not empty.
     */
    _selectedGroups() {
        const selected = this._groups.filter((group) => this._isSelected(group));
        if (selected.length > 0) {
            return selected;
        }

        return this._groups.filter((group) => !this._view.known.includes(group.id));
    }

    _updateControls() {
        const custom = this._view.from !== null || this._view.to !== null;
        for (const button of this.rangeButtonTargets) {
            this._setActive(button, !custom && parseInt(button.dataset.days, 10) === this._view.days);
        }
        this._setActive(this.customRangeButtonTarget, custom);
        this.fromInputTarget.value = this._view.from ?? "";
        this.toInputTarget.value = this._view.to ?? "";
        for (const button of this.combineButtonTargets) {
            this._setActive(button, (button.dataset.combine === "1") === this._view.combine);
        }
        for (const button of this.lineStyleButtonTargets) {
            this._setActive(button, button.dataset.lineStyle === this._view.lineStyle);
        }
    }

    _setActive(button, active) {
        button.classList.toggle("active", active);
        button.setAttribute("aria-pressed", String(active));
    }

    _rangeParams() {
        const params = new URLSearchParams();
        if (this._view.from !== null || this._view.to !== null) {
            if (this._view.from !== null) {
                params.set("from", this._view.from);
            }
            if (this._view.to !== null) {
                params.set("to", this._view.to);
            }
        } else {
            params.set("days", String(this._view.days));
        }

        return params;
    }

    async _load() {
        this._abortController?.abort();
        this._abortController = new AbortController();
        const signal = this._abortController.signal;

        const params = this._rangeParams();
        const url = new URL(this.urlValue, window.location.href);
        const csvUrl = new URL(this.csvUrlValue, window.location.href);
        for (const [key, value] of params) {
            url.searchParams.set(key, value);
            csvUrl.searchParams.set(key, value);
        }
        this.csvLinkTarget.href = csvUrl.toString();

        try {
            const response = await fetch(url, {
                headers: {"Accept": "application/json"},
                signal,
            });
            if (!response.ok) {
                throw new Error("HTTP " + response.status);
            }
            const data = await response.json();
            this._groups = data.groups ?? [];
            this._range = {
                from: data.from ? Date.parse(data.from + "T00:00:00Z") : null,
                to: Date.parse(data.to + "T00:00:00Z"),
            };
            this.errorTarget.classList.add("d-none");
        } catch (error) {
            if (error.name === "AbortError") {
                return;
            }
            console.error("Could not load the value history", error);
            this._groups = [];
            this.errorTarget.classList.remove("d-none");
        }

        if (signal.aborted) {
            //The page was left or another range was selected in the meantime
            return;
        }

        this._buildMetricMenu();
        await this._render();
    }

    _buildMetricMenu() {
        const menu = this.metricMenuTarget;
        menu.replaceChildren();

        //One entry per metric, the parameters are listed one by one
        this._groups.forEach((group, index) => {
            const wrapper = document.createElement("div");
            wrapper.className = "form-check";
            const input = document.createElement("input");
            input.type = "checkbox";
            input.className = "form-check-input";
            input.id = "value_history_metric_" + index;
            input.value = group.id;
            input.addEventListener("change", (event) => this.toggleMetric(event));
            const label = document.createElement("label");
            label.className = "form-check-label";
            label.htmlFor = input.id;
            //The color the values are drawn with in the chart, so that the entries can be matched with the lines
            const swatch = document.createElement("span");
            swatch.className = "d-inline-block rounded-circle border me-1 align-middle";
            swatch.style.width = "0.8em";
            swatch.style.height = "0.8em";
            swatch.style.backgroundColor = this._groupColor(group);
            swatch.setAttribute("aria-hidden", "true");
            label.append(swatch, document.createTextNode(group.label + (group.unit ? " [" + group.unit + "]" : "")));
            wrapper.append(input, label);
            menu.append(wrapper);
        });

        const divider = document.createElement("hr");
        divider.className = "dropdown-divider";
        const reset = document.createElement("button");
        reset.type = "button";
        reset.className = "btn btn-link btn-sm p-0";
        reset.textContent = this.labelsValue.reset;
        reset.addEventListener("click", () => this.resetView());
        menu.append(divider, reset);

        this._updateMetricSelection();
    }

    /**
     * Returns the position of the group in the list of all groups of the part, which determines its color and line
     * pattern. It does not depend on which groups are selected.
     */
    _groupIndex(group) {
        return Math.max(0, this._groups.indexOf(group));
    }

    _groupColor(group) {
        return COLORS[this._groupIndex(group) % COLORS.length];
    }

    /**
     * Returns the color of the line with the given index of the group: the color of the group for the first line (or the
     * combined one), shades of it for the further lines of the single suppliers.
     */
    _lineColor(group, lineIndex) {
        const [other, amount] = SHADES[lineIndex % SHADES.length];

        return other === null ? this._groupColor(group) : mixColor(this._groupColor(group), other, amount);
    }

    /**
     * Shows in the menu which groups are shown in the chart. These can be others than the ones the user selected, if none
     * of them has values for this part (see _selectedGroups()).
     */
    _updateMetricSelection() {
        const selected = this._selectedGroups().map((group) => group.id);
        for (const input of this.metricMenuTarget.querySelectorAll("input[type=checkbox]")) {
            input.checked = selected.includes(input.value);
        }
        this.metricCountTarget.textContent = selected.length + "/" + this._groups.length;
    }

    async _render() {
        const renderId = ++this._renderId;
        const selected = this._selectedGroups();
        const {datasets, axes} = this._buildDatasets(selected);
        const hasData = datasets.some((dataset) => dataset.data.some((point) => point.y !== null));

        const failed = !this.errorTarget.classList.contains("d-none");
        const nothingSelected = this._groups.length > 0 && selected.length === 0;
        this.noSelectionTarget.classList.toggle("d-none", failed || !nothingSelected);
        this.emptyTarget.classList.toggle("d-none", hasData || failed || nothingSelected);
        this.chartContainerTarget.classList.toggle("d-none", !hasData);
        if (!hasData) {
            return;
        }

        const {Chart} = await import("chart.js/auto");
        if (!this._connected || renderId !== this._renderId) {
            //The page was left or something else was selected, while the library was loaded
            return;
        }
        const options = this._chartOptions(axes);

        if (this._chart) {
            this._chart.data.datasets = datasets;
            this._chart.options = options;
            this._chart.update();
            return;
        }

        this._chart = new Chart(this.canvasTarget, {
            type: "line",
            data: {datasets},
            options,
        });
    }

    /**
     * Creates the datasets of the selected groups, and one y axis per unit.
     */
    _buildDatasets(groups) {
        const axes = new Map();
        const datasets = [];

        groups.forEach((group) => {
            if (!axes.has(group.unit)) {
                axes.set(group.unit, {id: "y" + axes.size, unit: group.unit, labels: []});
            }
            const axis = axes.get(group.unit);
            axis.labels.push(group.label);

            const combine = this._view.combine && group.aggregation !== null && group.series.length > 1;
            const lines = combine ? this._combinedLines(group) : group.series.map((series) => this._seriesLine(group, series));

            lines.forEach((line, lineIndex) => {
                const color = this._lineColor(group, lineIndex);
                datasets.push({
                    label: line.label,
                    data: line.data,
                    unit: group.unit,
                    yAxisID: axis.id,
                    borderColor: color,
                    backgroundColor: color,
                    borderDash: DASHES[this._groupIndex(group) % DASHES.length],
                    stepped: this._view.lineStyle === "stepped" ? "after" : false,
                    pointRadius: line.data.length > 60 ? 0 : 2,
                    pointHitRadius: 6,
                    spanGaps: false,
                });
            });
        });

        return {datasets, axes: [...axes.values()]};
    }

    _seriesLine(group, series) {
        return {
            label: group.metric === "parameter" || series.label === group.label ? series.label : group.label + ": " + series.label,
            data: this._seriesPoints(group, series),
        };
    }

    /**
     * Returns one line for all suppliers. The prices at different quantities can not be compared, so there is one line for
     * each quantity (the variant of a series).
     */
    _combinedLines(group) {
        const variants = new Map();
        for (const series of group.series) {
            variants.set(series.variant, [...(variants.get(series.variant) ?? []), series]);
        }
        const suffix = " (" + (group.aggregation === "sum" ? this.labelsValue.combined_sum : this.labelsValue.combined_min) + ")";

        return [...variants]
            .sort(([a], [b]) => parseFloat(a) - parseFloat(b))
            .map(([variant, series]) => series.length === 1
                ? this._seriesLine(group, series[0])
                : {label: group.label + (variant !== "" ? " @ " + variant : "") + suffix, data: this._combine(group, series)});
    }

    /**
     * Returns the points of one series. A value which is valid until the next one is continued to the end of the range,
     * a snapshot only for a few days.
     */
    _seriesPoints(group, series) {
        const points = [];
        const start = this._range.from;
        const end = this._range.to;
        let previous = null;

        for (const [day, value] of series.points) {
            //When the value was retrieved, even if it is shown from the start of the range on
            const retrieved = Date.parse(day + "T00:00:00Z");
            let x = retrieved;
            if (start !== null && x < start) {
                //The value before the range is the value at its start
                if (group.sampled && x <= start - MAX_SNAPSHOT_AGE_MS) {
                    continue;
                }
                x = start;
            }
            if (group.sampled && previous !== null && previous.y !== null && x - previous.retrieved > MAX_SNAPSHOT_AGE_MS) {
                //The snapshot is too old to be shown until the next one
                points.push({x: previous.retrieved + MAX_SNAPSHOT_AGE_MS, y: null});
            }
            previous = {x, y: value, retrieved};
            points.push(previous);
        }

        if (previous !== null && previous.y !== null && previous.x < end) {
            const validUntil = group.sampled ? Math.min(end, previous.retrieved + DAY_MS) : end;
            if (validUntil > previous.x) {
                points.push({x: validUntil, y: previous.y});
            }
        }

        return points;
    }

    /**
     * Combines the given series of a group into one: on each day, the sum (of the stock) or the lowest value (of the lead
     * time or price) of the values valid on that day.
     */
    _combine(group, series) {
        const seriesPoints = series.map((single) => this._seriesPoints(group, single)).filter((points) => points.length > 0);
        const days = [...new Set(seriesPoints.flatMap((points) => {
            const last = points[points.length - 1].x;

            //Also right after the end of a series, as its value is not part of the combined one anymore (which has a gap
            //there, if no other series has a value)
            return [...points.map((point) => point.x), ...(last < this._range.to ? [last + 1] : [])];
        }))].sort((a, b) => a - b);

        return days.map((x) => {
            const values = [];
            for (const points of seriesPoints) {
                //The last point of the series at or before this day
                let value = null;
                for (const point of points) {
                    if (point.x > x) {
                        break;
                    }
                    value = point.y;
                }
                if (value !== null && x <= points[points.length - 1].x) {
                    values.push(value);
                }
            }
            if (values.length === 0) {
                return {x, y: null};
            }

            return {x, y: group.aggregation === "sum" ? values.reduce((a, b) => a + b, 0) : Math.min(...values)};
        });
    }

    _chartOptions(axes) {
        const style = getComputedStyle(this.element);
        const textColor = style.getPropertyValue("--bs-body-color").trim() || "#666";
        const gridColor = style.getPropertyValue("--bs-border-color-translucent").trim() || "rgba(0, 0, 0, 0.1)";
        const locale = document.documentElement.lang || undefined;

        const dateFormat = new Intl.DateTimeFormat(locale, {day: "2-digit", month: "short", year: "numeric", timeZone: "UTC"});
        const numberFormat = new Intl.NumberFormat(locale, {maximumFractionDigits: 4});

        const scales = {
            x: {
                type: "linear",
                //Exactly the selected range, otherwise chart.js extends the axis to "nice" values
                ...this._xRange(),
                ticks: {
                    color: textColor,
                    maxRotation: 0,
                    autoSkipPadding: 20,
                    //Keep the labels of the first and last tick inside the chart, otherwise they are cut off
                    align: "inner",
                    callback: (value) => dateFormat.format(new Date(value)),
                },
                grid: {color: gridColor},
            },
        };
        axes.forEach((axis, index) => {
            scales[axis.id] = {
                type: "linear",
                position: index % 2 === 0 ? "left" : "right",
                beginAtZero: true,
                title: {display: true, text: axis.unit !== "" ? axis.unit : [...new Set(axis.labels)].join(", "), color: textColor},
                ticks: {color: textColor, callback: (value) => numberFormat.format(value)},
                grid: index === 0 ? {color: gridColor} : {drawOnChartArea: false},
            };
        });

        return {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            parsing: false,
            interaction: {mode: "nearest", axis: "x", intersect: false},
            color: textColor,
            scales,
            plugins: {
                legend: {labels: {color: textColor}},
                tooltip: {
                    callbacks: {
                        title: (items) => items.length > 0 ? dateFormat.format(new Date(items[0].parsed.x)) : "",
                        label: (item) => item.dataset.label + ": " + numberFormat.format(item.parsed.y)
                            + (item.dataset.unit ? " " + item.dataset.unit : ""),
                    },
                },
            },
        };
    }

    _xRange() {
        if (this._range.from !== null) {
            return {min: this._range.from, max: this._range.to};
        }
        //The whole history: from the first value on
        const days = this._groups.flatMap((group) => group.series.flatMap((series) => series.points.map(([day]) => Date.parse(day + "T00:00:00Z"))));

        return {min: days.length > 0 ? Math.min(...days) : undefined, max: this._range.to};
    }
}
