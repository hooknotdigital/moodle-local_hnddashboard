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
 * Tests for the list of what is coming up.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\agenda;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\period;
use local_hnddashboard\local\row;

#[\PHPUnit\Framework\Attributes\CoversClass(agenda::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(row::class)]
/**
 * Verify order, time labels, the chosen period and overdue work.
 *
 * @covers \local_hnddashboard\local\agenda
 * @covers \local_hnddashboard\local\row
 */
final class agenda_test extends \advanced_testcase {
    public function test_labels_follow_calendar_days_in_the_persons_time_zone(): void {
        $zone = new \DateTimeZone('Asia/Kolkata');
        $at = static fn(string $time): int => (new \DateTimeImmutable($time, $zone))->getTimestamp();
        $period = new period('week', $at('2026-12-11 22:00'), $zone);
        foreach (
            ['2026-12-11 21:59' => ['Overdue', 'danger'], '2026-12-11 23:59' => ['Today', 'warn'],
                '2026-12-12 00:00' => ['Tomorrow', 'info'], '2026-12-12 23:59' => ['Tomorrow', 'info'],
                '2026-12-13 00:00' => ['In 2 days', 'neutral']] as $time => [$chip, $tone]
        ) {
            $this->assertSame(['chip' => $chip, 'tone' => $tone], agenda::when($at($time), $period), $time);
        }
    }

    public function test_a_date_without_a_time_is_not_late_until_the_day_is_over(): void {
        $zone = new \DateTimeZone('Europe/London');
        $at = static fn(string $time): int => (new \DateTimeImmutable($time, $zone))->getTimestamp();
        $period = new period('week', $at('2026-12-11 15:00'), $zone);
        $this->assertSame('Today', agenda::when($at('2026-12-11 00:00'), $period, true)['chip']);
        $this->assertSame('Overdue', agenda::when($at('2026-12-11 00:00'), $period)['chip']);
        $this->assertSame('Overdue', agenda::when($at('2026-12-10 00:00'), $period, true)['chip']);
        $this->assertSame('Tomorrow', agenda::when($at('2026-12-12 00:00'), $period, true)['chip']);
    }

    public function test_days_are_counted_by_date_when_the_clocks_change_at_midnight(): void {
        // In Chile, 6 September 2026 starts at 01:00.
        $zone = new \DateTimeZone('America/Santiago');
        $at = static fn(string $time): int => (new \DateTimeImmutable($time, $zone))->getTimestamp();
        $period = new period('week', $at('2026-09-05 12:00'), $zone);
        $this->assertSame('Tomorrow', agenda::when($at('2026-09-06 01:30'), $period)['chip']);
        $this->assertSame('In 2 days', agenda::when($at('2026-09-07 00:30'), $period)['chip']);
    }

    public function test_a_class_that_has_opened_is_never_overdue(): void {
        $period = new period('week', 1000000, new \DateTimeZone('UTC'));
        $open = static fn(string $state): array => agenda::label([$state => true, 'status' => 'Open'], 999000, $period);
        $this->assertSame(['chip' => 'Open', 'tone' => 'ok'], $open('live'));
        $this->assertSame(['chip' => 'Open', 'tone' => 'info'], $open('waiting'));
        $this->assertSame(['chip' => 'Open', 'tone' => 'info'], $open('joinable'));
    }

    public function test_sources_merge_in_date_order_within_the_period(): void {
        $zone = new \DateTimeZone('UTC');
        $now = (new \DateTimeImmutable('2026-12-11 09:00', $zone))->getTimestamp();
        $item = static fn(string $name, array $more = []): array => ['name' => $name, 'url' => '#', 'course' => 'Unit 1'] + $more;
        $actions = [$item('Essay', ['sorttime' => $now + 3 * DAYSECS]), $item('Poster', ['sorttime' => $now + 10 * DAYSECS])];
        $meetings = [$item('Seminar', ['start' => $now - 600, 'source' => 'Zoom', 'live' => true, 'status' => 'Live now'])];
        $checklist = $item('Pack kit', ['due' => $now + DAYSECS, 'checklist' => 'Field trip']);
        $questionnaires = [$item('Survey', ['closes' => $now + 2 * DAYSECS]), $item('Open survey', ['closes' => 0])];

        $week = agenda::card($actions, $meetings, $checklist, $questionnaires, new period('week', $now, $zone));
        $this->assertSame(['Seminar', 'Pack kit', 'Survey', 'Essay'], array_column($week['rows'], 'name'));
        $this->assertSame(['Live now', 'Tomorrow', 'In 2 days', 'In 3 days'], array_column($week['rows'], 'chip'));
        $this->assertSame('08:50 · Zoom · Unit 1', $week['rows'][0]['meta']);
        $this->assertSame('Field trip · Unit 1', $week['rows'][1]['meta']);
        $this->assertSame('Next 7 days', $week['window']);

        $day = agenda::card($actions, $meetings, $checklist, $questionnaires, new period('day', $now, $zone));
        $this->assertSame(['Seminar', 'Pack kit'], array_column($day['rows'], 'name'));
        $month = agenda::card($actions, [], null, [], new period('month', $now, $zone));
        $this->assertSame(['Essay', 'Poster'], array_column($month['rows'], 'name'));
    }

    public function test_long_lists_keep_the_rest_one_click_away(): void {
        $rows = array_map(static fn(int $i): array => row::make(['name' => "Item $i"]), range(1, 7));
        $split = row::split($rows, 5);
        $this->assertCount(5, $split['rows']);
        $this->assertCount(2, $split['more']);
        $this->assertSame('Show 2 more', $split['morelabel']);
        // One extra row is shown, because the line that reveals it needs the same room.
        $this->assertFalse(row::split(array_slice($rows, 0, 6), 5)['hasmore']);
    }

    public function test_learners_see_overdue_work_until_it_is_handed_in_or_closed(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['showactions' => 1, 'showpriority' => 0, 'showquestionnaire' => 0] as $name => $value) {
            set_config($name, $value, 'local_hnddashboard');
        }
        $now = time();
        $this->mock_clock_with_frozen($now);
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['startdate' => $now - 60 * DAYSECS]);
        $learner = $gen->create_user();
        $teacher = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($teacher->id, $course->id, 'editingteacher');
        $assign = static fn(string $name, int $due, int $cutoff = 0): \stdClass => $gen->create_module('assign', [
            'course' => $course->id, 'name' => $name, 'duedate' => $now + $due * DAYSECS,
            'cutoffdate' => $cutoff ? $now + $cutoff * DAYSECS : 0,
            'assignsubmission_onlinetext_enabled' => 1, 'submissiondrafts' => 0,
        ]);
        $late = $assign('Late report', -2);
        $assign('Closed report', -3, -1);
        $assign('Old report', -40);
        $assign('Next report', 2);

        $names = static fn(string $view): array => array_column(dashboard::for_user($view)['agenda']['rows'], 'chip', 'name');
        $this->setUser($learner);
        $this->assertSame(['Late report is due' => 'Overdue', 'Next report is due' => 'In 2 days'], $names('student'));
        $gen->get_plugin_generator('mod_assign')->create_submission(['cmid' => $late->cmid, 'userid' => $learner->id,
            'status' => 'submitted', 'onlinetext' => 'Finished.']);
        $this->setUser($learner);
        $this->assertSame(['Next report is due' => 'In 2 days'], $names('student'));
        $this->setUser($teacher);
        $this->assertArrayNotHasKey('Late report is due', $names('teacher'));
    }
}
