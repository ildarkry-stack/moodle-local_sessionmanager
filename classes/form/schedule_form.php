<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager\form;

use local_sessionmanager\schedule;

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Exam and resit sections with native Moodle date controls.
 */
final class schedule_form extends \moodleform {
    protected function definition(): void {
        $form = $this->_form;
        $options = $this->_customdata;
        $options['shared'] ??= !empty($options['activepreset']);
        $t = static fn(string $key) => get_string($key, schedule::COMPONENT);
        foreach ([
            'action' => ['preview', PARAM_ALPHA],
            'shared' => [(int)$options['shared'], PARAM_BOOL],
            'term' => [$options['term'] ?? 0, PARAM_INT],
            'categoryid' => [$options['categoryid'], PARAM_INT],
            'subcategories' => [(int) $options['subcategories'], PARAM_BOOL],
            'activepreset' => [$options['activepreset'] ?? 0, PARAM_INT],
        ] as $name => [$value, $type]) {
            $form->addElement('hidden', $name, $value);
            $form->setType($name, $type);
        }
        foreach (['cohorts' => $options['cohorts'], 'courses' => $options['courses']] as $name => $records) {
            $field = $name . 'list';
            $form->addElement('hidden', $field, implode(',', array_keys($records)));
            $form->setType($field, PARAM_SEQUENCE);
        }
        $form->addElement('select', 'zone', $t('timezone'), $options['zones']);
        $form->addElement('static', 'assignhelp', '', $t('assignhelp'));
        foreach (schedule::STAGES as $stage => $unused) {
            $section = 'stage' . $stage;
            $switch = 'enable_' . $stage;
            $idfield = 'target_' . $stage;
            $form->addElement('header', $section, $t($section));
            $form->setExpanded($section, true);
            $form->addElement('advcheckbox', $switch, '', $t('enable' . $stage));
            $form->addElement('text', $idfield, $t('quizidnumber'));
            $form->setType($idfield, PARAM_TEXT);
            $form->disabledIf($idfield, $switch, 'notchecked');
            foreach (self::date_targets(array_keys($options['cohorts']), !empty($options['shared'])) as $id) {
                if ($id) {
                    $cohort = $options['cohorts'][$id];
                    $form->addElement('static', "group_{$id}_{$stage}", '', \html_writer::tag('strong', s($cohort->name)));
                }
                foreach (['open', 'close'] as $field) {
                    $name = "{$field}_{$id}_{$stage}";
                    // Interpret the selected wall time in the chosen zone after submission.
                    $form->addElement('date_time_selector', $name, $t($field), ['timezone' => 'UTC']);
                    $form->disabledIf($name, $switch, 'notchecked');
                }
            }
            foreach ($options['courses'] as $courseid => $course) {
                $name = "quiz_{$courseid}_{$stage}";
                $quizzes = $options['quizzes'][$courseid];
                $choices = [0 => $t('auto')];
                foreach ($quizzes as $key => $cm) {
                    $choices[$key] = get_string('modulename', $cm->modname) . ' · ' . $cm->name . ' (#' . $cm->id . ')';
                }
                $form->addElement('select', $name, get_string('quizincourse', schedule::COMPONENT, s($course->fullname)), $choices);
                $form->disabledIf($name, $switch, 'notchecked');
            }
        }
        // QuickForm collects hidden elements at the top. Keep this sentinel after the last date control.
        $form->addElement('html', \html_writer::empty_tag('input', [
            'name' => 'formcomplete', 'type' => 'hidden', 'value' => 1,
        ]));
        $this->add_action_buttons(false, $t('preview'));
    }

    /** Use one date field set for a saved cohort selection, otherwise one for each cohort. */
    public static function date_targets(array $cohortids, bool $shared): array {
        return $shared ? [0] : $cohortids;
    }

    /** Expand the shared dates so the scheduler still validates and writes each cohort separately. */
    public static function expand_windows(array $input, array $cohortids, bool $shared): array {
        return $shared ? array_fill_keys($cohortids, $input[0] ?? []) : $input;
    }

    /**
     * Convert the date selector's calendar parts using the explicitly selected time zone.
     */
    public static function submitted_time(string $name, \DateTimeZone $zone): int {
        $parts = required_param_array($name, PARAM_INT);
        foreach (['year', 'month', 'day', 'hour', 'minute'] as $part) {
            if (!isset($parts[$part])) {
                throw new \moodle_exception('baddate', schedule::COMPONENT, '', $name);
            }
        }
        $calendar = \core_calendar\type_factory::get_calendar_instance();
        $date = $calendar->convert_to_gregorian($parts['year'], $parts['month'], $parts['day'], $parts['hour'], $parts['minute']);
        $value = sprintf('%04d-%02d-%02d %02d:%02d', $date['year'], $date['month'], $date['day'], $date['hour'], $date['minute']);
        return schedule::parse_time($value, $zone);
    }
}
