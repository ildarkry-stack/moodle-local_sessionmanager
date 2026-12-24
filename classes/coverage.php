<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/** Live inventory of group quiz dates, independent of the current selection in the wizard. */
final class coverage {
    public const STATES = ['dated', 'missingdates', 'expired', 'checkquiz', 'checksync', 'hiddenitem', 'invaliddates'];

    /** Yield group-course-stage rows in batches without loading student records. */
    public static function rows(int $period, int $stage, int $category, string $query = ''): \Generator {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        if (!enrol_is_enabled('cohort')) {
            return;
        }
        $where = 'id > ?';
        $params = [];
        if ($query !== '') {
            $like = '%' . $DB->sql_like_escape($query) . '%';
            $where .= ' AND (' . $DB->sql_like('name', '?', false) . ' OR ' . $DB->sql_like('idnumber', '?', false) . ')';
            $params = [$like, $like];
        }
        $cursor = 0;
        $now = time();
        while ($groups = $DB->get_records_select('cohort', $where, array_merge([$cursor], $params), 'id', 'id,name', 0, 100)) {
            $ids = array_keys($groups);
            $cursor = max($ids);
            $states = terms::load($ids);
            [$in, $args] = $DB->get_in_or_equal($ids);
            $links = $DB->get_records_sql("SELECT e.id,e.courseid,e.customint1,e.customint2,c.fullname,c.visible,
                    c.category,cc.path,g.id AS localid
                FROM {enrol} e JOIN {course} c ON c.id=e.courseid
                JOIN {course_categories} cc ON cc.id=c.category
                LEFT JOIN {groups} g ON g.id=e.customint2 AND g.courseid=c.id
                WHERE e.customint1 $in AND e.enrol=? AND e.status=? AND c.id<>?
                ORDER BY e.customint1,e.courseid,e.id",
                array_merge($args, ['cohort', ENROL_INSTANCE_ENABLED, SITEID]));
            $courses = [];
            foreach ($links as $link) {
                $gid = (int)$link->customint1;
                $cid = (int)$link->courseid;
                $key = $states[$gid]['courses'][$cid] ?? 0;
                $path = array_map('intval', explode('/', trim($link->path, '/')));
                if (($category && !in_array($category, $path, true)) || ($period !== -1 && $key !== $period)) {
                    continue;
                }
                $link->period = $key;
                $link->faculty = $category ? ($path[array_search($category, $path, true) + 1] ?? $category) : $path[0];
                if (isset($courses[$cid][$gid])) {
                    $link->localid = null;
                }
                $courses[$cid][$gid] = $link;
            }
            foreach (array_chunk($courses, 100, true) as $chunk) {
                yield from self::inspect($chunk, $groups, $stage, $now);
            }
        }
    }

    /** Join live overrides and the latest manual mapping for each pair. */
    private static function inspect(array $chunk, array $groups, int $stage, int $now): \Generator {
        global $DB;
        [$in, $args] = $DB->get_in_or_equal(array_keys($chunk));
        [$gin, $gargs] = $DB->get_in_or_equal(array_keys($groups));
        $quizzes = $overrides = $saved = $sources = [];
        $sql = "SELECT q.id,q.course,q.name,q.timeopen,q.timeclose,cm.visible,cm.idnumber
                  FROM {quiz} q JOIN {course_modules} cm ON cm.instance=q.id AND cm.course=q.course
                  JOIN {modules} m ON m.id=cm.module
                 WHERE q.course $in AND m.name=? AND cm.deletioninprogress=0";
        foreach ($DB->get_records_sql($sql, array_merge($args, ['quiz'])) as $q) {
            $quizzes[$q->course][$q->id] = $q;
        }
        $sql = "SELECT o.id,o.quiz,o.groupid,o.timeopen,o.timeclose
                  FROM {quiz_overrides} o JOIN {quiz} q ON q.id=o.quiz
                 WHERE q.course $in AND o.groupid IS NOT NULL";
        foreach ($DB->get_records_sql($sql, $args) as $o) {
            $overrides[$o->quiz][$o->groupid][] = $o;
        }
        // Use the same signed keys as the course picker, even when both modules have the same instance ID.
        $sql = "SELECT a.id,a.course,a.name,a.allowsubmissionsfromdate AS timeopen,a.duedate AS timeclose,
                       cm.visible,cm.idnumber,m.name AS modname
                  FROM {assign} a JOIN {course_modules} cm ON cm.instance=a.id AND cm.course=a.course
                  JOIN {modules} m ON m.id=cm.module
                 WHERE a.course $in AND m.name=? AND cm.deletioninprogress=0";
        foreach ($DB->get_records_sql($sql, array_merge($args, ['assign'])) as $a) {
            $quizzes[$a->course][-(int) $a->id] = $a;
        }
        $sql = "SELECT o.id,o.assignid,o.groupid,o.allowsubmissionsfromdate AS timeopen,o.duedate AS timeclose
                  FROM {assign_overrides} o JOIN {assign} a ON a.id=o.assignid
                 WHERE a.course $in AND o.groupid IS NOT NULL";
        foreach ($DB->get_records_sql($sql, $args) as $override) {
            $overrides[-(int) $override->assignid][$override->groupid][] = $override;
        }
        $sql = "SELECT h.id,h.courseid,h.cohortid,h.stage,h.quizid,h.assignid FROM {local_sessionmanager_change} h
                  JOIN {local_sessionmanager_batch} b ON b.id=h.batchid
                 WHERE h.courseid $in AND h.cohortid $gin AND b.timerolledback=0 AND h.stage>0 ORDER BY h.id DESC";
        foreach ($DB->get_records_sql($sql, array_merge($args, $gargs)) as $row) {
            $saved[$row->courseid][$row->cohortid][$row->stage] ??= $row->assignid ? -(int) $row->assignid : (int) $row->quizid;
        }
        $sql = "SELECT id,customint2 FROM {enrol} WHERE courseid $in AND customint2>0 AND enrol IN (?,?)";
        foreach ($DB->get_records_sql($sql, array_merge($args, ['cohort', 'meta'])) as $source) {
            $sources[$source->customint2] = ($sources[$source->customint2] ?? 0) + 1;
        }
        foreach ($chunk as $cid => $pairs) {
            $auto = [];
            foreach (schedule::STAGES as $n => $unused) {
                $auto[$n] = schedule::match_quiz($quizzes[$cid] ?? [], $n);
            }
            foreach ($pairs as $gid => $link) {
                $targets = ($saved[$cid][$gid] ?? []) + $auto;
                $counts = array_count_values($targets);
                foreach (schedule::STAGES as $n => $unused) {
                    if ($stage && $stage !== $n) {
                        continue;
                    }
                    $qid = $targets[$n];
                    $quiz = $quizzes[$cid][$qid] ?? null;
                    $local = (int)$link->localid;
                    $matches = $overrides[$qid][$local] ?? [];
                    $open = $close = 0;
                    if (!$local || ($sources[$local] ?? 0) !== 1) {
                        $status = 'checksync';
                    } else if (!$quiz || $counts[$qid] !== 1) {
                        $status = 'checkquiz';
                    } else if (!$link->visible || !$quiz->visible) {
                        $status = 'hiddenitem';
                    } else {
                        [$status, $open, $close] = self::window($quiz, $matches, $now);
                    }
                    yield ['faculty' => $link->faculty, 'category' => $link->category, 'period' => $link->period,
                        'gid' => $gid, 'cohort' => $groups[$gid]->name, 'cid' => $cid, 'course' => $link->fullname,
                        'stage' => $n, 'quiz' => $quiz->name ?? '', 'state' => $status, 'open' => $open, 'close' => $close];
                }
            }
        }
    }

    /** General quiz dates alone and attempt-only overrides are not group date assignments. */
    public static function window(\stdClass $quiz, array $matches, int $now): array {
        if (count($matches) > 1) {
            return ['invaliddates', 0, 0];
        }
        $row = reset($matches);
        if (!isset($row->timeopen) && !isset($row->timeclose)) {
            return ['missingdates', 0, 0];
        }
        $open = (int)($row->timeopen ?? $quiz->timeopen);
        $close = (int)($row->timeclose ?? $quiz->timeclose);
        if ($open <= 0 || $close <= $open) {
            return ['invaliddates', $open, $close];
        }
        return [$close <= $now ? 'expired' : 'dated', $open, $close];
    }

    /** Shift the original wall clock by calendar days and reject incomplete or inconsistent templates. */
    public static function shift(array $changes, array $ids, int $days, \DateTimeZone $zone): array {
        $windows = [];
        $stages = [];
        foreach ($changes as $change) {
            $gid = (int)$change->cohortid;
            $n = (int)$change->stage;
            if (!in_array($gid, $ids, true)) {
                continue;
            }
            if (!isset(schedule::STAGES[$n]) || abs($days) > 3660) {
                throw new \moodle_exception('badtemplate', schedule::COMPONENT);
            }
            $dates = [];
            foreach ([$change->newopen, $change->newclose] as $timestamp) {
                $local = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
                $day = $local->modify("$days days")->format('Y-m-d');
                $dates[] = schedule::parse_time($day . $local->format(' H:i'), $zone);
            }
            if ($dates[0] >= $dates[1] || $dates[1] <= time() ||
                    (isset($windows[$gid][$n]) && $windows[$gid][$n] !== $dates)) {
                throw new \moodle_exception('badtemplate', schedule::COMPONENT);
            }
            $windows[$gid][$n] = $dates;
            $stages[$n] = true;
        }
        foreach ($ids as $id) {
            if (empty($windows[$id]) || array_diff_key($stages, $windows[$id])) {
                throw new \moodle_exception('badtemplate', schedule::COMPONENT);
            }
            ksort($windows[$id]);
        }
        return $windows;
    }
}
