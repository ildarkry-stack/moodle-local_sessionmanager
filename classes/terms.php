<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/** Semester calendars and persistent cohort-specific course assignments. */
final class terms {
    public const TABLE = 'local_sessionmanager_term';
    public const EMPTYDATA = ['revision' => 0, 'format' => 2, 'start' => 1, 'anchor' => 0, 'courses' => [], 'manual' => []];

    /** Load the latest revisions in one query. */
    public static function load(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids);
        $sql = "SELECT t.cohortid, t.id, t.payload FROM {local_sessionmanager_term} t
                 WHERE t.id IN (SELECT MAX(id) FROM {local_sessionmanager_term}
                                WHERE cohortid $in GROUP BY cohortid)";
        $result = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $result[$row->cohortid] = ['revision' => (int)$row->id] +
                self::upgrade(json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR));
        }
        return $result;
    }

    /** Month-day boundaries repeat in the site timezone, including across New Year. */
    public static function boundaries(): array {
        return explode(',', get_config(schedule::COMPONENT, 'boundaries') ?: '08-01,02-15');
    }

    /** Reject ambiguous seasons and dates which do not exist every year. */
    public static function valid(string $autumn, string $spring): bool {
        foreach ([$autumn, $spring] as $date) {
            if (!preg_match('/^(\d{2})-(\d{2})$/D', $date, $parts) || !checkdate($parts[1], $parts[2], 2025)) {
                return false;
            }
        }
        return $spring < $autumn;
    }

    /** Consecutive half-year keys keep gaps in numbering without generating semesters. */
    public static function period(int $timestamp, ?array $dates = null): int {
        if ($timestamp <= 0) {
            return 0;
        }
        [$autumn, $spring] = $dates ?? self::boundaries();
        $date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(\core_date::get_server_timezone()));
        $key = 2 * (int)$date->format('Y');
        $day = $date->format('m-d');
        return $day >= $autumn ? $key : ($day >= $spring ? $key - 1 : $key - 2);
    }

    /** Human-readable academic year. */
    public static function label(int $key): string {
        if (!$key) {
            return get_string('termunset', schedule::COMPONENT);
        }
        $year = intdiv($key, 2);
        return get_string($key % 2 ? 'springperiod' : 'autumnperiod', schedule::COMPONENT, $year . '/' . ($year + 1));
    }

    /** Count distinct courses once per cohort, ignoring disconnected history. */
    public static function overview(array $instances, array $states, int $active): array {
        $seen = [];
        $counts = [];
        foreach ($instances as $item) {
            $id = (int)$item->customint1;
            $cid = (int)$item->courseid;
            if (isset($seen[$id][$cid])) {
                continue;
            }
            $seen[$id][$cid] = true;
            $counts[$id] ??= ['total' => 0, 'active' => 0, 'missing' => 0];
            $period = $states[$id]['courses'][$cid] ?? 0;
            $counts[$id]['total']++;
            $counts[$id]['active'] += (int)($period === $active);
            $counts[$id]['missing'] += (int)!$period;
        }
        return $counts;
    }

    /** Administrative choices only. Student sections are derived from visible courses. */
    public static function options(): array {
        $now = self::period(time());
        $options = [];
        for ($key = $now + 2; $key >= 3940; $key--) {
            $options[$key] = self::label($key);
        }
        return $options;
    }

    /** Interpret legacy numbered assignments using the middle of their original date range. */
    public static function upgrade(array $data): array {
        if (isset($data['format'])) {
            return $data + self::EMPTYDATA;
        }
        $state = self::EMPTYDATA;
        $zone = new \DateTimeZone(\core_date::get_server_timezone());
        $map = [];
        foreach ($data['calendar'] ?? [] as $n => [$from, $to]) {
            $a = new \DateTimeImmutable($from, $zone);
            $b = new \DateTimeImmutable($to, $zone);
            $map[$n] = self::period(intdiv($a->getTimestamp() + $b->getTimestamp(), 2));
            if (!$state['anchor']) {
                $state['anchor'] = $map[$n];
                $state['start'] = (int)$n;
            }
        }
        foreach ($data['courses'] ?? [] as $cid => $number) {
            $state['courses'][$cid] = $map[$number] ?? 0;
            if (!empty($data['manual'][$cid]) || !$state['courses'][$cid]) {
                $state['manual'][$cid] = true;
            }
        }
        $state['legacy'] = true;
        return $state;
    }

    /** Preserve existing assignments even after re-enrolment. */
    public static function fill(array $data, array $instances): array {
        $dates = self::boundaries();
        foreach ($instances as $instance) {
            $id = (int)$instance->courseid;
            if (!isset($data['courses'][$id])) {
                $term = self::period((int)$instance->timecreated, $dates);
                if ($term) {
                    $data['courses'][$id] = $term;
                }
            }
        }
        $known = array_filter($data['courses']);
        if ($known && !$data['anchor']) {
            $data['anchor'] = min($known);
        }
        return $data;
    }

    /** Append a snapshot under the scheduler lock. */
    public static function save(int $id, array $data): void {
        global $DB;
        unset($data['revision'], $data['legacy']);
        $DB->insert_record(self::TABLE, ['cohortid' => $id, 'timecreated' => time(),
            'payload' => json_encode($data, JSON_THROW_ON_ERROR)]);
    }

    /** Apply identical selection rules on screen and in the queue. */
    public static function filter(array $instances, int $scope, ?array $states = null): array {
        if ($scope === -1) {
            return $instances;
        }
        $states ??= self::load(array_values(array_unique(array_column($instances, 'customint1'))));
        $target = $scope ?: self::period(time());
        foreach ($instances as $key => $instance) {
            $state = $states[$instance->customint1] ?? self::EMPTYDATA;
            if ($target < 3940 || ($state['courses'][$instance->courseid] ?? 0) !== $target) {
                unset($instances[$key]);
            } else {
                $instance->semester = $target;
            }
        }
        return $instances;
    }

    /** Only active synchronisations actually used by this student can provide a period. */
    public static function student(array $courses): array {
        global $DB, $USER;
        $links = [];
        if ($courses && enrol_is_enabled('cohort')) {
            $now = time();
            $links = $DB->get_records_sql("SELECT e.id, e.courseid, e.customint1
                    FROM {user_enrolments} ue
                    JOIN {enrol} e ON e.id = ue.enrolid
                    JOIN {cohort_members} m ON m.cohortid = e.customint1 AND m.userid = ue.userid
                   WHERE ue.userid = ? AND ue.status = ? AND e.status = ? AND e.enrol = ?
                     AND ue.timestart <= ? AND (ue.timeend = 0 OR ue.timeend > ?)",
                [$USER->id, ENROL_USER_ACTIVE, ENROL_INSTANCE_ENABLED, 'cohort', $now, $now]);
        }
        $states = self::load(array_values(array_unique(array_column($links, 'customint1'))));
        return self::group($courses, $links, $states);
    }

    /** Intersect actual visible courses with assignments. Conflicting links stay unclassified. */
    public static function group(array $courses, array $links, array $states): array {
        $matches = [];
        foreach ($links as $link) {
            $state = $states[$link->customint1] ?? self::EMPTYDATA;
            $period = $state['courses'][$link->courseid] ?? 0;
            if ($period) {
                $number = $state['anchor'] ? $state['start'] + $period - $state['anchor'] : 0;
                $matches[$link->courseid][$period][max(0, $number)] = true;
            }
        }
        $result = [];
        foreach ($courses as $course) {
            if (empty($course->visible)) {
                continue;
            }
            $match = $matches[$course->id] ?? [];
            $period = count($match) === 1 ? array_key_first($match) : 0;
            $result[$period]['courses'][$course->id] = $course;
            $result[$period]['numbers'] = ($result[$period]['numbers'] ?? []) + ($match[$period] ?? [0 => true]);
        }
        krsort($result);
        return $result;
    }
}
