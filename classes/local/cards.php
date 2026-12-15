<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Puts the prepared cards in the order of a layout.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Turns the data of a page into an ordered list of cards for the template.
 */
final class cards {
    /** Page data that belongs to each card. */
    private const FIELDS = [
        'priority' => ['priority'],
        'actions' => ['agenda'],
        'completionchart' => ['completionchart'],
        'grading' => ['showgrading', 'gradinglist'],
        'courses' => ['showcourses', 'courselist', 'courseswindow', 'previouscourses', 'nextcourses', 'allcoursesurl'],
        'updates' => ['updates'],
        'extras' => ['extras'],
        'signins' => ['signins'],
        'health' => ['health'],
        'integrations' => ['showintegrations', 'integrations'],
    ];

    /** Rows of a section's own card shown before "Show more". */
    private const VISIBLE = 5;

    /**
     * Build the list of cards.
     *
     * @param array $data Page data from dashboard::for_user().
     * @param layout $layout Layout of the page.
     * @param bool $editing Whether the person is arranging the cards.
     * @return array Page data with a 'cards' list in place of the separate cards.
     */
    public static function arrange(array $data, layout $layout, bool $editing): array {
        $cards = [];
        $shown = $layout->shown();
        foreach ($shown as $place => $key) {
            $card = $layout->is_section($key)
                ? self::section($data['sections'][$key] ?? [])
                : array_intersect_key($data, array_flip(self::FIELDS[$key]));
            // The first of the fields decides whether there is anything to show.
            $filled = $layout->is_section($key) ? (bool)$card : !empty($data[self::FIELDS[$key][0]]);
            if ($editing) {
                $cards[] = ($filled ? $card : []) + [
                    'cardkey' => $key,
                    'cardname' => layout::name($key),
                    'cardempty' => !$filled,
                    'cardwide' => $key === 'priority',
                    'cardfirst' => $place === 0,
                    'cardlast' => $place === count($shown) - 1,
                    'cardjoin' => $layout->is_section($key) && $layout->wants('extras'),
                    'cardgrouped' => $key === 'extras' ? self::names(array_column($data['extras']['sections'] ?? [], 'key')) : [],
                ];
            } else if ($filled) {
                $cards[] = $card;
            }
        }
        // A card finds its data in its own entry only. Otherwise every entry would show every card.
        $data = array_diff_key($data, array_flip(array_merge(['sections'], ...array_values(self::FIELDS))));
        return $data + [
            'cards' => $cards,
            // Say how to bring cards back, but only to someone who has hidden them.
            'nocards' => !$cards && !$editing && $layout->hidden(),
            'arranging' => $editing,
            'canarrange' => layout::allowed(),
            'arrangeurl' => self::url($layout->view, true),
            'doneurl' => self::url($layout->view, false),
            'hiddencards' => self::names($layout->hidden()),
            'hashidden' => (bool)$layout->hidden(),
            'changed' => $layout->changed(),
        ];
    }

    /**
     * Address of a page, for reading or for arranging.
     *
     * @param string $view Page key.
     * @param bool $editing Whether to open it for arranging.
     * @return string
     */
    public static function url(string $view, bool $editing): string {
        return (new \core\url('/local/hnddashboard/index.php', ['view' => $view] + ($editing ? ['edit' => 1] : [])))->out(false);
    }

    /**
     * One optional section as a card of its own.
     *
     * @param array $section Section from the extras class.
     * @return array
     */
    private static function section(array $section): array {
        return $section ? ['single' => array_merge($section, row::split($section['rows'], self::VISIBLE))] : [];
    }

    /**
     * Keys with their names, for a list of buttons.
     *
     * @param string[] $keys Card keys.
     * @return array
     */
    private static function names(array $keys): array {
        return array_map(static fn(string $key): array => ['key' => $key, 'name' => layout::name($key)], $keys);
    }
}
