<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use html_writer;

/**
 * Shared summary and status markup for the session dashboards.
 */
final class report_view {
    /** Render a Moodle-themed group of labelled totals. */
    public static function totals(array $counts): string {
        $cards = '';
        foreach ($counts as $label => $count) {
            $cards .= html_writer::div(html_writer::div(
                html_writer::div((string) $count, 'h3 mb-1') . html_writer::div(
                    get_string($label, schedule::COMPONENT), 'text-muted'
                ),
                'card card-body h-100'
            ), 'col');
        }
        return html_writer::div($cards, 'row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3 my-3');
    }

    /** Render the current outcome, with a colour and a text label. */
    public static function status(string $state): string {
        $class = match ($state) {
            'passed' => 'bg-success',
            'failed' => 'bg-danger',
            'pending', 'inprogress' => 'bg-warning text-dark',
            default => 'bg-secondary',
        };
        return html_writer::span(get_string('result_' . $state, schedule::COMPONENT), 'badge ' . $class);
    }
}
