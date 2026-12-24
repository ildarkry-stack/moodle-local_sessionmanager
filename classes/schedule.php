<?php
// This file is part of Moodle - https://moodle.org/.
//
// This program is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License, version 3 or later.
// See LICENSE for details.

namespace local_sessionmanager;

use DateTimeImmutable;
use DateTimeZone;
use mod_quiz\quiz_settings;
use moodle_exception;

/**
 * Builds, applies and reverses batches of quiz group dates.
 */
final class schedule {
    public const COMPONENT = 'local_sessionmanager';
    public const BATCH = 'local_sessionmanager_batch';
    public const CHANGE = 'local_sessionmanager_change';
    public const STAGES = [
        1 => 'итоговый тест',
        2 => 'итоговый тест пересдача 1',
        3 => 'итоговый тест пересдача 2',
    ];
    public const STAGE_IDNUMBERS = [1 => 'exam', 2 => 'resit1', 3 => 'resit2'];

    /** Return a stage number only for an exact match after normalisation. */
    public static function stage(string $name): int {
        $name = html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', \core_text::strtolower($name));
        return (int) array_search(trim($name), self::STAGES, true);
    }

    /** Parse local wall time, rejecting invalid dates and ambiguous DST times. */
    public static function parse_time(string $value, DateTimeZone $zone): int {
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new DateTimeZone('UTC'));
        if (!$wall || $wall->format('Y-m-d H:i') !== $value) {
            throw new moodle_exception('baddate', self::COMPONENT, '', $value);
        }
        $timestamp = $wall->getTimestamp();
        $local = $wall->setTimezone($zone);
        $transitions = $zone->getTransitions($timestamp - 172800, $timestamp + 172800);
        $offsets = $transitions ? array_unique(array_column($transitions, 'offset')) : [$local->getOffset()];
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = $timestamp - $offset;
            if ($local->setTimestamp($candidate)->format('Y-m-d H:i') === $value) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw new moodle_exception('baddate', self::COMPONENT, '', $value);
        }
        return $matches[0];
    }

    /** Format a Unix timestamp in the explicitly selected zone. */
    public static function format_time(int $value, DateTimeZone $zone): string {
        return (new DateTimeImmutable('@' . $value))->setTimezone($zone)->format('Y-m-d H:i P');
    }

    /** Find enabled cohort enrolments, keyed by instance ID. */
    public static function instances(array $cohortids): array {
        global $DB;
        if (!$cohortids || !enrol_is_enabled('cohort')) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($cohortids);
        return $DB->get_records_select('enrol', "enrol = ? AND status = ? AND customint1 $in AND courseid <> ?",
            array_merge(['cohort', ENROL_INSTANCE_ENABLED], $params, [SITEID]), 'courseid, id');
    }

    /** Find existing quiz activities in one course. */
    public static function quizzes(int $courseid): array {
        return array_filter(get_fast_modinfo($courseid)->get_instances_of('quiz'), static fn($cm) => !$cm->deletioninprogress);
    }

    /** Keep quiz keys compatible with saved schedules. Negative keys select assignments in the same course. */
    public static function activities(int $courseid): array {
        $activities = self::quizzes($courseid);
        foreach (get_fast_modinfo($courseid)->get_instances_of('assign') as $cm) {
            if (!$cm->deletioninprogress) {
                $activities[-(int) $cm->instance] = $cm;
            }
        }
        return $activities;
    }

    /** Resolve an automatic match by Moodle activity ID number, then by name. */
    public static function match_quiz(array $quizzes, int $stage, ?string $idnumber = null): int {
        $idnumber ??= self::STAGE_IDNUMBERS[$stage];
        // The default exam window can target a written assignment in another course.
        $byid = array_filter($quizzes, static function ($cm) use ($stage, $idnumber) {
            $number = trim((string) $cm->idnumber);
            if ($stage === 1 && $idnumber === self::STAGE_IDNUMBERS[1] && ($cm->modname ?? '') === 'assign' &&
                    $number === 'coursework') {
                return true;
            }
            return $idnumber !== '' && $number === $idnumber;
        });
        $byname = array_filter($quizzes, static function ($cm) use ($stage) {
            $name = $cm->name;
            if (($cm->modname ?? '') === 'assign') {
                $name = preg_replace('/^(итоговое задание|экзаменационное задание|задание)(?=$|[\s. —-])/iu', 'итоговый тест', trim($name));
            }
            return self::stage($name) === $stage;
        });
        if (count($byid) > 1 || ($byid && count($byname) === 1 && key($byid) !== key($byname))) {
            return 0;
        }
        if (count($byid) === 1) {
            return (int) key($byid);
        }
        return count($byname) === 1 ? (int) key($byname) : 0;
    }

    /** Collect the first blocking issue in each course for the read-only readiness report. */
    public static function course_issues(array $cohortids, array $courseids, array $mapping, array $windows): array {
        $links = [];
        foreach (terms::filter(self::instances($cohortids), $mapping['term'] ?? -1) as $instance) {
            $links[$instance->courseid][(int) $instance->customint1] = (int) $instance->customint1;
        }
        $issues = [];
        foreach ($courseids as $courseid) {
            try {
                self::plan(array_values($links[$courseid] ?? []), [$courseid], $mapping, $windows);
            } catch (moodle_exception $e) {
                $issues[$courseid] = $e->getMessage();
            }
        }
        return $issues;
    }

    /** Validate all selected cohort-course pairs and prepare the exact rows for confirmation. */
    public static function plan(array $cohortids, array $courseids, array $mapping, ?array $windows, int $checkstage = 0): array {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        $courseids = array_values(array_unique($courseids));
        $cohortids = array_values(array_unique($cohortids));
        sort($courseids);
        sort($cohortids);
        $rows = [];
        $covered = [];
        $now = time();
        $stages = $windows === null
            ? ($checkstage ? array_intersect_key(self::STAGES, [$checkstage => true]) : self::STAGES)
            : array_intersect_key(self::STAGES, $windows[reset($cohortids)] ?? []);
        if (!$stages) {
            throw new moodle_exception('nostages', self::COMPONENT);
        }
        $cohorts = $cohortids ? $DB->get_records_list('cohort', 'id', $cohortids, '', 'id,name') : [];
        if (count($cohorts) !== count($cohortids)) {
            throw new moodle_exception('stale', self::COMPONENT);
        }
        foreach ($windows === null ? [] : $cohortids as $cohortid) {
            foreach ($stages as $stage => $unused) {
                [$open, $close] = $windows[$cohortid][$stage] ?? [0, 0];
                if ($open <= 0 || $close <= $open || $close <= $now) {
                    throw new moodle_exception('badwindow', self::COMPONENT, '', "$cohortid / $stage");
                }
            }
        }
        $bycourse = [];
        foreach (terms::filter(self::instances($cohortids), $mapping['term'] ?? -1) as $instance) {
            $bycourse[$instance->courseid][] = $instance;
        }
        foreach ($courseids as $courseid) {
            $course = get_course($courseid);
            $enrolurl = new \moodle_url('/enrol/instances.php', ['id' => $courseid]);
            $pairs = [];
            $occupied = [];
            foreach ($bycourse[$courseid] ?? [] as $instance) {
                $cohortid = (int) $instance->customint1;
                $groupid = (int) $instance->customint2;
                $label = "$course->shortname / " . $cohorts[$cohortid]->name . " (#$cohortid)";
                if (!$groupid) {
                    throw new moodle_exception('readiness_no_group', self::COMPONENT, $enrolurl->out(false), $label);
                }
                if (isset($pairs[$cohortid]) || isset($occupied[$groupid])) {
                    throw new moodle_exception('badsync', self::COMPONENT, $enrolurl->out(false), $label);
                }
                $group = $DB->get_record('groups', ['id' => $groupid, 'courseid' => $courseid]);
                if (!$group || !self::exclusive_sync($courseid, $groupid)) {
                    throw new moodle_exception('badsync', self::COMPONENT, $enrolurl->out(false), $label);
                }
                $members = self::validate_members($instance, $label, $now, $enrolurl->out(false));
                $pairs[$cohortid] = [$group, $members, $instance->semester ?? null];
                $occupied[$groupid] = true;
                $covered[$cohortid] = true;
            }
            if (!$pairs) {
                throw new moodle_exception('readiness_no_sync', self::COMPONENT, $enrolurl->out(false), $course->shortname);
            }

            // Other cohorts can affect the schedule if their sync groups overlap these groups.
            $syncgroups = $DB->get_fieldset_select('enrol', 'customint2',
                "courseid = ? AND enrol = ? AND customint2 > 0", [$courseid, 'cohort']);
            $matched = [];
            $quizzes = self::activities($courseid);
            foreach (array_keys($stages) as $stage) {
                $id = $mapping[$courseid][$stage] ?? 0;
                if (!$id) {
                    $id = self::match_quiz($quizzes, $stage, $mapping['idnumbers'][$stage] ?? null);
                }
                if (!isset($quizzes[$id]) || isset($matched[$id])) {
                    $name = get_string('stage' . $stage, self::COMPONENT);
                    throw new moodle_exception('badmatch', self::COMPONENT, '', "$course->shortname / $name");
                }
                $matched[$id] = true;
                $cm = $quizzes[$id];
                $isassign = $cm->modname === 'assign';
                if ($isassign) {
                    $quiz = assignment_dates::settings($cm, $course);
                    $overrides = $DB->get_records('assign_overrides', ['assignid' => $quiz->id], 'id ASC');
                } else {
                    $settings = self::settings((int) $cm->instance);
                    $quiz = $settings->get_quiz();
                    $overrides = $DB->get_records('quiz_overrides', ['quiz' => $quiz->id], 'id ASC');
                }
                $label = "$course->shortname / $quiz->name";
                $quizurl = new \moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]);
                $conflictgroups = array_unique(array_merge($syncgroups, array_filter(array_column($overrides, 'groupid'))));
                foreach ($pairs as $cohortid => [$group, $members, $semester]) {
                    if ($windows !== null) {
                        [$open, $close] = $windows[$cohortid][$stage];
                        if (!$isassign && $open === (int) $quiz->timeopen && $close === (int) $quiz->timeclose) {
                            throw new moodle_exception('samebasedates', self::COMPONENT, $quizurl->out(false), $label);
                        }
                    }
                    $groupid = (int) $group->id;
                    if ($isassign ? !groups_group_visible($groupid, $course, $cm) : !$settings->get_override_manager()->can_view_override(
                        (object) ['groupid' => $groupid], $course, $cm
                    )) {
                        throw new moodle_exception('badsync', self::COMPONENT, '', "$label / #$groupid");
                    }
                    self::reject_overlap($groupid, $conflictgroups, $label);
                    $existing = array_filter($overrides, static fn($o) => (int) $o->groupid === $groupid);
                    $before = reset($existing) ?: null;
                    if (count($existing) > 1 || ($before && !self::owns($before))) {
                        $overridesurl = new \moodle_url('/mod/' . $cm->modname . '/overrides.php', ['cmid' => $cm->id, 'mode' => 'group']);
                        throw new moodle_exception('foreignoverride', self::COMPONENT, $overridesurl->out(false),
                            "$label / $group->name");
                    }
                    if ($windows === null) {
                        continue;
                    }
                    $personal = array_filter($overrides, static fn($o) => isset($members[$o->userid]));
                    $extra = [];
                    if ($isassign) {
                        $extra = assignment_dates::snapshot($quiz, $before, $close);
                    }
                    $rows[] = $extra + (isset($semester) ? ['semester' => $semester] : []) + [
                        'courseid' => $courseid,
                        'course' => $course->fullname,
                        'cohortid' => $cohortid,
                        'groupid' => $groupid,
                        'group' => $group->name,
                        'quizid' => $isassign ? 0 : (int) $quiz->id,
                        'cmid' => (int) $cm->id,
                        'quiz' => ($isassign ? get_string('modulename', 'assign') . ' · ' : '') . $quiz->name,
                        'stage' => $stage,
                        'baseopen' => (int) $quiz->timeopen,
                        'baseclose' => (int) $quiz->timeclose,
                        'oldopen' => isset($before->timeopen) ? (int) $before->timeopen : null,
                        'oldclose' => isset($before->timeclose) ? (int) $before->timeclose : null,
                        'open' => $open,
                        'close' => $close,
                        'overrideid' => $before ? (int) $before->id : 0,
                        'current' => $before ? self::fingerprint($before) : '',
                        'audience' => hash('sha256', serialize([$members, $personal])),
                        'personal' => count($personal),
                        'members' => count($members),
                    ];
                }
            }
        }
        if ($windows !== null && (!$rows || count($covered) !== count($cohortids))) {
            throw new moodle_exception('noplans', self::COMPONENT);
        }
        return $rows;
    }

    /** Require matching membership, origin and active enrolment for the destination group. */
    private static function validate_members(\stdClass $instance, string $label, int $now, string $url = ''): array {
        global $DB;
        $expected = $DB->get_records('cohort_members', ['cohortid' => $instance->customint1], 'userid', 'userid');
        $members = $DB->get_records('groups_members', ['groupid' => $instance->customint2], 'userid', 'userid,component,itemid');
        if (array_keys($expected) !== array_keys($members)) {
            throw new moodle_exception('badmembers', self::COMPONENT, $url, $label);
        }
        $enrolled = $DB->get_records_select('user_enrolments',
            'enrolid = ? AND status = ? AND timestart <= ? AND (timeend = 0 OR timeend > ?)',
            [$instance->id, ENROL_USER_ACTIVE, $now, $now], 'userid', 'userid');
        foreach ($members as $id => $member) {
            if ($member->component !== 'enrol_cohort' || (int) $member->itemid !== (int) $instance->id || !isset($enrolled[$id])) {
                throw new moodle_exception('badmembers', self::COMPONENT, $url, $label);
            }
        }
        return $members;
    }

    /** A local group must have a single built-in sync source. */
    private static function exclusive_sync(int $courseid, int $groupid): bool {
        global $DB;
        return $DB->count_records_select('enrol',
            'courseid = ? AND customint2 = ? AND enrol IN (?, ?)', [$courseid, $groupid, 'cohort', 'meta']) === 1;
    }

    /** Reject any user who can receive another relevant group override in this course. */
    private static function reject_overlap(int $groupid, array $othergroups, string $label): void {
        global $DB;
        $othergroups = array_values(array_diff($othergroups, [$groupid]));
        if (!$othergroups) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($othergroups);
        if ($DB->record_exists_sql("SELECT 1 FROM {groups_members} a JOIN {groups_members} b ON b.userid = a.userid
                                     WHERE a.groupid = ? AND b.groupid $in", array_merge([$groupid], $params))) {
            throw new moodle_exception('overlap', self::COMPONENT, '', "$label / #$groupid");
        }
    }

    /** Return authorised quiz settings. Reject quizzes with ongoing attempts before any mutation. */
    private static function settings(int $quizid): quiz_settings {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $settings = quiz_settings::create($quizid);
        $settings->get_override_manager()->require_manage_capability();
        if ($DB->record_exists_select('quiz_attempts', 'quiz = ? AND preview = 0 AND state IN (?, ?)',
                [$quizid, 'inprogress', 'overdue'])) {
            $reporturl = new \moodle_url('/mod/quiz/report.php', ['id' => $settings->get_cm()->id]);
            throw new moodle_exception('openattempts', self::COMPONENT, $reporturl->out(false), $settings->get_quiz()->name);
        }
        return $settings;
    }

    /** Identify the first changed target without disclosing any individual grades or memberships. */
    private static function explain_conflict(array $preview, array $plan): void {
        $reasons = [
            'activity' => ['cmid', 'quizid', 'assignid'],
            'group' => ['groupid'],
            'base' => ['baseopen', 'baseclose', 'basecutoff'],
            'override' => ['overrideid', 'current', 'oldopen', 'oldclose', 'oldcutoff'],
            'audience' => ['members', 'personal', 'audience'],
            'term' => ['semester'],
            'dates' => ['open', 'close', 'cutoff'],
            'name' => ['course', 'group', 'quiz'],
        ];
        $expected = [];
        foreach ($preview as $row) {
            $expected[$row['courseid']][$row['cohortid']][$row['stage']] = $row;
        }
        foreach ($plan as $row) {
            $previous = $expected[$row['courseid']][$row['cohortid']][$row['stage']] ?? null;
            if ($previous === $row) {
                continue;
            }
            $reason = $previous ? 'other' : 'scope';
            foreach ($reasons as $key => $fields) {
                foreach ($fields as $field) {
                    if (($previous[$field] ?? null) !== ($row[$field] ?? null)) {
                        $reason = $key;
                        break 2;
                    }
                }
            }
            $details = (object) [
                'group' => $row['group'], 'cohort' => $row['cohortid'], 'activity' => $row['quiz'],
                'stage' => get_string('stage' . $row['stage'], self::COMPONENT),
                'reason' => get_string('conflict_' . $reason, self::COMPONENT),
            ];
            throw new moodle_exception('planconflict', self::COMPONENT, '', $details);
        }
        throw new moodle_exception('stale', self::COMPONENT);
    }

    /** Hash the whole row so edits to any setting revoke write permission from the plugin. */
    public static function fingerprint(\stdClass $record): string {
        $values = (array) $record;
        ksort($values);
        return hash('sha256', serialize($values));
    }

    /** Return the newest still-applied change for an override. */
    private static function latest(int $overrideid, int $assignid = 0): ?\stdClass {
        global $DB;
        $rows = $DB->get_records_sql(
            'SELECT c.* FROM {' . self::CHANGE . '} c JOIN {' . self::BATCH . '} b ON b.id = c.batchid
              WHERE c.overrideid = ? AND c.assignid = ? AND b.timerolledback = 0 ORDER BY c.id DESC',
            [$overrideid, $assignid], 0, 1
        );
        return reset($rows) ?: null;
    }

    /** Check whether the current group override still matches a plugin write. */
    private static function owns(\stdClass $record): bool {
        $latest = self::latest((int) $record->id, (int) ($record->assignid ?? 0));
        return $latest && hash_equals($latest->fingerprint, self::fingerprint($record));
    }

    /** Classify using the same inheritance rules as the Moodle override manager. */
    public static function operation(array $row): string {
        $open = $row['open'] === $row['baseopen'] ? null : $row['open'];
        $close = $row['close'] === $row['baseclose'] ? null : $row['close'];
        if (isset($row['assignid'])) {
            $open = $row['open'];
            $close = $row['close'];
        }
        if ($row['oldopen'] === $open && $row['oldclose'] === $close &&
                ($row['oldcutoff'] ?? null) === ($row['cutoff'] ?? null)) {
            return 'unchangedrows';
        }
        return $row['overrideid'] ? 'updatedrows' : 'newrows';
    }

    /** Count the whole preview, including rows on other pages. */
    public static function summary(array $rows): array {
        $counts = ['newrows' => 0, 'updatedrows' => 0, 'unchangedrows' => 0, 'personalrows' => 0];
        foreach ($rows as $row) {
            $counts[self::operation($row)]++;
            $counts['personalrows'] += (int)($row['personal'] > 0);
        }
        return $counts;
    }

    /** Revalidate a confirmed plan under a Moodle lock and save one atomic batch. */
    public static function apply(array $spec, array $preview, string $timezone): int {
        return self::with_write_lock(fn() => self::apply_confirmed($spec, $preview, $timezone, 0));
    }

    /** Revalidate and apply one confirmed part while the caller holds the write lock and transaction. */
    public static function apply_confirmed(array $spec, array $preview, string $timezone, int $batchid): int {
        global $DB;

        $plan = self::plan(...$spec);
        if ($plan !== $preview) {
            self::explain_conflict($preview, $plan);
        }
        foreach ($plan as $row) {
            $open = $row['open'] === $row['baseopen'] ? null : $row['open'];
            $close = $row['close'] === $row['baseclose'] ? null : $row['close'];
            if (self::operation($row) === 'unchangedrows') {
                continue;
            }
            if (!$batchid) {
                $batchid = $DB->insert_record(self::BATCH, [
                    'timezone' => $timezone,
                    'timecreated' => time(),
                    'timerolledback' => 0,
                ]);
            }
            if (isset($row['assignid'])) {
                $saved = assignment_dates::apply($row);
                $id = $saved->id;
            } else {
                $settings = self::settings($row['quizid']);
                $quiz = $settings->get_quiz();
                if ((int) $quiz->timeopen !== $row['baseopen'] || (int) $quiz->timeclose !== $row['baseclose']) {
                    throw new moodle_exception('stale', self::COMPONENT);
                }
                $manager = $settings->get_override_manager();
                $data = ['groupid' => $row['groupid'], 'timeopen' => $row['open'], 'timeclose' => $row['close']];
                if ($row['overrideid']) {
                    $data['id'] = $row['overrideid'];
                    $current = $DB->get_record('quiz_overrides', ['id' => $data['id']], '*', MUST_EXIST);
                    if (self::fingerprint($current) !== $row['current']) {
                        throw new moodle_exception('stale', self::COMPONENT);
                    }
                }
                $id = $manager->save_override($data);
                $saved = $DB->get_record('quiz_overrides', ['id' => $id], '*', MUST_EXIST);
                if ((isset($saved->timeopen) ? (int) $saved->timeopen : null) !== $open ||
                        (isset($saved->timeclose) ? (int) $saved->timeclose : null) !== $close) {
                    throw new moodle_exception('stale', self::COMPONENT);
                }
            }
            $DB->insert_record(self::CHANGE, [
                'assignid' => $row['assignid'] ?? 0,
                'oldcutoff' => $row['oldcutoff'] ?? null,
                'batchid' => $batchid,
                'overrideid' => $id,
                'cohortid' => $row['cohortid'],
                'courseid' => $row['courseid'],
                'quizid' => isset($row['assignid']) ? 0 : $row['quizid'],
                'stage' => $row['stage'],
                'groupid' => $row['groupid'],
                'oldopen' => $row['oldopen'],
                'oldclose' => $row['oldclose'],
                'newopen' => $row['open'],
                'newclose' => $row['close'],
                'fingerprint' => self::fingerprint($saved),
            ]);
        }
        return $batchid;
    }

    /** Undo the whole batch only if all of its entries are still current. */
    public static function rollback(int $batchid): void {
        global $DB;
        self::with_write_lock(function () use ($DB, $batchid): void {
            require_capability('moodle/site:config', \context_system::instance());
            $batch = $DB->get_record(self::BATCH, ['id' => $batchid], '*', MUST_EXIST);
            if ($batch->timerolledback) {
                return;
            }
            if ($DB->record_exists(apply_queue::JOB, ['batchid' => $batchid, 'status' => apply_queue::WAITING])) {
                throw new moodle_exception('queue_rollback_busy', self::COMPONENT);
            }
            $changes = $DB->get_records(self::CHANGE, ['batchid' => $batchid], 'id DESC');
            foreach ($changes as $change) {
                if ($change->assignid) {
                    self::rollback_assignment($change);
                    continue;
                }
                $settings = self::settings((int) $change->quizid);
                $quiz = $settings->get_quiz();
                $manager = $settings->get_override_manager();
                $row = $DB->get_record('quiz_overrides', ['id' => $change->overrideid]);
                $latest = self::latest((int) $change->overrideid);
                if (!$row || !$latest || (int) $latest->id !== (int) $change->id ||
                        $DB->count_records('quiz_overrides', ['quiz' => $change->quizid, 'groupid' => $change->groupid]) !== 1 ||
                        !$manager->can_view_override($row, $settings->get_course(), $settings->get_cm()) ||
                        self::fingerprint($row) !== $change->fingerprint) {
                    throw new moodle_exception('rollbackconflict', self::COMPONENT, '', $change->overrideid);
                }
                if ($change->oldopen === null && $change->oldclose === null) {
                    $manager->delete_overrides([$row]);
                    continue;
                }
                // Refuse to restore dates that Moodle would discard as equal to current base dates.
                $open = isset($change->oldopen) ? (int) $change->oldopen : null;
                $close = isset($change->oldclose) ? (int) $change->oldclose : null;
                $effectiveopen = $open ?? (int) $quiz->timeopen;
                $effectiveclose = $close ?? (int) $quiz->timeclose;
                if ($open === (int) $quiz->timeopen || $close === (int) $quiz->timeclose ||
                        ($effectiveclose > 0 && $effectiveclose <= $effectiveopen)) {
                    throw new moodle_exception('rollbackbasedates', self::COMPONENT, '', $quiz->name);
                }
                $instances = array_filter(self::instances([(int) $change->cohortid]),
                    static fn($instance) => (int) $instance->courseid === (int) $change->courseid);
                $instance = reset($instances);
                if (count($instances) !== 1 || (int) $instance->customint2 !== (int) $change->groupid ||
                        !self::exclusive_sync((int) $change->courseid, (int) $change->groupid)) {
                    throw new moodle_exception('badsync', self::COMPONENT, '', $quiz->name);
                }
                self::validate_members($instance, $quiz->name, time());
                $syncgroups = $DB->get_fieldset_select('enrol', 'customint2',
                    'courseid = ? AND enrol = ? AND customint2 > 0', [$change->courseid, 'cohort']);
                $overridegroups = $DB->get_fieldset_select('quiz_overrides', 'groupid',
                    'quiz = ? AND groupid IS NOT NULL', [$quiz->id]);
                self::reject_overlap((int) $change->groupid, array_merge($syncgroups, $overridegroups), $quiz->name);
                $manager->save_override([
                    'id' => (int) $row->id, 'groupid' => (int) $row->groupid,
                    'timeopen' => $open, 'timeclose' => $close,
                ]);
            }
            $DB->set_field(self::BATCH, 'timerolledback', time(), ['id' => $batchid]);
        });
    }

    /** Restore only an unchanged group override written by this plugin. */
    private static function rollback_assignment(\stdClass $change): void {
        global $DB;
        $course = get_course($change->courseid);
        $cm = get_coursemodule_from_instance('assign', $change->assignid, $course->id, false, MUST_EXIST);
        $activity = assignment_dates::settings($cm, $course);
        $row = $DB->get_record('assign_overrides', [
            'id' => $change->overrideid, 'assignid' => $change->assignid, 'groupid' => $change->groupid,
        ]);
        $last = self::latest((int) $change->overrideid, (int) $change->assignid);
        if (!$row || !$last || (int) $last->id !== (int) $change->id ||
                self::fingerprint($row) !== $change->fingerprint ||
                !groups_group_visible($change->groupid, $course, $cm) ||
                $DB->count_records('assign_overrides', ['assignid' => $activity->id, 'groupid' => $change->groupid]) !== 1) {
            throw new moodle_exception('rollbackconflict', self::COMPONENT, '', $change->overrideid);
        }
        if ($change->oldopen === null && $change->oldclose === null) {
            $activity->api->delete_override($row->id);
            return;
        }
        $instances = array_filter(self::instances([(int) $change->cohortid]),
            static fn($instance) => (int) $instance->courseid === (int) $change->courseid);
        $instance = reset($instances);
        if (count($instances) !== 1 || (int) $instance->customint2 !== (int) $change->groupid ||
                !self::exclusive_sync((int) $change->courseid, (int) $change->groupid)) {
            throw new moodle_exception('badsync', self::COMPONENT, '', $activity->name);
        }
        self::validate_members($instance, $activity->name, time());
        $syncgroups = $DB->get_fieldset_select('enrol', 'customint2',
            'courseid = ? AND enrol = ? AND customint2 > 0', [$change->courseid, 'cohort']);
        $others = $DB->get_fieldset_select('assign_overrides', 'groupid',
            'assignid = ? AND groupid IS NOT NULL', [$activity->id]);
        self::reject_overlap((int) $change->groupid, array_merge($syncgroups, $others), $activity->name);
        assignment_dates::save($activity, (int) $row->id, (int) $row->groupid,
            (int) $change->oldopen, (int) $change->oldclose, isset($change->oldcutoff) ? (int) $change->oldcutoff : null);
    }

    /** Serialize plugin writes. Core Moodle screens and sync jobs do not share this lock. */
    public static function with_write_lock(callable $work): mixed {
        global $DB;
        $factory = \core\lock\lock_config::get_lock_factory(self::COMPONENT);
        $lock = $factory->get_lock('schedules', 5);
        if (!$lock) {
            throw new moodle_exception('busy', self::COMPONENT);
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $work();
                $transaction->allow_commit();
                return $result;
            } catch (\Throwable $e) {
                $transaction->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }
    }
}
