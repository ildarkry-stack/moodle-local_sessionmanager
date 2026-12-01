<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/**
 * Paginated cohort search for the scheduler.
 */
final class cohort_picker {
    public const PAGE_SIZE = 25;

    /** Return the current page, total count and corrected page number. */
    public static function search(string $query, int $page): array {
        global $DB;
        $where = '1 = 1';
        $params = [];
        if (preg_match('/^#([1-9][0-9]*)$/D', $query, $match)) {
            $where = 'id = :cohortid';
            $params['cohortid'] = (int) $match[1];
        } else if ($query !== '') {
            $where = '(' . $DB->sql_like('name', ':cohortname', false) . ' OR ' .
                $DB->sql_like('idnumber', ':idnumber', false) . ')';
            $params['cohortname'] = '%' . $DB->sql_like_escape($query) . '%';
            $params['idnumber'] = $params['cohortname'];
            if (ctype_digit($query)) {
                $where .= ' OR id = :cohortid';
                $params['cohortid'] = (int) $query;
            }
        }
        $count = $DB->count_records_select('cohort', $where, $params);
        $page = max(0, min($page, intdiv(max(0, $count - 1), self::PAGE_SIZE)));
        $records = $DB->get_records_select('cohort', $where, $params, 'name ASC, id ASC', 'id,name,idnumber',
            $page * self::PAGE_SIZE, self::PAGE_SIZE);
        return [$records, $count, $page];
    }

    /** Format a plain-text label for display and selection. */
    public static function label(\stdClass $cohort): string {
        return $cohort->name . ' (#' . $cohort->id . ($cohort->idnumber ? ', ' . $cohort->idnumber : '') . ')';
    }
}
