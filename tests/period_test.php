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
 * Tests for the chosen time period.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\period;

#[\PHPUnit\Framework\Attributes\CoversClass(period::class)]
/**
 * Verify the limits of each period and that every person keeps their own choice.
 *
 * @covers \local_hnddashboard\local\period
 */
final class period_test extends \advanced_testcase {
    public function test_periods_start_at_midnight_and_end_after_whole_days(): void {
        $zone = new \DateTimeZone('America/New_York');
        $now = (new \DateTimeImmutable('2026-11-06 10:30', $zone))->getTimestamp();
        foreach (
            ['day' => ['2026-11-06', 1, 1], 'week' => ['2026-10-31', 7, 7],
                'fortnight' => ['2026-10-24', 14, 14], 'month' => ['2026-10-10', 28, 4]] as $key => [$since, $days, $bars]
        ) {
            $period = new period($key, $now, $zone);
            $this->assertSame((new \DateTimeImmutable($since, $zone))->getTimestamp(), $period->since, $key);
            $this->assertSame($now + $days * DAYSECS, $period->until, $key);
            $this->assertCount($days, $period->days(), $key);
            $buckets = $period->buckets();
            $this->assertCount($bars, $buckets, $key);
            $this->assertSame($period->since, $buckets[0]['start'], $key);
            $this->assertSame((new \DateTimeImmutable('2026-11-07', $zone))->getTimestamp(), $buckets[$bars - 1]['end'], $key);
            // No gap or overlap between bars, including the week when the clocks change.
            foreach (array_slice($buckets, 1) as $i => $bucket) {
                $this->assertSame($buckets[$i]['end'], $bucket['start'], $key);
            }
        }
        $this->assertSame('10 October to 16 October', (new period('month', $now, $zone))->buckets()[0]['name']);
        $this->expectException(\coding_exception::class);
        new period('year', $now, $zone);
    }

    public function test_a_day_that_has_no_midnight_starts_when_its_clock_does(): void {
        $zone = new \DateTimeZone('America/Santiago');
        $at = static fn(string $time): int => (new \DateTimeImmutable($time, $zone))->getTimestamp();
        $period = new period('week', $at('2026-09-08 10:00'), $zone);
        $starts = array_map(static fn(\DateTimeImmutable $day): string => $day->format('m-d H:i'), $period->days());
        $this->assertSame(
            ['09-02 00:00', '09-03 00:00', '09-04 00:00', '09-05 00:00', '09-06 01:00', '09-07 00:00', '09-08 00:00'],
            $starts
        );
        $this->assertSame($at('2026-09-08 00:00'), $period->today());
        $buckets = $period->buckets();
        foreach (array_slice($buckets, 1) as $i => $bucket) {
            $this->assertSame($buckets[$i]['end'], $bucket['start']);
        }
    }

    public function test_each_person_starts_with_a_week_and_keeps_their_last_choice(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        [$first, $second] = [$gen->create_user(), $gen->create_user()];
        $chosen = static fn(): string => array_column(dashboard::for_user('')['periods'], 'key', 'pressed')['true'];
        $this->setUser($first);
        $this->assertSame('week', $chosen());
        period::save('month');
        $this->assertSame('month', $chosen());
        period::save('decade');
        $this->assertSame('month', $chosen());
        $this->setUser($second);
        $this->assertSame('week', $chosen());
        // A stored value that is no longer offered falls back to the default.
        set_user_preference(period::PREFERENCE, 'decade');
        $this->assertSame('week', $chosen());
    }
}
