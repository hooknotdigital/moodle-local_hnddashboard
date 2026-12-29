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
 * Site configuration and admin preview.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_hnddashboard', get_string('pluginname', 'local_hnddashboard'));
    $ADMIN->add('localplugins', $settings);
    if ($ADMIN->fulltree) {
        $preview = html_writer::link(
            new moodle_url('/local/hnddashboard/index.php'),
            get_string('openpreview', 'local_hnddashboard')
        );
        $myurl = (new moodle_url('/my/index.php', ['edit' => 1]))->out();
        $description = get_string('enabled_desc', 'local_hnddashboard')
            . ' ' . get_string('enabled_edit', 'local_hnddashboard', $myurl)
            . html_writer::div($preview);
        if (empty($CFG->enabledashboard)) {
            $navigationurl = (new moodle_url('/admin/settings.php', ['section' => 'navigation']))->out();
            $description .= html_writer::div(
                get_string('enabled_nodashboard', 'local_hnddashboard', $navigationurl),
                'alert alert-warning'
            );
        }
        // The preview link belongs to the setting, so that it is also on the page Moodle opens after an installation.
        $settings->add(new admin_setting_configcheckbox(
            'local_hnddashboard/enabled',
            get_string('enabled', 'local_hnddashboard'),
            $description,
            0
        ));
        $settings->add(new admin_setting_configcheckbox(
            'local_hnddashboard/allowarrange',
            get_string('settingallowarrange', 'local_hnddashboard'),
            get_string('settingallowarrange_desc', 'local_hnddashboard'),
            1
        ));
        $sections = [
            'greeting', 'courses', 'completionprogress', 'priority', 'actions', 'updates',
            'zoom', 'bigbluebutton', 'checklist', 'attendance', 'certificates', 'h5p',
            'questionnaire', 'xp', 'grading', 'completionchart', 'gradingchart',
            'signins', 'health', 'integrations',
        ];
        foreach ($sections as $section) {
            $settings->add(new admin_setting_configcheckbox(
                'local_hnddashboard/show' . $section,
                get_string('setting' . $section, 'local_hnddashboard'),
                '',
                1
            ));
        }
        $component = 'local_hnddashboard';
        $mode = $component . '/colourmode';
        $settings->add(new admin_setting_configselect(
            $mode,
            get_string('colourmode', $component),
            get_string('colourmode_desc', $component),
            'theme',
            [
                'theme' => get_string('modetheme', $component),
                'preset' => get_string('modepreset', $component),
                'custom' => get_string('modecustom', $component),
            ]
        ));
        $settings->add(new \local_hnddashboard\admin\palette_preview($component . '/palettepreview', '', ''));
        foreach (\local_hnddashboard\local\appearance::COLOURS as $key => $property) {
            $name = $component . '/' . $key;
            $settings->add(new \local_hnddashboard\admin\hex_colour($name, get_string('colour' . $key, $component), '', ''));
            $settings->hide_if($name, $mode, 'neq', 'custom');
        }
        foreach (['student', 'teacher', 'admin'] as $view) {
            foreach (\local_hnddashboard\local\appearance::ROLECOLOURS as $key) {
                $name = $component . '/' . $view . $key;
                $label = get_string('rolecolour', $component, [
                    'role' => get_string('view' . $view, $component),
                    'colour' => get_string('colour' . $key, $component),
                ]);
                $settings->add(new \local_hnddashboard\admin\hex_colour($name, $label, '', ''));
                $settings->hide_if($name, $mode, 'neq', 'custom');
            }
        }
    }
}
