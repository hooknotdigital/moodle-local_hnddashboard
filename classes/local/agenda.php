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
 * One list of everything that is coming up.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Merges deadlines, live classes, checklist items and closing questionnaires into date order.
 */
final class agenda {
    /** Rows shown before "Show more". */
    private const VISIBLE = 5;

    /**
     * Build the card.
     *
     * @param array $actions Calendar actions, with any overdue ones first.
     * @param array $meetings Zoom and BigBlueButton classes.
     * @param array|null $checklist Next dated checklist item, or null.
     * @param array $questionnaires Open questionnaires.
     * @param period $period Chosen period.
     * @return array
     */
    public static function card(
        array $actions,
        array $meetings,
        ?array $checklist,
        array $questionnaires,
        period $period
    ): array {
        $rows = [];
        foreach ($actions as $action) {
            $rows[] = self::row($action['sorttime'], $action, $period);
        }
        foreach ($meetings as $meeting) {
            $rows[] = self::row($meeting['start'], $meeting + ['kind' => $meeting['source']], $period);
        }
        if ($checklist && $checklist['due'] > 0) {
            $rows[] = self::row($checklist['due'], $checklist + [
                'kind' => $checklist['checklist'],
                'allday' => true,
            ], $period);
        }
        foreach ($questionnaires as $questionnaire) {
            if ($questionnaire['closes'] > 0) {
                $rows[] = self::row($questionnaire['closes'], $questionnaire + [
                    'kind' => get_string('questionnairecloses', 'local_hnddashboard'),
                ], $period);
            }
        }
        $rows = array_filter($rows, static fn(array $row): bool => $row['sort'] <= $period->until);
        usort($rows, static fn(array $a, array $b): int => [$a['sort'], $a['name']] <=> [$b['sort'], $b['name']]);
        return ['window' => $period->next_label()] + row::split($rows, self::VISIBLE);
    }

    /**
     * Turn one source record into a dated row.
     *
     * @param int $time When it is due or starts.
     * @param array $source Source fields: name, url, course, and optionally kind, allday, live, joinable and register links.
     * @param period $period Chosen period, for the current time and time zone.
     * @return array
     */
    private static function row(int $time, array $source, period $period): array {
        $zone = $period->zone->getName();
        $clock = empty($source['allday']) ? userdate($time, get_string('strftimetime24', 'langconfig'), $zone) : '';
        return ['sort' => $time] + row::make(self::label($source, $time, $period) + [
            'name' => $source['name'],
            'url' => $source['url'],
            'meta' => [$clock, $source['kind'] ?? '', $source['course']],
            'day' => userdate($time, '%d', $zone),
            'month' => userdate($time, '%b', $zone),
            'date' => userdate($time, get_string('strftimedaydate', 'langconfig'), $zone),
            'registerurl' => $source['registerurl'] ?? '',
            'registerlabel' => $source['registerlabel'] ?? '',
        ]);
    }

    /**
     * Label one source record: the state of a class that has opened, or how soon something is.
     *
     * @param array $source Source fields, with a status when the record is live, waiting or joinable.
     * @param int $time When it is due or starts.
     * @param period $period Chosen period, for the current time and time zone.
     * @return array
     */
    public static function label(array $source, int $time, period $period): array {
        if (!empty($source['live'])) {
            return ['chip' => $source['status'], 'tone' => 'ok'];
        }
        if (!empty($source['waiting']) || !empty($source['joinable'])) {
            return ['chip' => $source['status'], 'tone' => 'info'];
        }
        return self::when($time, $period, !empty($source['allday']));
    }

    /**
     * Say how soon something is, in words and as a colour.
     *
     * @param int $time When it is due or starts.
     * @param period $period Chosen period, for the current time and time zone.
     * @param bool $allday Whether it has a date only, so it is not late until that day is over.
     * @return array
     */
    public static function when(int $time, period $period, bool $allday = false): array {
        // Midday exists on every date. Midnight does not where the clocks change at that hour.
        $midday = static fn(int $stamp): \DateTimeImmutable => (new \DateTimeImmutable('@' . $stamp))
            ->setTimezone($period->zone)->setTime(12, 0);
        $days = (int)$midday($period->now)->diff($midday($time))->format('%r%a');
        if ($allday ? $days < 0 : $time < $period->now) {
            return ['chip' => get_string('overdue', 'local_hnddashboard'), 'tone' => 'danger'];
        }
        return match ($days) {
            0 => ['chip' => get_string('today', 'calendar'), 'tone' => 'warn'],
            1 => ['chip' => get_string('tomorrow', 'calendar'), 'tone' => 'info'],
            default => ['chip' => get_string('indays', 'local_hnddashboard', $days), 'tone' => 'neutral'],
        };
    }
}
