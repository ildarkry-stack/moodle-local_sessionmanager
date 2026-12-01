<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Check that a preset can be reused with the current cohort data.
 */
#[CoversClass(cohort_preset::class)]
final class cohort_preset_test extends advanced_testcase {
    public function test_saved_presets_reuse_current_cohorts(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/cohort/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $first = $generator->create_cohort();
        $second = $generator->create_cohort();
        $id = cohort_preset::create('Winter groups', [$second->id, $first->id, $second->id]);
        $this->assertSame([$id => 'Winter groups'], cohort_preset::options());
        $DB->set_field('cohort', 'name', 'Renamed', ['id' => $first->id]);
        $this->assertSame([[(int) $first->id, (int) $second->id], 0], cohort_preset::load($id));
        cohort_delete_cohort($second);
        $this->assertSame([[(int) $first->id], 1], cohort_preset::load($id));
    }

    public function test_duplicate_preset_name_cannot_replace_selection(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $first = $generator->create_cohort();
        $second = $generator->create_cohort();
        $id = cohort_preset::create('Winter groups', [$first->id]);
        try {
            cohort_preset::create('  WINTER GROUPS  ', [$second->id]);
            $this->fail('A duplicate name was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('presetduplicate', $e->errorcode);
        }
        $this->assertSame([[(int) $first->id], 0], cohort_preset::load($id));
    }
}
