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
 * Dashboard palette resolution.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Only these setting names and six-digit colours may become CSS declarations.
 */
final class appearance {
    /** Shared settings mapped to dashboard CSS properties. */
    public const COLOURS = [
        'accent' => 'accent', 'accentbg' => 'accent-bg',
        'gradientstart' => 'gradient-start', 'gradientend' => 'gradient-end',
        'bannertext' => 'banner-text', 'bannerlabel' => 'banner-label',
        'pagebg' => 'page-bg', 'cardbg' => 'card-bg', 'maintext' => 'text', 'mutedtext' => 'muted',
        'border' => 'border', 'link' => 'link', 'buttonbg' => 'button-bg', 'buttontext' => 'button-text',
        'focus' => 'focus', 'chartline' => 'chart-line', 'studentline' => 'student-line', 'teacherline' => 'teacher-line',
    ];

    /** Brand fields that can vary between workspaces in custom mode. */
    public const ROLECOLOURS = ['accent', 'gradientstart', 'gradientend'];

    /**
     * Reject invalid stored values as well as invalid form input.
     *
     * @param string $value Candidate hex colour string.
     * @return bool
     */
    public static function valid(string $value): bool {
        return (bool)preg_match('/^#[a-f0-9]{6}$/iD', $value);
    }

    /**
     * Supply only the active workspace's CSS.
     *
     * @param \stdClass $config Plugin configuration object.
     * @param string $view Active workspace key.
     * @return array
     */
    public static function for_view(\stdClass $config, string $view): array {
        $mode = $config->colourmode ?? 'theme';
        if (!in_array($mode, ['theme', 'preset', 'custom'], true)) {
            $mode = 'theme';
        }
        $declarations = [];
        if ($mode === 'custom') {
            foreach (self::COLOURS as $key => $property) {
                $colour = $config->{$key} ?? '';
                if (in_array($key, self::ROLECOLOURS, true)) {
                    $rolecolour = $config->{$view . $key} ?? '';
                    if (self::valid($rolecolour)) {
                        $colour = $rolecolour;
                    }
                }
                if (self::valid($colour)) {
                    $declarations[] = '--hnd-' . $property . ': ' . $colour;
                }
            }
        }
        return ['mode' => $mode, 'style' => implode('; ', $declarations)];
    }
}
