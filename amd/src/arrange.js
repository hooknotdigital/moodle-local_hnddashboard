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
 * Moves dashboard cards by dragging or with the arrow buttons, and saves the order.
 *
 * The other buttons, and the arrows when this script does not run, submit a form.
 *
 * @module     local_hnddashboard/arrange
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchMany} from 'core/ajax';
import Notification from 'core/notification';
import Pending from 'core/pending';
import {getString} from 'core/str';

/** @var {number} Distance from the top or bottom of the screen, in pixels, where dragging scrolls the page. */
const EDGE = 90;

/** @var {number} Furthest the page scrolls in one step while dragging, in pixels. */
const SPEED = 14;

/**
 * Cards in page order.
 *
 * @param {HTMLElement} grid Card grid.
 * @returns {HTMLElement[]}
 */
const slots = grid => [...grid.querySelectorAll(':scope > [data-hnd-card]')];

/**
 * Put a card in another place. The others move around it, so it keeps the keyboard focus and the pointer.
 *
 * @param {HTMLElement} grid Card grid.
 * @param {HTMLElement} card Card to move.
 * @param {number} place New place, counted from zero.
 */
const place = (grid, card, place) => {
    const others = slots(grid).filter(slot => slot !== card);
    card.before(...others.slice(0, place));
    card.after(...others.slice(place));
};

/**
 * The element that scrolls the page. Boost scrolls a box inside the page in some versions.
 *
 * @param {HTMLElement} element Element on the page.
 * @returns {HTMLElement}
 */
const scroller = element => {
    for (let box = element.parentElement; box && box !== document.body; box = box.parentElement) {
        if (/auto|scroll/.test(getComputedStyle(box).overflowY) && box.scrollHeight > box.clientHeight) {
            return box;
        }
    }
    return document.scrollingElement;
};

/** Make the cards of the arranging page movable. */
export const init = () => {
    const grid = document.querySelector('[data-hnd-arrange]:not([data-arrange-ready])');
    if (!grid) {
        return;
    }
    grid.dataset.arrangeReady = '1';
    const bar = document.getElementById('hnd-arrange');
    let saving = Promise.resolve();

    const keys = () => slots(grid).map(slot => slot.dataset.hndCard);

    // Mark the ends, say where the card is now and save. Saves wait for each other, so the last one wins.
    const moved = card => {
        const cards = slots(grid);
        cards.forEach((slot, index) => {
            slot.querySelector('[data-hnd-move="-1"]').setAttribute('aria-disabled', index === 0);
            slot.querySelector('[data-hnd-move="1"]').setAttribute('aria-disabled', index === cards.length - 1);
        });
        bar.querySelector('[value="reset"]').hidden = false;
        const pending = new Pending('local_hnddashboard/arrange:save');
        const request = {
            methodname: 'local_hnddashboard_save_order',
            args: {view: grid.dataset.hndArrange, cards: keys()},
        };
        const position = {
            name: card.querySelector('.hnd-tools > strong').textContent,
            place: cards.indexOf(card) + 1,
            total: cards.length,
        };
        saving = saving
            .then(() => fetchMany([request])[0])
            .then(() => getString('arrangeposition', 'local_hnddashboard', position))
            .then(text => {
                bar.querySelector('[data-hnd-status]').textContent = text;
                return text;
            })
            .catch(Notification.exception)
            .then(() => pending.resolve());
    };

    grid.addEventListener('click', event => {
        const button = event.target.closest('[data-hnd-move]');
        if (!button) {
            return;
        }
        event.preventDefault();
        const card = button.closest('[data-hnd-card]');
        const from = slots(grid).indexOf(card);
        const to = from + Number(button.dataset.hndMove);
        if (to < 0 || to >= slots(grid).length) {
            return;
        }
        place(grid, card, to);
        card.scrollIntoView({block: 'nearest'});
        moved(card);
    });

    grid.querySelectorAll('[data-hnd-handle]').forEach(handle => {
        handle.hidden = false;
        handle.addEventListener('pointerdown', event => {
            if (event.button !== 0) {
                return;
            }
            event.preventDefault();
            const card = handle.closest('[data-hnd-card]');
            const start = slots(grid).indexOf(card);
            const box = scroller(grid);
            const stop = new AbortController();
            let pointer = event;
            let over = null;
            let frame = 0;

            const follow = () => {
                const target = document.elementFromPoint(pointer.clientX, pointer.clientY)?.closest('[data-hnd-card]');
                // After a swap the pointer can still be over the same card. Wait until it has left, or the two keep swapping.
                if (target === over) {
                    return;
                }
                over = target;
                if (target && target !== card && grid.contains(target)) {
                    place(grid, card, slots(grid).indexOf(target));
                }
            };
            const scroll = () => {
                const below = pointer.clientY - (window.innerHeight - EDGE);
                const above = EDGE - pointer.clientY;
                const reach = Math.min(1, Math.max(below, above, 0) / EDGE);
                if (reach) {
                    box.scrollBy(0, (below > 0 ? SPEED : -SPEED) * reach);
                    follow();
                }
                frame = requestAnimationFrame(scroll);
            };
            const finish = keep => {
                stop.abort();
                cancelAnimationFrame(frame);
                card.removeAttribute('data-hnd-dragging');
                if (!keep) {
                    place(grid, card, start);
                } else if (slots(grid).indexOf(card) !== start) {
                    moved(card);
                }
            };
            const listen = (target, type, listener) => target.addEventListener(type, listener, {signal: stop.signal});

            handle.setPointerCapture(event.pointerId);
            card.setAttribute('data-hnd-dragging', '');
            listen(handle, 'pointermove', move => {
                pointer = move;
                follow();
            });
            listen(handle, 'pointerup', () => finish(true));
            listen(handle, 'pointercancel', () => finish(false));
            listen(document, 'keydown', key => {
                if (key.key === 'Escape') {
                    finish(false);
                }
            });
            frame = requestAnimationFrame(scroll);
        });
    });
};
