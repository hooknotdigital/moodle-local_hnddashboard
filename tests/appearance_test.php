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
 * Dashboard palette regressions.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard;

use local_hnddashboard\admin\hex_colour;
use local_hnddashboard\local\appearance;

#[\PHPUnit\Framework\Attributes\CoversClass(appearance::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(hex_colour::class)]
/**
 * Check fallback, isolation and parity between the picker and the presenter.
 *
 * @covers \local_hnddashboard\local\appearance
 * @covers \local_hnddashboard\admin\hex_colour
 */
final class appearance_test extends \advanced_testcase {
    public function test_role_and_shared_precedence(): void {
        $config = (object)['colourmode' => 'custom', 'accent' => '#113344', 'teacheraccent' => '#AAbbCC',
            'studentaccent' => 'corrupt', 'gradientend' => '#123456', 'admingradientend' => '#fefefe',
            'cardbg' => '#aa00ff; color: red', 'chartline' => '#662244'];
        $student = appearance::for_view($config, 'student');
        $teacher = appearance::for_view($config, 'teacher');
        $admin = appearance::for_view($config, 'admin');
        $this->assertSame('--hnd-accent: #113344; --hnd-gradient-end: #123456; --hnd-chart-line: #662244', $student['style']);
        $this->assertStringContainsString('--hnd-accent: #AAbbCC', $teacher['style']);
        $this->assertStringContainsString('--hnd-gradient-end: #fefefe', $admin['style']);
        $this->assertStringContainsString('--hnd-chart-line: #662244', $admin['style']);
    }

    public function test_theme_and_preset_ignore_stored_custom_values(): void {
        foreach (['theme', 'preset', 'unknown'] as $mode) {
            $palette = appearance::for_view((object)['colourmode' => $mode, 'accent' => '#abcdef'], 'student');
            $this->assertSame($mode === 'preset' ? 'preset' : 'theme', $palette['mode']);
            $this->assertSame('', $palette['style']);
        }
    }

    public function test_colour_setting_rejects_unrenderable_values_and_can_be_cleared(): void {
        $this->resetAfterTest();
        $setting = new hex_colour('local_hnddashboard/accent', 'Accent', '', '');
        $this->assertSame('', $setting->write_setting('  #aAbBcC  '));
        $this->assertSame('#aAbBcC', get_config('local_hnddashboard', 'accent'));
        foreach (['red', '#abc', '#abcdef00', 'var(--foo)', '#aabbcc; color: red'] as $bad) {
            $this->assertNotSame('', $setting->write_setting($bad));
            $this->assertSame('#aAbBcC', $setting->get_setting());
        }
        $this->assertSame('', $setting->write_setting(''));
        $this->assertSame('', $setting->get_setting());
    }
}
