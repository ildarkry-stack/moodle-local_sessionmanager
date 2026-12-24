<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use mod_quiz\quiz_settings;

/**
 * Read-only views of assessment results in the Moodle gradebook.
 */
final class session_report {
    public const STATES = ['passed', 'failed', 'pending', 'inprogress', 'notstarted', 'unclassified'];

    /** Courses in a category, optionally including descendants. */
    public static function courses(int $categoryid, bool $children): array {
        global $DB;
        $category = \core_course_category::get($categoryid, MUST_EXIST, true);
        $ids = $children ? array_merge([$categoryid], $category->get_all_children_ids()) : [$categoryid];
        return $DB->get_records_list('course', 'category', $ids, 'fullname, id', 'id,fullname,shortname,visible');
    }

    /** Limit a category to courses with active enrolments from the chosen audience. */
    public static function scoped_courses(int $categoryid, bool $children, int $cohortid, int $userid): array {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        if (!$cohortid && !$userid) {
            return $categoryid ? self::courses($categoryid, $children) : [];
        }
        $params = ['nowstart' => time(), 'nowend' => time(), 'site' => SITEID,
            'active' => ENROL_USER_ACTIVE, 'enabled' => ENROL_INSTANCE_ENABLED];
        $where = 'e.status = :enabled AND ue.status = :active AND ue.timestart <= :nowstart
                  AND (ue.timeend = 0 OR ue.timeend > :nowend)';
        if ($cohortid) {
            $where .= ' AND EXISTS (SELECT 1 FROM {cohort_members} m WHERE m.userid = ue.userid AND m.cohortid = :scopegroup)';
            $params['scopegroup'] = $cohortid;
        }
        if ($userid) {
            $where .= ' AND ue.userid = :scopeuser';
            $params['scopeuser'] = $userid;
        }
        $courses = $DB->get_records_sql("SELECT c.id, c.fullname, c.shortname, c.visible
                                         FROM {course} c
                                        WHERE c.id <> :site AND EXISTS (
                                              SELECT 1 FROM {enrol} e JOIN {user_enrolments} ue ON ue.enrolid = e.id
                                               WHERE e.courseid = c.id AND $where)
                                     ORDER BY c.fullname, c.id", $params);
        return $categoryid ? array_intersect_key($courses, self::courses($categoryid, $children)) : $courses;
    }

    /** Resolve report targets, preferring the latest applied stage mapping over conventional IDs or names. */
    public static function targets(int $courseid): array {
        global $DB;
        $quizzes = schedule::quizzes($courseid);
        $saved = $DB->get_records_sql(
            'SELECT ch.id, ch.stage, ch.quizid
               FROM {' . schedule::CHANGE . '} ch
               JOIN (
                    SELECT MAX(history.id) AS id
                      FROM {' . schedule::CHANGE . '} history
                      JOIN {' . schedule::BATCH . '} b ON b.id = history.batchid
                     WHERE history.courseid = ? AND history.assignid = 0 AND history.stage > 0 AND b.timerolledback = 0
                  GROUP BY history.stage
               ) latest ON latest.id = ch.id', [$courseid]
        );
        $latest = [];
        foreach ($saved as $row) {
            $latest[(int) $row->stage] ??= (int) $row->quizid;
        }
        $resolved = [];
        foreach (array_keys(schedule::STAGES) as $stage) {
            $id = $latest[$stage] ?? schedule::match_quiz($quizzes, $stage);
            if (isset($quizzes[$id])) {
                $resolved[$stage] = $id;
            }
        }
        $counts = array_count_values($resolved);
        $resolved = array_filter($resolved, static fn($id) => $counts[$id] === 1);
        return array_map(static fn($id) => $quizzes[$id], $resolved);
    }

    /** Build the current user's view without exposing hidden activities or results. */
    public static function student(): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/gradelib.php');
        $rows = [];
        foreach (enrol_get_my_courses('showgrades', 'fullname ASC') as $course) {
            $context = \context_course::instance($course->id);
            if (empty($course->visible) || !is_enrolled($context, $USER, '', true)) {
                continue;
            }
            $targets = self::targets((int) $course->id);
            $targets = array_filter($targets, static fn($cm) =>
                $cm->uservisible && has_capability('mod/quiz:attempt', \context_module::instance($cm->id)));
            if (!$targets) {
                continue;
            }
            [$items, $grades, $attempts] = self::evidence(array_map(static fn($cm) => $cm->instance, $targets), (int) $USER->id);
            $cangrade = $course->showgrades && has_capability('moodle/grade:view', $context);
            $stages = [];
            foreach ($targets as $stage => $cm) {
                $quizid = (int) $cm->instance;
                $quiz = quiz_settings::create($quizid, (int) $USER->id)->get_quiz();
                $stages[$stage] = [
                    'cmid' => (int) $cm->id,
                    'name' => $cm->name,
                    'opens' => (int) $quiz->timeopen,
                    'closes' => (int) $quiz->timeclose,
                    'status' => self::stage_state($items[$quizid] ?? null, $cangrade ? ($grades[$USER->id][$quizid] ?? null) : null,
                        $attempts[$USER->id][$quizid] ?? [], true),
                ];
            }
            $rows[] = ['course' => $course, 'state' => self::course_state(array_column($stages, 'status')), 'stages' => $stages];
        }
        return $rows;
    }

    /** Aggregate unique active learners across the chosen courses and collect course-level details. */
    public static function administration(array $courses, string $filter, int $page, int $pagesize,
            int $cohortid = 0, int $userid = 0): array {
        global $CFG, $DB;
        require_capability('moodle/site:config', \context_system::instance());
        require_once($CFG->libdir . '/gradelib.php');
        $students = [];
        $rows = [];
        $covered = 0;
        $issues = [];
        $totalrows = 0;
        $offset = $page * $pagesize;
        $members = $cohortid ? $DB->get_records('cohort_members', ['cohortid' => $cohortid], '', 'userid') : [];
        if ($userid && $cohortid && !isset($members[$userid])) {
            $courses = [];
        }
        foreach ($courses as $course) {
            $targets = self::targets((int) $course->id);
            $missing = array_diff_key(schedule::STAGES, $targets);
            if ($missing) {
                $issues[$course->id] = ['course' => $course, 'stages' => array_keys($missing)];
            }
            if (!isset($targets[1])) {
                continue;
            }
            $covered++;
            $users = get_enrolled_users(\context_course::instance($course->id), 'mod/quiz:attempt', 0,
                'u.id,u.firstname,u.lastname,u.firstnamephonetic,u.lastnamephonetic,u.middlename,u.alternatename,u.suspended',
                'u.lastname,u.firstname,u.id', 0, 0, true);
            if ($cohortid) {
                $users = array_intersect_key($users, $members);
            }
            if ($userid) {
                $users = array_intersect_key($users, [$userid => true]);
            }
            if (!$users) {
                continue;
            }
            [$items, $grades, $attempts] = self::evidence(array_map(static fn($cm) => $cm->instance, $targets), $userid);
            foreach ($users as $user) {
                if ($user->suspended) {
                    continue;
                }
                $results = [];
                $resits = [];
                foreach ($targets as $stage => $cm) {
                    $quizid = (int) $cm->instance;
                    $attempt = $attempts[$user->id][$quizid] ?? [];
                    $results[] = self::stage_state($items[$quizid] ?? null, $grades[$user->id][$quizid] ?? null, $attempt, false);
                    if ($stage > 1 && !empty($attempt['submitted'])) {
                        $resits[$stage] = $attempt['submitted'];
                    }
                }
                $state = self::course_state($results);
                $students[$user->id] ??= ['allpassed' => true, 'failed' => false, 'resat' => false];
                $students[$user->id]['allpassed'] = $students[$user->id]['allpassed'] && $state === 'passed';
                $students[$user->id]['failed'] = $students[$user->id]['failed'] || $state === 'failed';
                $students[$user->id]['resat'] = $students[$user->id]['resat'] || (bool) $resits;
                if ($filter === '' || ($filter === 'resat' && $resits) || $filter === $state) {
                    if ($totalrows >= $offset && count($rows) < $pagesize) {
                        $rows[] = ['course' => $course, 'user' => $user, 'state' => $state, 'resits' => $resits];
                    }
                    $totalrows++;
                }
            }
        }
        return [
            'enrolled' => count($students),
            'allpassed' => count(array_filter($students, static fn($u) => $u['allpassed'])),
            'failed' => count(array_filter($students, static fn($u) => $u['failed'])),
            'resat' => count(array_filter($students, static fn($u) => $u['resat'])),
            'courses' => $covered, 'issues' => $issues, 'rows' => $rows, 'rowcount' => $totalrows,
        ];
    }

    /** Read quiz grade items, published grades and attempt evidence in bounded per-course queries. */
    private static function evidence(array $quizids, int $userid = 0): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED, 'stage');
        $items = $DB->get_records_select('grade_items',
            "iteminstance $in AND itemtype = 'mod' AND itemmodule = 'quiz' AND itemnumber = 0",
            $params, 'id', 'id,iteminstance,gradetype,gradepass,hidden,needsupdate');
        $byquiz = array_column($items, null, 'iteminstance');
        $grades = [];
        if ($items) {
            [$itemin, $itemparams] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'gradeitem');
            $where = "itemid $itemin";
            if ($userid) {
                $where .= ' AND userid = :gradeuser';
                $itemparams['gradeuser'] = $userid;
            }
            $records = $DB->get_records_select('grade_grades', $where, $itemparams, '', 'id,itemid,userid,finalgrade,hidden');
            foreach ($records as $record) {
                $grades[$record->userid][$items[$record->itemid]->iteminstance] = $record;
            }
        }
        $where = "quiz $in AND preview = 0 AND state IN ('finished', 'inprogress', 'overdue')";
        if ($userid) {
            $where .= ' AND userid = :attemptuser';
            $params['attemptuser'] = $userid;
        }
        $attempts = [];
        $records = $DB->get_recordset_select('quiz_attempts', $where, $params, '', 'id,quiz,userid,state');
        try {
            foreach ($records as $record) {
                $key = $record->state === 'finished' ? 'submitted' : 'active';
                $previous = $attempts[$record->userid][$record->quiz][$key] ?? 0;
                $attempts[$record->userid][$record->quiz][$key] = $previous + 1;
            }
        } finally {
            $records->close();
        }
        return [$byquiz, $grades, $attempts];
    }

    /** Classify using Moodle's gradebook and a configured passing grade. */
    public static function stage_state(?\stdClass $item, ?\stdClass $grade, array $attempt, bool $forstudent): string {
        $completed = !empty($attempt['submitted']);
        $active = !empty($attempt['active']);
        $value = $grade->finalgrade ?? null;
        $hidden = static fn(int $value): bool => $value === 1 || $value > time();
        if ($forstudent && ($hidden((int) ($item->hidden ?? 0)) || $hidden((int) ($grade->hidden ?? 0)))) {
            $value = null;
        }
        if (($completed || $value !== null) && (!$item || (int) $item->gradetype !== GRADE_TYPE_VALUE ||
                (float) $item->gradepass <= 0)) {
            return 'unclassified';
        }
        if ($value !== null && empty($item->needsupdate) && (float) $value >= (float) $item->gradepass) {
            return 'passed';
        }
        if ($active) {
            return 'inprogress';
        }
        if ($value !== null && empty($item->needsupdate)) {
            return 'failed';
        }
        return $completed || $value !== null ? 'pending' : 'notstarted';
    }

    /** A course is passed if any of its visible or reportable stages is passed. */
    public static function course_state(array $states): string {
        foreach (['passed', 'inprogress', 'pending', 'failed', 'unclassified'] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }
        return 'notstarted';
    }
}
