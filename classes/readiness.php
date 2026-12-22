<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/** Read-only screening of selected courses before schedule dates are entered. */
final class readiness {
    public const PAGE_SIZE = 20;

    /** Check a page of courses, returning the first issue and its Moodle link. */
    public static function inspect(array $cohortids, array $courseids, int $stage, int $term = -1): array {
        require_capability('moodle/site:config', \context_system::instance());
        $results = [];
        foreach ($courseids as $courseid) {
            try {
                schedule::plan($cohortids, [$courseid], ['term' => $term], null, $stage);
                $results[$courseid] = null;
            } catch (\dml_missing_record_exception $e) {
                $results[$courseid] = ['code' => 'stale', 'message' => get_string('stale', schedule::COMPONENT), 'link' => ''];
            } catch (\moodle_exception $e) {
                $results[$courseid] = ['code' => $e->errorcode, 'message' => $e->getMessage(), 'link' => $e->link];
            }
        }
        return $results;
    }

    /** Match a browser token to its current selection. */
    public static function selection(string $token): ?array {
        global $SESSION;
        $selection = $SESSION->local_sessionmanager_readiness ?? null;
        return $selection && hash_equals($selection['token'], $token) ? $selection : null;
    }
}
