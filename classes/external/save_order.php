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
 * Web service that remembers the order of the cards.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_value;
use local_hnddashboard\local\layout;

/**
 * Saves the order in which the current person put the cards of one page.
 */
final class save_order extends external_api {
    /**
     * Describe the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'view' => new external_value(PARAM_ALPHA, 'Page: student, teacher or admin'),
            'cards' => new external_multiple_structure(new external_value(PARAM_ALPHANUM, 'Card key'), 'Cards in page order'),
        ]);
    }

    /**
     * Save the order.
     *
     * @param string $view Page key.
     * @param string[] $cards Card keys in page order.
     */
    public static function execute(string $view, array $cards): void {
        ['view' => $view, 'cards' => $cards] = self::validate_parameters(
            self::execute_parameters(),
            ['view' => $view, 'cards' => $cards]
        );
        self::validate_context(\context_system::instance());
        layout::require_access($view);
        $layout = layout::for_view($view);
        $layout->reorder($cards);
        $layout->save();
    }

    /**
     * Nothing is returned.
     *
     * @return null
     */
    public static function execute_returns() {
        return null;
    }
}
