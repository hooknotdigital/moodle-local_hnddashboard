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
 * Live preview of unsaved native Moodle colour settings.
 *
 * @module     local_hnddashboard/appearance
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const hex = /^#[a-f0-9]{6}$/i;

/**
 * Convert a computed CSS colour, including color-mix, to linear-light luminance.
 * @param {CanvasRenderingContext2D} ctx
 * @param {string} colour
 * @param {string} background The opaque base used to composite translucent theme colours.
 * @returns {number}
 */
const luminance = (ctx, colour, background) => {
    ctx.fillStyle = background;
    ctx.fillRect(0, 0, 1, 1);
    ctx.fillStyle = colour;
    ctx.fillRect(0, 0, 1, 1);
    const values = ctx.getImageData(0, 0, 1, 1).data.slice(0, 3);
    return Array.from(values).reduce((sum, channel, index) => {
        const c = channel / 255;
        const linear = c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
        return sum + linear * [0.2126, 0.7152, 0.0722][index];
    }, 0);
};

/** Connect native colour inputs to the named Moodle fields, including in admin search results. */
export const initPickers = () => {
    document.querySelectorAll('[data-hnd-picker]:not([data-ready])').forEach(wrapper => {
        wrapper.dataset.ready = '1';
        const text = wrapper.querySelector('input[type="text"]');
        const picker = wrapper.querySelector('input[type="color"]');
        picker.hidden = false;
        const pick = () => {
            text.value = picker.value;
            text.dispatchEvent(new Event('input', {bubbles: true}));
        };
        picker.addEventListener('input', pick);
        picker.addEventListener('change', pick);
        text.addEventListener('input', () => {
            if (hex.test(text.value.trim())) {
                picker.value = text.value.trim();
            }
        });
    });
};

/** Mount the sample when the settings page or admin search contains this section. */
export const init = () => {
    const root = document.querySelector('[data-hnd-preview]');
    const form = root?.closest('form');
    const field = (key) => form?.elements.namedItem('s_local_hnddashboard_' + key);
    if (!field('colourmode') || !root || root.dataset.ready) {
        return;
    }
    root.dataset.ready = '1';
    const sample = root.querySelector('.hnd-workspace');
    const role = root.querySelector('[data-preview-role]');
    const colours = JSON.parse(root.dataset.colours);
    const rolecolours = JSON.parse(root.dataset.rolecolours);
    const probe = document.createElement('span');
    probe.hidden = true;
    sample.append(probe);
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 1;
    const ctx = canvas.getContext('2d', {willReadFrequently: true});
    const pairs = [
        ['bannertext', 'gradientstart'], ['bannertext', 'gradientend'],
        ['bannerlabel', 'gradientstart'], ['bannerlabel', 'gradientend'],
        ['maintext', 'cardbg'], ['mutedtext', 'cardbg'], ['link', 'cardbg'],
        ['buttontext', 'buttonbg'], ['focus', 'cardbg', 3],
        ['chartline', 'cardbg', 3], ['studentline', 'cardbg', 3], ['teacherline', 'cardbg', 3],
    ];
    const refresh = () => {
        const mode = field('colourmode').value;
        sample.dataset.hndMode = mode;
        sample.dataset.hndRole = role.value;
        root.querySelector('[data-preview-title]').textContent = role.selectedOptions[0].textContent;
        Object.entries(colours).forEach(([key, property]) => {
            const specific = rolecolours.includes(key) ? field(role.value + key)?.value.trim() : '';
            const value = hex.test(specific) ? specific : field(key)?.value.trim();
            const token = '--hnd-' + property;
            if (mode === 'custom' && hex.test(value)) {
                sample.style.setProperty(token, value);
            } else {
                sample.style.removeProperty(token);
            }
        });
        root.querySelectorAll('[data-preview-line]').forEach(line => {
            line.hidden = !sample.style.getPropertyValue('--hnd-' + colours[line.dataset.previewLine]);
        });
        if (!ctx) {
            return;
        }
        const base = getComputedStyle(sample).backgroundColor;
        const resolved = (key) => {
            probe.style.color = 'var(--hnd-' + colours[key] + ')';
            return getComputedStyle(probe).color;
        };
        const warnings = new Set();
        pairs.forEach(([foreground, background, minimum = 4.5]) => {
            const unset = foreground.endsWith('line') && !sample.style.getPropertyValue('--hnd-' + colours[foreground]);
            // The theme's own buttons choose their text colour.
            const themed = foreground === 'buttontext' && mode === 'theme';
            if (!field(foreground) || unset || themed) {
                return;
            }
            const bg = resolved(background);
            const a = luminance(ctx, resolved(foreground), bg);
            const b = luminance(ctx, bg, base);
            const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
            if (ratio < minimum) {
                const label = field(foreground).labels[0]?.textContent.trim() || foreground;
                warnings.add(label);
            }
        });
        root.querySelector('.hnd-preview-warning').textContent = warnings.size ?
            root.querySelector('[data-warning-label]').textContent + ' · ' + [...warnings].join(', ') : '';
    };
    root.hidden = false;
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    const observer = new MutationObserver(refresh);
    observer.observe(document.documentElement, {attributes: true, attributeFilter: ['class', 'data-bs-theme']});
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', refresh);
    refresh();
};
