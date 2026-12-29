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
 * The time period a person has chosen for their dashboard.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * One choice of day, week, two weeks or month, shared by every card that depends on time.
 *
 * Looking back, a period is made of whole calendar days and ends today. Looking ahead, it starts now.
 * A month is four weeks, so every weekday appears the same number of times.
 */
final class period {
    /** User preference that stores the last choice. */
    public const PREFERENCE = 'local_hnddashboard_period';

    /** Choice used until a person picks their own. */
    public const DEFAULT = 'week';

    /** Length of each choice in days. */
    private const DAYS = ['day' => 1, 'week' => 7, 'fortnight' => 14, 'month' => 28];

    /** @var int Length in days. */
    public readonly int $days;

    /** @var int Start of the first day when looking back. */
    public readonly int $since;

    /** @var int End of the period when looking ahead. */
    public readonly int $until;

    /** @var \DateTimeImmutable Midday today in the chosen time zone. Some dates have no midnight, because the clocks change. */
    private readonly \DateTimeImmutable $midday;

    /**
     * Work out the limits of a period.
     *
     * @param string $key One of the keys of self::DAYS.
     * @param int $now Current Unix timestamp.
     * @param \DateTimeZone $zone Time zone that decides where each day starts.
     */
    public function __construct(
        /** @var string Chosen period. */
        public readonly string $key,
        /** @var int Current Unix timestamp. */
        public readonly int $now,
        /** @var \DateTimeZone Time zone that decides where each day starts. */
        public readonly \DateTimeZone $zone
    ) {
        if (!self::valid($key)) {
            throw new \coding_exception('Unknown dashboard period: ' . $key);
        }
        $this->days = self::DAYS[$key];
        $this->midday = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(12, 0);
        $this->since = $this->day(1 - $this->days)->getTimestamp();
        $this->until = $now + $this->days * DAYSECS;
    }

    /**
     * Start of a day near today.
     *
     * @param int $offset Number of days from today, negative for the past.
     * @return \DateTimeImmutable
     */
    private function day(int $offset): \DateTimeImmutable {
        return $this->midday->modify("$offset days")->setTime(0, 0);
    }

    /**
     * Start of today.
     *
     * @return int
     */
    public function today(): int {
        return $this->day(0)->getTimestamp();
    }

    /**
     * Whether a submitted or stored value is one of the choices.
     *
     * @param string $key Candidate value.
     * @return bool
     */
    public static function valid(string $key): bool {
        return isset(self::DAYS[$key]);
    }

    /**
     * The current person's last choice, or the default.
     *
     * @return string
     */
    public static function saved(): string {
        $key = (string)get_user_preferences(self::PREFERENCE, self::DEFAULT);
        return self::valid($key) ? $key : self::DEFAULT;
    }

    /**
     * Remember the current person's choice. Anything else is ignored.
     *
     * @param string $key Submitted value.
     */
    public static function save(string $key): void {
        if (self::valid($key)) {
            set_user_preference(self::PREFERENCE, $key);
        }
    }

    /**
     * Buttons for the period control.
     *
     * @return array
     */
    public function options(): array {
        $options = [];
        foreach (array_keys(self::DAYS) as $key) {
            $options[] = [
                'key' => $key,
                'name' => get_string('period' . $key, 'local_hnddashboard'),
                'pressed' => $key === $this->key ? 'true' : 'false',
                'selected' => $key === $this->key,
            ];
        }
        return $options;
    }

    /**
     * Short label for cards that look back, such as "Last 7 days".
     *
     * @return string
     */
    public function past_label(): string {
        return get_string('past' . $this->key, 'local_hnddashboard');
    }

    /**
     * Short label for cards that look ahead, such as "Next 7 days".
     *
     * @return string
     */
    public function next_label(): string {
        return get_string('next' . $this->key, 'local_hnddashboard');
    }

    /**
     * Every day of the period, oldest first.
     *
     * @return \DateTimeImmutable[]
     */
    public function days(): array {
        $days = [];
        for ($offset = 1 - $this->days; $offset <= 0; $offset++) {
            $days[] = $this->day($offset);
        }
        return $days;
    }

    /**
     * Bars for a chart of the period: one per day, or one per week for a month.
     *
     * @return array Rows with the start and end timestamps, a full name and a short axis label.
     */
    public function buckets(): array {
        $size = $this->key === 'month' ? 7 : 1;
        $zone = $this->zone->getName();
        $full = get_string('strftimedateshort', 'langconfig');
        $axis = match ($this->key) {
            'month' => '%d %b',
            'fortnight' => '%d',
            default => '%a',
        };
        $buckets = [];
        for ($offset = 1 - $this->days; $offset <= 0; $offset += $size) {
            $first = $this->day($offset);
            $last = $this->day($offset + $size - 1);
            $name = userdate($first->getTimestamp(), $full, $zone);
            if ($size > 1) {
                $name = get_string('daterange', 'local_hnddashboard', [
                    'from' => $name,
                    'to' => userdate($last->getTimestamp(), $full, $zone),
                ]);
            }
            $buckets[] = [
                'start' => $first->getTimestamp(),
                'end' => $this->day($offset + $size)->getTimestamp(),
                'name' => $name,
                'short' => userdate($first->getTimestamp(), $axis, $zone),
            ];
        }
        return $buckets;
    }
}
