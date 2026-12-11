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
 * Role-aware dashboard page.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login(null, false);
if (isguestuser()) {
    throw new \moodle_exception('noguest');
}
if (!is_siteadmin() && !get_config('local_hnddashboard', 'enabled')) {
    redirect(new \core\url('/my/'));
}

$requested = optional_param('view', '', PARAM_ALPHA);
$coursepage = max(0, optional_param('coursepage', 0, PARAM_INT));
$PAGE->set_context(context_system::instance());
$PAGE->set_url(new \core\url('/local/hnddashboard/index.php', array_filter(['view' => $requested, 'coursepage' => $coursepage])));
$PAGE->set_pagelayout('standard');
$PAGE->set_primary_active_tab('myhome');
$PAGE->set_title(get_string('pluginname', 'local_hnddashboard'));
$PAGE->set_heading(get_string('myhome'));

$period = optional_param('period', '', PARAM_ALPHA);
if ($period !== '') {
    require_sesskey();
    \local_hnddashboard\local\period::save($period);
    redirect($PAGE->url);
}

$data = \local_hnddashboard\local\dashboard::for_user($requested, $coursepage);
echo $OUTPUT->header();
$data['help'] = \local_hnddashboard\local\dashboard::help($OUTPUT, $data['view']);
echo $OUTPUT->render_from_template('local_hnddashboard/dashboard', $data);
echo $OUTPUT->footer();
