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
 * Tests for the card that gathers the optional sources.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\local\extras;

#[\PHPUnit\Framework\Attributes\CoversClass(extras::class)]
/**
 * Verify what each source says in one line and which of them belong on each page.
 *
 * @covers \local_hnddashboard\local\extras
 */
final class extras_test extends \basic_testcase {
    public function test_nothing_to_show_means_no_card(): void {
        $this->assertSame([], extras::card([], false));
        $this->assertSame([], extras::card(['certificates' => [], 'attendance' => []], true));
    }

    public function test_a_single_source_is_open_and_several_are_folded(): void {
        $data = ['certificates' => [
            ['name' => 'First aid', 'url' => '#', 'date' => '1 December 2026', 'course' => 'Unit 1'],
        ]];
        $single = extras::card($data, false)['sections'];
        $this->assertSame([true], array_column($single, 'open'));
        $this->assertSame('Recent: 1', $single[0]['summary']);
        $this->assertSame('1 December 2026 · Unit 1', $single[0]['rows'][0]['meta']);

        $data['checklist'] = ['title' => 'Checklist', 'total' => 2, 'open' => 3, 'items' => [
            ['name' => 'Field kit', 'url' => '#', 'detail' => '1 of 4', 'course' => 'Unit 1', 'remaining' => 3],
            ['name' => 'Safety', 'url' => '#', 'detail' => '2 of 2', 'course' => 'Unit 1', 'remaining' => 0],
        ]];
        $several = extras::card($data, false)['sections'];
        $this->assertSame([false, false], array_column($several, 'open'));
        $this->assertSame(['info', 'ok'], array_column($several, 'tone'));
        $this->assertSame(['info', 'ok'], array_column($several[0]['rows'], 'tone'));
    }

    public function test_finished_checklists_are_green_and_sign_offs_ask_for_attention(): void {
        $item = ['name' => 'Safety', 'url' => '#', 'detail' => '', 'course' => 'Unit 1', 'remaining' => 0, 'pending' => 2];
        $card = ['checklist' => ['title' => 'Checklist', 'total' => 1, 'open' => 0, 'items' => [$item]]];
        $this->assertSame('ok', extras::card($card, false)['sections'][0]['tone']);
        $card['checklist']['open'] = 2;
        $this->assertSame('warn', extras::card($card, true)['sections'][0]['tone']);
    }

    public function test_progress_overviews_are_listed_for_teachers_only(): void {
        $item = static fn(string $name): array => ['name' => $name, 'url' => '#', 'detail' => '', 'course' => 'Unit 1'];
        $data = ['completionprogress' => [
            'title' => 'Completion Progress', 'items' => [$item('One')], 'moreitems' => [$item('Two')],
        ]];
        $this->assertSame([], extras::card($data, false));
        $this->assertSame(['One', 'Two'], array_column(extras::card($data, true)['sections'][0]['rows'], 'name'));
    }

    public function test_a_shortened_list_gives_the_whole_number(): void {
        $session = ['name' => 'Lab', 'url' => '#', 'date' => '', 'activity' => 'Register', 'status' => 'Register not taken'];
        $card = ['attendance' => ['title' => 'Attendance', 'total' => 12, 'sessions' => array_fill(0, 5, $session)]];
        $section = extras::card($card, true)['sections'][0];
        $this->assertSame('12 to take', $section['summary']);
        $this->assertSame('Showing 5 of 12.', $section['note']);
        $card['attendance']['total'] = 5;
        $this->assertSame('', extras::card($card, true)['sections'][0]['note']);

        $activity = ['name' => 'Quiz', 'url' => '#', 'subdetail' => '', 'course' => '', 'status' => '', 'completedattempts' => 0];
        $card = ['h5p' => ['title' => 'H5P', 'more' => true, 'items' => array_fill(0, 5, $activity)]];
        $this->assertSame('First 5 activities', extras::card($card, true)['sections'][0]['summary']);
    }
}
