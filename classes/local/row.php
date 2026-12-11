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
 * List rows shared by the dashboard cards.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Builds rows for the row template and splits long lists into a short list and the rest.
 */
final class row {
    /** Every field the row template reads, so that a missing one never falls back to the card around it. */
    private const FIELDS = [
        'name' => '', 'url' => '', 'meta' => '', 'chip' => '', 'tone' => 'neutral', 'isnew' => false,
        'day' => '', 'month' => '', 'date' => '', 'registerurl' => '', 'registerlabel' => '',
    ];

    /**
     * Build one row.
     *
     * @param array $fields Any of the keys in self::FIELDS. 'meta' is a list of texts; empty ones are dropped.
     * @return array
     */
    public static function make(array $fields): array {
        $fields['meta'] = implode(' · ', array_filter(
            $fields['meta'] ?? [],
            static fn(?string $text): bool => (string)$text !== ''
        ));
        return array_merge(self::FIELDS, array_intersect_key($fields, self::FIELDS));
    }

    /**
     * Show the first rows and put the others behind a "Show more" line.
     *
     * @param array $rows Template rows.
     * @param int $visible Number of rows to show straight away.
     * @return array
     */
    public static function split(array $rows, int $visible): array {
        // A single hidden row takes as much room as the line that would reveal it.
        if (count($rows) <= $visible + 1) {
            $visible = count($rows);
        }
        $more = array_slice($rows, $visible);
        return [
            'rows' => array_slice($rows, 0, $visible),
            'more' => $more,
            'hasmore' => (bool)$more,
            'morelabel' => get_string('showmore', 'local_hnddashboard', count($more)),
        ];
    }
}
