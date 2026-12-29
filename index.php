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

use core\output\notification;
use local_hnddashboard\local\cards;
use local_hnddashboard\local\dashboard;
use local_hnddashboard\local\layout;
use local_hnddashboard\local\period;

require_once(__DIR__ . '/../../config.php');

require_login(null, false);
if (isguestuser()) {
    throw new \moodle_exception('noguest');
}
if (!is_siteadmin() && !get_config('local_hnddashboard', 'enabled')) {
    redirect(new \core\url('/my/'));
}

$requested = optional_param('view', '', PARAM_ALPHA);
if ($requested !== '' && !in_array($requested, dashboard::views() ?: ['student'], true)) {
    // An old bookmark or a shared link can name a page this person does not have, so they get their own.
    $requested = '';
}
$coursepage = max(0, optional_param('coursepage', 0, PARAM_INT));
$editing = $requested !== '' && optional_param('edit', false, PARAM_BOOL) && layout::allowed();
$PAGE->set_context(context_system::instance());
$params = array_filter(['view' => $requested, 'coursepage' => $coursepage, 'edit' => (int)$editing]);
$PAGE->set_url(new \core\url('/local/hnddashboard/index.php', $params));
$PAGE->set_pagelayout('standard');
$PAGE->set_primary_active_tab('myhome');
$PAGE->set_title(get_string('pluginname', 'local_hnddashboard'));
$PAGE->set_heading(get_string('myhome'));

$period = optional_param('period', '', PARAM_ALPHA);
if ($period !== '') {
    require_sesskey();
    period::save($period);
    redirect($PAGE->url);
}

$change = optional_param('arrange', '', PARAM_ALPHANUMEXT);
if ($editing && $change !== '') {
    require_sesskey();
    layout::require_access($requested);
    [$action, $card] = explode('_', $change . '_');
    if ($action === 'reset') {
        (new layout($requested, get_config('local_hnddashboard')))->save();
        redirect($PAGE->url, get_string('arrangereset', 'local_hnddashboard'), null, notification::NOTIFY_SUCCESS);
    }
    $layout = layout::for_view($requested);
    if (!$layout->change($action, $card)) {
        redirect($PAGE->url);
    }
    $layout->save();
    $anchor = in_array($card, $layout->shown(), true) ? 'hnd-card-' . $card : null;
    redirect(
        new \core\url($PAGE->url, null, $anchor),
        get_string('arranged' . $action, 'local_hnddashboard', layout::name($card)),
        null,
        notification::NOTIFY_SUCCESS
    );
}

// Arranging the cards is not a visit: what is new stays marked as new.
$data = dashboard::for_user($requested, $coursepage, !$editing);
echo $OUTPUT->header();
$data = cards::arrange($data, layout::for_view($data['view']), $editing);
$data['help'] = dashboard::help($OUTPUT, $data['view']);
echo $OUTPUT->render_from_template('local_hnddashboard/dashboard', $data);
echo $OUTPUT->footer();
