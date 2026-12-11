// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <https://www.gnu.org/licenses/>.

/**
 * Sign-in chart drawn from its accessible data table.
 *
 * @module     local_hnddashboard/signins
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import Chart from 'core/chartjs';

/** Render the chart after the table is available. Keep the table open if the chart cannot load. */
export const init = () => {
    const root = document.querySelector('[data-hnd-signins]');
    if (!root || root.dataset.ready) {
        return;
    }
    const canvas = root.querySelector('canvas');
    const output = root.querySelector('[role="status"]');
    const table = root.querySelector('table');
    const headings = [...table.tHead.rows[0].cells].map(cell => cell.textContent.trim());
    const days = [...table.tBodies[0].rows].map(row => ({
        label: row.dataset.shortdate,
        date: row.cells[0].textContent.trim(),
        values: row.cells.length === 5 ? [...row.cells].slice(1).map(cell => Number(cell.textContent)) : null,
        unavailable: row.cells[1].textContent.trim(),
    }));
    const series = [
        {token: 'chart-line', dash: [2, 3], shape: 'circle'},
        {token: 'student-line', dash: [], shape: 'triangle'},
        {token: 'teacher-line', dash: [7, 3], shape: 'rectRot'},
    ];
    const styles = getComputedStyle(root);
    const colour = key => styles.getPropertyValue('--hnd-' + key).trim();
    canvas.parentElement.hidden = false;
    const chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels: days.map(day => day.label),
            datasets: series.map(({token, dash, shape}, index) => ({
                label: headings[index + 1],
                data: days.map(day => day.values?.[index] ?? null),
                borderColor: colour(token), backgroundColor: colour(token),
                borderDash: dash, borderWidth: 2, spanGaps: false,
                pointStyle: shape, pointRadius: days.length > 7 ? 2 : 4,
            })),
        },
        options: {
            responsive: true, maintainAspectRatio: false, animation: false, events: [],
            scales: {
                x: {grid: {display: false}, ticks: {maxRotation: 0, autoSkipPadding: 12}},
                y: {beginAtZero: true, ticks: {precision: 0}},
            },
            plugins: {
                legend: {position: 'bottom', labels: {usePointStyle: true, boxHeight: 7}},
                tooltip: {callbacks: {
                    title: items => days[items[0].dataIndex].date,
                    footer: items => headings[4] + ': ' + days[items[0].dataIndex].values[3],
                }},
            },
        },
    });
    const applyTheme = () => {
        series.forEach(({token}, index) => {
            chart.data.datasets[index].borderColor = chart.data.datasets[index].backgroundColor = colour(token);
        });
        const ink = styles.color;
        const {scales: {x, y}, plugins: {legend, tooltip}} = chart.options;
        for (const text of [legend.labels, x.ticks, y.ticks]) {
            text.color = ink;
            text.font = {family: styles.fontFamily};
        }
        tooltip.titleFont = {family: styles.fontFamily, weight: 'bold'};
        tooltip.bodyFont = tooltip.footerFont = {family: styles.fontFamily};
        chart.options.scales.y.grid.color = colour('border');
        chart.update('none');
    };
    applyTheme();
    new MutationObserver(applyTheme).observe(document.documentElement, {
        attributes: true, attributeFilter: ['class', 'data-bs-theme'],
    });
    const details = root.querySelector('details');
    if (!details.contains(document.activeElement)) {
        details.open = false;
    }
    root.dataset.ready = '1';
    let selected = -1;
    const select = index => {
        if (selected === index) {
            return;
        }
        selected = index;
        const day = days[index];
        const active = day?.values ? series.map((unused, datasetIndex) => ({datasetIndex, index})) : [];
        chart.setActiveElements(active);
        chart.tooltip.setActiveElements(active, {
            x: day ? chart.scales.x.getPixelForValue(index) : 0,
            y: active.length ? chart.getDatasetMeta(0).data[index].y : 0,
        });
        chart.update('none');
        if (day) {
            const values = day.values?.map((value, i) => headings[i + 1] + ' ' + value) ?? [day.unavailable];
            output.textContent = [day.date, ...values].join(' · ');
        } else {
            output.textContent = '';
        }
    };
    const fromPointer = event => {
        const rect = canvas.getBoundingClientRect();
        const x = (event.clientX - rect.left) * chart.width / rect.width;
        const y = (event.clientY - rect.top) * chart.height / rect.height;
        const {left, right, top, bottom} = chart.chartArea;
        select(x < left - 1 || x > right + 1 || y < top - 1 || y > bottom + 1 ? -1 : chart.scales.x.getValueForPixel(x));
    };
    canvas.addEventListener('pointermove', fromPointer);
    canvas.addEventListener('click', fromPointer);
    canvas.addEventListener('pointerleave', event => {
        if (event.pointerType !== 'touch' && document.activeElement !== canvas) {
            select(-1);
        }
    });
    canvas.addEventListener('focus', () => select(days.length - 1));
    canvas.addEventListener('blur', () => select(-1));
    canvas.addEventListener('keydown', event => {
        const next = {ArrowLeft: selected - 1, ArrowRight: selected + 1, Home: 0, End: days.length - 1};
        if (Object.hasOwn(next, event.key)) {
            event.preventDefault();
            select(Math.max(0, Math.min(days.length - 1, next[event.key])));
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            select(-1);
        }
    });
    document.addEventListener('pointerdown', event => {
        if (!canvas.contains(event.target)) {
            select(-1);
        }
    });
};
