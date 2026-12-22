<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use html_writer;
use moodle_url;

/** Shared, page-based navigation for the session manager. */
final class interface_view {
    /** Decorative line icons. Each link also has an accessible text label. */
    private const ICONS = [
        'index' => 'M5 5h14q2 0 2 2v12q0 2-2 2H5q-2 0-2-2V7q0-2 2-2ZM7 3v4m10-4v4M3 10h18m-13 5 3 3 5-5',
        'coverage' => 'M3 4h18v16H3ZM7 12l3 3 7-7',
        'terms' => 'M2 8l10-5 10 5-10 5ZM6 10v6q6 5 12 0v-6m4-2v8',
        'queue' => 'M9 6h12M9 12h12M9 18h12M3 5l1 1 2-2M3 11l1 1 2-2M3 18h2',
        'history' => 'M3 4v6h6M3 10a9 9 0 1 1 2 8M12 7v5l3 2',
        'statistics' => 'M4 3v17h17M9 15v-4m5 4V5m5 10V8',
    ];

    /** Open the isolated plugin area and draw links only for the current audience. */
    public static function open(string $page, string $title): string {
        $student = in_array($page, ['my_session', 'myterms'], true);
        $items = $student ? ['my_session', 'myterms'] : ['index', 'terms', 'coverage', 'queue', 'history', 'statistics'];
        $out = html_writer::start_div('lsm-ui lsm-' . $page);
        $out .= html_writer::tag('h2', $title, ['class' => 'lsm-title']);
        $out .= html_writer::start_tag('nav', ['class' => 'lsm-nav', 'aria-label' => $title]);
        foreach ($items as $item) {
            $icon = $student ? ($item === 'myterms' ? 'terms' : 'index') : $item;
            $url = new moodle_url('/local/sessionmanager/' . ($student ? 'mysession' : $item) . '.php',
                $item === 'myterms' ? ['courses' => 1] : []);
            $attributes = ['class' => 'lsm-tab'];
            if ($page === $item || ($page === 'readiness' && $item === 'index')) {
                $attributes['aria-current'] = $page === 'readiness' ? 'location' : 'page';
            }
            $svg = '<svg aria-hidden="true" focusable="false" width="19" height="19" viewBox="0 0 24 24" ' .
                'fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' .
                '<path d="' . self::ICONS[$icon] . '"/></svg>';
            $label = get_string($student ? $item : 'nav' . $item, schedule::COMPONENT);
            $out .= html_writer::link($url, $svg . html_writer::span($label), $attributes);
        }
        return $out . html_writer::end_tag('nav');
    }
}
