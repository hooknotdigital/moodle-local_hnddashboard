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
 * Hex colour setting.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\admin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

use local_hnddashboard\local\appearance;

/**
 * Optional hex colour with a compact device-native picker.
 */
final class hex_colour extends \admin_setting_configcolourpicker {
    /**
     * Accept the same values the presenter can actually apply.
     *
     * @param string $data Raw submitted colour string.
     * @return string|bool
     */
    #[\Override]
    protected function validate($data) {
        $value = trim($data);
        return $value === '' || appearance::valid($value) ? $value : false;
    }

    /**
     * Display the exact hex field alongside a progressively enhanced OS colour picker.
     *
     * @param mixed $data Current setting value.
     * @param string $query Admin search query string.
     * @return string
     */
    #[\Override]
    public function output_html($data, $query = '') {
        global $OUTPUT;
        $element = $OUTPUT->render_from_template('local_hnddashboard/hex_colour', [
            'id' => $this->get_id(),
            'name' => $this->get_full_name(),
            'value' => $data,
            'label' => get_string('pickcolour', 'local_hnddashboard', $this->visiblename),
            'swatch' => appearance::valid((string)$data) ? $data : '#126457',
            'readonly' => $this->is_readonly(),
        ]);
        return format_admin_setting(
            $this,
            $this->visiblename,
            $element,
            $this->description,
            true,
            '',
            $this->get_defaultsetting(),
            $query
        );
    }
}
