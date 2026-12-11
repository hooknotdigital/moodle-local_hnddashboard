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
 * Closes the gaps that short cards leave in the two-column dashboard layout.
 *
 * Cards keep their order in the page. Without this script they sit in plain rows.
 *
 * @module     local_hnddashboard/cards
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @var {number} Height of one grid row in pixels, as set in styles.css. */
const ROW = 4;

/** Pack each card grid once, and again whenever a card or the page changes size. */
export const init = () => {
    document.querySelectorAll('[data-hnd-cards]:not([data-ready])').forEach(grid => {
        grid.dataset.ready = '1';
        if (!window.ResizeObserver) {
            return;
        }
        const cards = [...grid.children];
        const pack = () => {
            const style = getComputedStyle(grid);
            const columns = style.gridTemplateColumns.split(' ').filter(width => parseFloat(width) > 0);
            const packed = columns.length > 1;
            const gap = parseFloat(style.columnGap) || 0;
            const heights = cards.map(card => card.getBoundingClientRect().height);
            grid.toggleAttribute('data-hnd-packed', packed);
            cards.forEach((card, index) => {
                card.style.gridRowEnd = packed ? `span ${Math.ceil((heights[index] + gap) / ROW)}` : '';
            });
        };
        const observer = new ResizeObserver(pack);
        [grid, ...cards].forEach(element => observer.observe(element));
        pack();
    });
};
