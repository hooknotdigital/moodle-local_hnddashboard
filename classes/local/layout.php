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
 * Each person's own order and choice of cards.
 *
 * @package    local_hnddashboard
 * @copyright  2026 Hooknot Digital
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_hnddashboard\local;

/**
 * The cards of one page: their order, which ones are hidden and which optional sections have a card of their own.
 *
 * A layout is saved as a short list of card keys in page order. A minus sign in front of a key hides that card.
 * Keys that are not listed keep their standard place, so a card added by a later version appears for everyone.
 */
final class layout {
    /** User preference for each page, followed by the page key. */
    public const PREF_PREFIX = 'local_hnddashboard_layout_';

    /** Cards of each page in their standard order. */
    private const CARDS = [
        'student' => ['priority', 'actions', 'completionchart', 'courses', 'updates', 'extras'],
        'teacher' => ['priority', 'actions', 'grading', 'courses', 'updates', 'extras'],
        'admin' => ['signins', 'health', 'integrations'],
    ];

    /** Sections of "More from your courses", each of which can be a card of its own. */
    private const SECTIONS = [
        'student' => ['attendance', 'checklist', 'questionnaire', 'h5p', 'certificates', 'xp'],
        'teacher' => ['attendance', 'checklist', 'questionnaire', 'h5p', 'completionprogress', 'xp'],
        'admin' => [],
    ];

    /** Language strings for the card names that differ from the card key. */
    private const NAMES = [
        'priority' => 'cardpriority',
        'attendance' => 'mod_attendance',
        'checklist' => 'mod_checklist',
        'questionnaire' => 'questionnaires',
        'h5p' => 'cardh5p',
        'completionprogress' => 'block_completion_progress',
        'xp' => 'block_xp',
    ];

    /** @var bool[] Whether each card is shown, keyed by card in page order. */
    private array $places = [];

    /** @var string[] Cards and sections the administrator has switched on. */
    private readonly array $available;

    /**
     * Read a saved layout. Anything unknown or repeated is left out.
     *
     * @param string $view Page key.
     * @param \stdClass $config Plugin configuration object.
     * @param string $saved Saved layout, or an empty string for the standard one.
     */
    public function __construct(
        /** @var string Page key. */
        public readonly string $view,
        \stdClass $config,
        string $saved = ''
    ) {
        if (!isset(self::CARDS[$view])) {
            throw new \moodle_exception('invalidworkspace', 'local_hnddashboard');
        }
        $on = static fn(string $key): bool => !empty($config->{'show' . $key});
        $sections = array_filter(self::SECTIONS[$view], $on);
        $cards = array_filter(self::CARDS[$view], static fn(string $key): bool => match ($key) {
            // Live classes have their own switches and share this card.
            'actions' => $on('actions') || $on('zoom') || $on('bigbluebutton'),
            'extras' => (bool)$sections,
            default => $on($key),
        });
        $this->available = array_merge($cards, $sections);
        foreach (explode(',', $saved) as $entry) {
            $key = ltrim($entry, '-');
            if (!isset($this->places[$key]) && in_array($key, [...self::CARDS[$view], ...self::SECTIONS[$view]], true)) {
                $this->places[$key] = $key === $entry;
            }
        }
        $previous = '';
        foreach (self::CARDS[$view] as $key) {
            if (!isset($this->places[$key])) {
                $this->insert($key, true, $previous);
            }
            $previous = $key;
        }
    }

    /**
     * The current person's layout for one page, or the standard one when arranging is switched off.
     *
     * @param string $view Page key.
     * @return self
     */
    public static function for_view(string $view): self {
        $saved = self::allowed() ? (string)get_user_preferences(self::PREF_PREFIX . $view, '') : '';
        return new self($view, get_config('local_hnddashboard'), $saved);
    }

    /**
     * Whether people can arrange their own cards on this site.
     *
     * @return bool
     */
    public static function allowed(): bool {
        // The setting has no value until the upgrade has finished. It is on by default.
        return get_config('local_hnddashboard', 'allowarrange') !== '0';
    }

    /**
     * Stop anyone who may not arrange this page.
     *
     * @param string $view Page key.
     */
    public static function require_access(string $view): void {
        if (!self::allowed() || !isset(self::CARDS[$view]) || ($view === 'admin' && !is_siteadmin()) || isguestuser()) {
            throw new \moodle_exception('invalidworkspace', 'local_hnddashboard');
        }
    }

    /**
     * Pages that can be arranged.
     *
     * @return string[]
     */
    public static function views(): array {
        return array_keys(self::CARDS);
    }

    /**
     * Name of a card.
     *
     * @param string $key Card key.
     * @return string
     */
    public static function name(string $key): string {
        return get_string(self::NAMES[$key] ?? $key, 'local_hnddashboard');
    }

    /**
     * Cards on the page, in order.
     *
     * @return string[]
     */
    public function shown(): array {
        return array_values(array_intersect(array_keys($this->places, true, true), $this->available));
    }

    /**
     * Cards and sections this person has hidden.
     *
     * @return string[]
     */
    public function hidden(): array {
        return array_values(array_intersect(array_keys($this->places, false, true), $this->available));
    }

    /**
     * Whether a card or section has to be prepared: the administrator allows it and this person has not hidden it.
     *
     * @param string $key Card key.
     * @return bool
     */
    public function wants(string $key): bool {
        if (!in_array($key, $this->available, true)) {
            return false;
        }
        // A section without a place of its own belongs to the shared card.
        return $this->places[$key] ?? $this->places['extras'];
    }

    /**
     * Whether a card is one of the optional sections.
     *
     * @param string $key Card key.
     * @return bool
     */
    public function is_section(string $key): bool {
        return in_array($key, self::SECTIONS[$this->view], true);
    }

    /**
     * Sections that are not in the shared card, because they have their own card or are hidden.
     *
     * @return string[]
     */
    public function apart(): array {
        return array_values(array_intersect(self::SECTIONS[$this->view], array_keys($this->places)));
    }

    /**
     * Carry out one button of the arranging page.
     *
     * @param string $action One of hide, show, split, join, up and down.
     * @param string $key Card key.
     * @return bool False when there was nothing to do.
     */
    public function change(string $action, string $key): bool {
        if (!in_array($key, $this->available, true)) {
            return false;
        }
        $before = $this->places;
        $section = $this->is_section($key);
        switch ($action) {
            case 'hide':
                $section && !isset($this->places[$key]) ? $this->insert($key, false, 'extras') : $this->places[$key] = false;
                break;
            case 'show':
                $this->show($key);
                break;
            case 'split':
                if ($section && !isset($this->places[$key])) {
                    $this->insert($key, true, $this->last_section());
                }
                break;
            case 'join':
                // While the shared card is hidden, a section put back in it would disappear.
                if ($section && $this->places['extras']) {
                    unset($this->places[$key]);
                }
                break;
            case 'up':
            case 'down':
                $this->move($key, $action === 'up' ? -1 : 1);
                break;
        }
        return $before !== $this->places;
    }

    /**
     * Put the cards in a new order. Cards that are not named keep their place.
     *
     * @param string[] $keys Card keys in the order wanted.
     */
    public function reorder(array $keys): void {
        $keys = array_values(array_unique(array_intersect($keys, $this->shown())));
        $places = [];
        $next = 0;
        foreach ($this->places as $key => $shown) {
            $places[in_array($key, $keys, true) ? $keys[$next++] : $key] = $shown;
        }
        $this->places = $places;
    }

    /**
     * Whether the layout differs from the standard one.
     *
     * @return bool
     */
    public function changed(): bool {
        return (string)$this !== implode(',', self::CARDS[$this->view]);
    }

    /**
     * Remember this layout for the current person. The standard layout needs no record.
     */
    public function save(): void {
        $name = self::PREF_PREFIX . $this->view;
        if ($this->changed()) {
            set_user_preference($name, (string)$this);
        } else {
            unset_user_preference($name);
        }
    }

    /**
     * The layout in the form in which it is saved.
     *
     * @return string
     */
    public function __toString(): string {
        $entries = [];
        foreach ($this->places as $key => $shown) {
            $entries[] = ($shown ? '' : '-') . $key;
        }
        return implode(',', $entries);
    }

    /**
     * Bring back a hidden card.
     *
     * @param string $key Card key.
     */
    private function show(string $key): void {
        if (!isset($this->places[$key])) {
            return;
        }
        if ($this->is_section($key) && !$this->places[$key] && $this->places['extras']) {
            // A section returns to the shared card it came from.
            unset($this->places[$key]);
            return;
        }
        $this->places[$key] = true;
    }

    /**
     * Swap a card with the one before or after it on the page.
     *
     * @param string $key Card key.
     * @param int $step -1 to move it earlier, 1 to move it later.
     */
    private function move(string $key, int $step): void {
        $shown = $this->shown();
        $from = array_search($key, $shown, true);
        if ($from === false || !isset($shown[$from + $step])) {
            return;
        }
        [$shown[$from], $shown[$from + $step]] = [$shown[$from + $step], $shown[$from]];
        $this->reorder($shown);
    }

    /**
     * The shared card, or the last of the sections that follow it.
     *
     * @return string
     */
    private function last_section(): string {
        $keys = array_keys($this->places);
        $at = array_search('extras', $keys, true);
        while (isset($keys[$at + 1]) && $this->is_section($keys[$at + 1])) {
            $at++;
        }
        return $keys[$at];
    }

    /**
     * Add a card after another one.
     *
     * @param string $key Card key.
     * @param bool $shown Whether the card is shown.
     * @param string $after Card that comes before it, or an empty string for the first place.
     */
    private function insert(string $key, bool $shown, string $after): void {
        $at = $after === '' ? 0 : array_search($after, array_keys($this->places), true) + 1;
        $this->places = array_slice($this->places, 0, $at, true) + [$key => $shown] + array_slice($this->places, $at, null, true);
    }
}
