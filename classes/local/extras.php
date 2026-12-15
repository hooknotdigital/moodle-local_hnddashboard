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
 * Short summaries of the optional activities and plugins.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * Folds the optional cards into one card: a line for each source, with its list one click away.
 */
final class extras {
    /**
     * Build the card from the data each source has already prepared.
     *
     * @param array $data Page data.
     * @param bool $teaching True for the teaching page.
     * @param string[] $apart Sections to leave out, because they have their own card or are hidden.
     * @return array Sections, or an empty array when there is nothing to show.
     */
    public static function card(array $data, bool $teaching, array $apart = []): array {
        $sections = array_values(array_diff_key(self::sections($data, $teaching), array_flip($apart)));
        if (!$sections) {
            return [];
        }
        $sections[0]['open'] = count($sections) === 1;
        return ['sections' => $sections];
    }

    /**
     * Build every section that has something to show.
     *
     * @param array $data Page data.
     * @param bool $teaching True for the teaching page.
     * @return array Sections keyed by source.
     */
    public static function sections(array $data, bool $teaching): array {
        $sections = array_filter([
            'attendance' => self::attendance($data['attendance'] ?? [], $teaching),
            'checklist' => self::checklists($data['checklist'] ?? [], $teaching),
            'questionnaire' => self::questionnaires($data['questionnaire'] ?? [], $teaching),
            'h5p' => self::h5p($data['h5p'] ?? []),
            'completionprogress' => $teaching ? self::overviews($data['completionprogress'] ?? []) : [],
            'certificates' => self::certificates($data['certificates'] ?? []),
            'xp' => self::levels($data['xp'] ?? []),
        ]);
        foreach ($sections as $key => &$section) {
            $section['key'] = $key;
        }
        return $sections;
    }

    /**
     * Describe one source.
     *
     * @param string $title Section title.
     * @param string $summary What matters most, in a few words.
     * @param string $tone Colour of the summary.
     * @param array $rows Template rows.
     * @param int $total How many there are, when that can be more than the rows listed.
     * @return array
     */
    private static function section(string $title, string $summary, string $tone, array $rows, int $total = 0): array {
        $note = $total > count($rows)
            ? get_string('listedoftotal', 'local_hnddashboard', ['listed' => count($rows), 'total' => $total])
            : '';
        return [
            'title' => $title, 'summary' => $summary, 'tone' => $tone, 'rows' => $rows, 'note' => $note, 'open' => false,
        ];
    }

    /**
     * Registers to take, or the learner's own sessions.
     *
     * @param array $card Attendance data.
     * @param bool $teaching True for the teaching page.
     * @return array
     */
    private static function attendance(array $card, bool $teaching): array {
        if (!$card) {
            return [];
        }
        $tone = $teaching ? 'warn' : 'neutral';
        return self::section(
            $card['title'],
            get_string($teaching ? 'registerstotake' : 'sessionscount', 'local_hnddashboard', $card['total']),
            $tone,
            array_map(static fn(array $session): array => row::make([
                'name' => $session['name'],
                'url' => $session['url'],
                'meta' => [$session['date'], $session['activity']],
                'chip' => $session['status'],
                'tone' => $tone,
            ]), $card['sessions']),
            $card['total']
        );
    }

    /**
     * Required items left, or sign-offs waiting.
     *
     * @param array $card Checklist data.
     * @param bool $teaching True for the teaching page.
     * @return array
     */
    private static function checklists(array $card, bool $teaching): array {
        if (!$card) {
            return [];
        }
        $key = $teaching ? 'pending' : 'remaining';
        $open = $card['open'];
        $tone = $teaching ? 'warn' : 'info';
        $summary = $teaching ? 'checklistsignoffs' : 'itemsleft';
        $done = $teaching ? 'checklistnosignoffs' : 'alldone';
        return self::section(
            $card['title'],
            $open ? get_string($summary, 'local_hnddashboard', $open) : get_string($done, 'local_hnddashboard'),
            $open ? $tone : 'ok',
            array_map(static fn(array $item): array => row::make([
                'name' => $item['name'],
                'url' => $item['url'],
                'meta' => [$item['detail'], $item['course']],
                'chip' => $item[$key]
                    ? get_string($summary, 'local_hnddashboard', $item[$key])
                    : get_string($done, 'local_hnddashboard'),
                'tone' => $item[$key] ? $tone : 'ok',
            ]), $card['items']),
            $card['total']
        );
    }

    /**
     * Questionnaires to answer, or the responses received.
     *
     * @param array $card Questionnaire data.
     * @param bool $teaching True for the teaching page.
     * @return array
     */
    private static function questionnaires(array $card, bool $teaching): array {
        if (!$card) {
            return [];
        }
        $summary = $teaching
            ? get_string(
                $card['responses'] === 1 ? 'questionnaireresponse' : 'questionnaireresponses',
                'local_hnddashboard',
                $card['responses']
            )
            : get_string('opencount', 'local_hnddashboard', $card['total']);
        $tone = $teaching ? 'neutral' : 'info';
        return self::section(
            $card['title'],
            $summary,
            $tone,
            array_map(static fn(array $item): array => row::make([
                'name' => $item['name'],
                'url' => $item['url'],
                'meta' => [$item['subdetail'], $item['course']],
                'chip' => $item['status'],
                'tone' => $tone,
            ]), $card['items']),
            $card['total']
        );
    }

    /**
     * H5P attempts and grades.
     *
     * @param array $card H5P data.
     * @return array
     */
    private static function h5p(array $card): array {
        if (!$card) {
            return [];
        }
        return self::section(
            $card['title'],
            get_string($card['more'] ? 'firstactivities' : 'activitiescount', 'local_hnddashboard', count($card['items'])),
            'neutral',
            array_map(static fn(array $item): array => row::make([
                'name' => $item['name'],
                'url' => $item['url'],
                'meta' => [$item['subdetail'], $item['course']],
                'chip' => $item['status'],
                'tone' => $item['completedattempts'] > 0 ? 'ok' : 'neutral',
            ]), $card['items'])
        );
    }

    /**
     * Completion Progress overview pages a teacher can open.
     *
     * @param array $card Completion Progress data.
     * @return array
     */
    private static function overviews(array $card): array {
        if (!$card) {
            return [];
        }
        $items = array_merge($card['items'], $card['moreitems']);
        return self::section(
            $card['title'],
            get_string('overviewscount', 'local_hnddashboard', count($items)),
            'neutral',
            array_map(static fn(array $item): array => row::make([
                'name' => $item['name'],
                'url' => $item['url'],
                'meta' => [$item['detail'], $item['course']],
            ]), $items)
        );
    }

    /**
     * Certificates the learner has been given.
     *
     * @param array $certificates Certificate rows.
     * @return array
     */
    private static function certificates(array $certificates): array {
        if (!$certificates) {
            return [];
        }
        return self::section(
            get_string('certificates', 'local_hnddashboard'),
            get_string('recentcount', 'local_hnddashboard', count($certificates)),
            'ok',
            array_map(static fn(array $certificate): array => row::make([
                'name' => $certificate['name'],
                'url' => $certificate['url'],
                'meta' => [$certificate['date'], $certificate['course']],
            ]), $certificates)
        );
    }

    /**
     * Level Up XP levels.
     *
     * @param array $card Level Up XP data.
     * @return array
     */
    private static function levels(array $card): array {
        if (!$card) {
            return [];
        }
        $items = $card['items'];
        return self::section(
            $card['title'],
            count($items) === 1
                ? $items[0]['status']
                : get_string('coursescount', 'local_hnddashboard', count($items)),
            'neutral',
            array_map(static fn(array $item): array => row::make([
                'name' => $item['name'],
                'url' => $item['url'],
                'meta' => [$item['detail']],
                'chip' => $item['status'],
            ]), $items)
        );
    }
}
