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
 * Tests for each person's own order and choice of cards.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\external\save_order;
use local_hnddashboard\local\cards;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\layout;

#[\PHPUnit\Framework\Attributes\CoversClass(cards::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(layout::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(save_order::class)]
/**
 * Verify that a layout keeps to the administrator's choices, survives old and damaged records and belongs to one person.
 *
 * @covers \local_hnddashboard\external\save_order
 * @covers \local_hnddashboard\local\cards
 * @covers \local_hnddashboard\local\layout
 */
final class layout_test extends \advanced_testcase {
    /** The standard order of the Learning page. */
    private const STUDENT = ['priority', 'actions', 'completionchart', 'courses', 'updates', 'extras'];

    /**
     * Every card switched on, except the ones named.
     *
     * @param string[] $off Switches that are off.
     * @return \stdClass
     */
    private static function config(array $off = []): \stdClass {
        $keys = [
            'priority', 'actions', 'zoom', 'bigbluebutton', 'completionchart', 'grading', 'courses', 'updates', 'signins',
            'health', 'integrations', 'attendance', 'checklist', 'questionnaire', 'h5p', 'certificates', 'completionprogress', 'xp',
        ];
        $config = [];
        foreach ($keys as $key) {
            $config['show' . $key] = in_array($key, $off, true) ? '0' : '1';
        }
        return (object)$config;
    }

    public function test_the_standard_layout_is_unchanged(): void {
        $layout = new layout('student', self::config());
        $this->assertSame(self::STUDENT, $layout->shown());
        $this->assertSame([], $layout->hidden());
        $this->assertFalse($layout->changed());
        $this->assertSame(
            ['priority', 'actions', 'grading', 'courses', 'updates', 'extras'],
            (new layout('teacher', self::config()))->shown()
        );
        $this->assertSame(['signins', 'health', 'integrations'], (new layout('admin', self::config()))->shown());
    }

    public function test_damaged_and_outdated_records_are_repaired(): void {
        $layout = new layout('student', self::config(), 'courses,unknown,grading,-updates,courses,,-,priority');
        // Cards missing from the record follow the card that comes before them in the standard order.
        $this->assertSame(['courses', 'extras', 'priority', 'actions', 'completionchart'], $layout->shown());
        $this->assertSame(['updates'], $layout->hidden());
        $this->assertSame((string)$layout, (string)new layout('student', self::config(), (string)$layout));
    }

    public function test_the_administrator_decides_which_cards_are_available(): void {
        $saved = 'courses,priority,xp';
        $layout = new layout('student', self::config(['courses', 'xp']), $saved);
        $this->assertNotContains('courses', $layout->shown());
        $this->assertNotContains('xp', $layout->shown());
        $this->assertFalse($layout->wants('courses'));
        $this->assertFalse($layout->change('show', 'courses'));
        // The person's own place for the card is kept for the day it is switched on again.
        $this->assertSame('courses', (new layout('student', self::config(), (string)$layout))->shown()[0]);
        // Live classes keep the list of dated work available.
        $this->assertTrue((new layout('student', self::config(['actions'])))->wants('actions'));
        $this->assertFalse((new layout('student', self::config(['actions', 'zoom', 'bigbluebutton'])))->wants('actions'));
        // Certificates are for learners and Completion Progress overviews for teachers.
        $this->assertFalse((new layout('teacher', self::config()))->wants('certificates'));
        $this->assertFalse((new layout('student', self::config()))->wants('completionprogress'));
        $sections = ['attendance', 'checklist', 'questionnaire', 'h5p', 'certificates', 'xp'];
        $this->assertNotContains('extras', (new layout('student', self::config($sections)))->shown());
    }

    public function test_cards_move_one_place_at_a_time_and_stop_at_the_ends(): void {
        $layout = new layout('student', self::config());
        $this->assertFalse($layout->change('up', 'priority'));
        $this->assertFalse($layout->change('down', 'extras'));
        $this->assertTrue($layout->change('down', 'priority'));
        $this->assertSame(['actions', 'priority'], array_slice($layout->shown(), 0, 2));
        // A hidden card is stepped over.
        $layout->change('hide', 'completionchart');
        $this->assertTrue($layout->change('down', 'priority'));
        $this->assertSame(['actions', 'courses', 'priority', 'updates', 'extras'], $layout->shown());
        $this->assertFalse($layout->change('down', 'unknown'));
        $this->assertFalse($layout->change('nonsense', 'courses'));
    }

    public function test_hidden_cards_come_back_where_they_were(): void {
        $layout = new layout('student', self::config());
        $layout->change('hide', 'actions');
        $this->assertFalse($layout->wants('actions'));
        $this->assertTrue($layout->changed());
        $layout->change('show', 'actions');
        $this->assertSame(self::STUDENT, $layout->shown());
        $this->assertFalse($layout->changed());
    }

    public function test_a_section_can_have_its_own_card(): void {
        $layout = new layout('student', self::config());
        $this->assertFalse($layout->change('up', 'attendance'));
        $this->assertTrue($layout->change('split', 'attendance'));
        $this->assertFalse($layout->change('split', 'attendance'));
        $this->assertFalse($layout->change('split', 'courses'));
        $layout->change('split', 'checklist');
        $this->assertSame([...self::STUDENT, 'attendance', 'checklist'], $layout->shown());
        $this->assertSame(['attendance', 'checklist'], $layout->apart());

        // Hiding the shared card hides the sections still in it and leaves the others.
        $layout->change('hide', 'extras');
        $this->assertTrue($layout->wants('attendance'));
        $this->assertFalse($layout->wants('h5p'));
        $this->assertFalse($layout->change('join', 'attendance'));
        $layout->change('show', 'extras');

        $layout->change('join', 'attendance');
        $this->assertSame(['checklist'], $layout->apart());
        $this->assertTrue($layout->wants('attendance'));

        // A section hidden on its own returns to the shared card, or gets its own card when that one is hidden.
        $layout->change('hide', 'h5p');
        $this->assertFalse($layout->wants('h5p'));
        $this->assertContains('h5p', $layout->hidden());
        $layout->change('show', 'h5p');
        $this->assertNotContains('h5p', $layout->apart());
        $layout->change('hide', 'h5p');
        $layout->change('hide', 'extras');
        $layout->change('show', 'h5p');
        $this->assertContains('h5p', $layout->shown());
    }

    public function test_reordering_ignores_what_is_not_on_the_page(): void {
        $layout = new layout('student', self::config());
        $layout->change('hide', 'courses');
        $layout->reorder(['updates', 'priority', 'courses', 'grading', 'updates', 'unknown']);
        $this->assertSame(['updates', 'actions', 'completionchart', 'priority', 'extras'], $layout->shown());
        $this->assertSame(['courses'], $layout->hidden());
    }

    public function test_a_layout_belongs_to_one_person_and_one_page(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        set_config('showupdates', 1, 'local_hnddashboard');
        $layout = layout::for_view('student');
        $layout->change('hide', 'updates');
        $layout->save();
        $this->assertFalse(layout::for_view('student')->wants('updates'));
        $this->assertTrue(layout::for_view('teacher')->wants('updates'));

        // The setting gives everyone the standard layout and keeps the record.
        set_config('allowarrange', 0, 'local_hnddashboard');
        $this->assertTrue(layout::for_view('student')->wants('updates'));
        set_config('allowarrange', 1, 'local_hnddashboard');
        $this->assertFalse(layout::for_view('student')->wants('updates'));

        // The standard layout leaves no record behind.
        $layout = layout::for_view('student');
        $layout->change('show', 'updates');
        $layout->save();
        $this->assertNull(get_user_preferences(layout::PREF_PREFIX . 'student'));

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(layout::for_view('student')->changed());
    }

    public function test_the_web_service_saves_an_order(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $order = array_reverse(layout::for_view('student')->shown());
        $this->assertGreaterThan(2, count($order));
        save_order::execute('student', $order);
        $this->assertSame($order, layout::for_view('student')->shown());
        $this->assertNull(get_user_preferences(layout::PREF_PREFIX . 'teacher'));
    }

    public function test_the_web_service_refuses_pages_a_person_cannot_arrange(): void {
        $this->resetAfterTest();
        $refused = function (string $view): bool {
            try {
                save_order::execute($view, ['courses']);
                return false;
            } catch (\moodle_exception $e) {
                return $e->errorcode === 'invalidworkspace';
            }
        };
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertTrue($refused('admin'));
        $this->assertTrue($refused('other'));
        $this->assertFalse($refused('student'));
        set_config('allowarrange', 0, 'local_hnddashboard');
        $this->assertTrue($refused('student'));
        set_config('allowarrange', 1, 'local_hnddashboard');
        $this->setGuestUser();
        $this->assertTrue($refused('student'));
    }

    public function test_a_hidden_card_is_neither_read_nor_shown(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Field studies']);
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $course->id, 'student');
        $this->setUser($user);
        $this->assertArrayHasKey('courses', dashboard::for_user('student'));
        $layout = layout::for_view('student');
        $layout->change('hide', 'courses');
        $layout->save();
        $this->assertArrayNotHasKey('courses', dashboard::for_user('student'));
    }

    public function test_the_page_lists_filled_cards_and_arranging_lists_them_all(): void {
        $this->resetAfterTest();
        $section = ['key' => 'xp', 'title' => 'My level', 'summary' => 'Level 3', 'tone' => 'ok', 'note' => '', 'open' => true,
            'rows' => array_fill(0, 8, ['name' => 'Unit 1'])];
        $data = ['view' => 'student', 'courselist' => ['rows' => []], 'showcourses' => true, 'sections' => ['xp' => $section]];
        $layout = new layout('student', self::config(), 'xp,courses,-updates');

        $page = cards::arrange($data, $layout, false);
        $this->assertCount(2, $page['cards']);
        $this->assertCount(5, $page['cards'][0]['single']['rows']);
        $this->assertCount(3, $page['cards'][0]['single']['more']);
        $this->assertTrue($page['cards'][1]['showcourses']);
        $this->assertArrayNotHasKey('showcourses', $page);
        $this->assertArrayNotHasKey('sections', $page);

        $editing = cards::arrange($data, $layout, true);
        $this->assertSame($layout->shown(), array_column($editing['cards'], 'cardkey'));
        $empty = array_column($editing['cards'], 'cardempty', 'cardkey');
        $this->assertFalse($empty['xp']);
        $this->assertTrue($empty['priority']);
        $this->assertSame([['key' => 'updates', 'name' => 'What has changed']], $editing['hiddencards']);
    }

    public function test_only_someone_who_hid_every_card_is_told_how_to_bring_them_back(): void {
        $this->resetAfterTest();
        $data = ['view' => 'admin'];
        $this->assertFalse(cards::arrange($data, new layout('admin', self::config()), false)['nocards']);
        $hidden = new layout('admin', self::config(), '-signins,-health,-integrations');
        $this->assertTrue(cards::arrange($data, $hidden, false)['nocards']);
        $this->assertFalse(cards::arrange($data, $hidden, true)['nocards']);
        $this->assertTrue(cards::arrange($data, $hidden, true)['hashidden']);
    }

    public function test_every_card_has_a_name(): void {
        foreach (layout::views() as $view) {
            $layout = new layout($view, self::config());
            foreach ($layout->shown() as $key) {
                $this->assertNotEmpty(layout::name($key));
            }
        }
        foreach (['attendance', 'checklist', 'questionnaire', 'h5p', 'certificates', 'completionprogress', 'xp'] as $key) {
            $this->assertNotEmpty(layout::name($key));
        }
        $this->assertDebuggingNotCalled();
    }
}
