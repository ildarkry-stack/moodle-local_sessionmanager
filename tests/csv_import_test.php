<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Import validation and cohort search regression checks.
 */
#[CoversClass(csv_import::class)]
#[CoversClass(cohort_picker::class)]
final class csv_import_test extends advanced_testcase {
    public function test_cohort_search_is_paginated_and_accepts_identifiers(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $first = $generator->create_cohort(['name' => 'Course cohort 00', 'idnumber' => 'WIN-00']);
        for ($i = 1; $i <= 26; $i++) {
            $generator->create_cohort(['name' => sprintf('Course cohort %02d', $i), 'idnumber' => 'WIN-' . $i]);
        }
        [$results, $total, $page] = cohort_picker::search('course cohort', 0);
        $this->assertSame(27, $total);
        $this->assertSame(0, $page);
        $this->assertCount(25, $results);
        [$tail, , $page] = cohort_picker::search('course cohort', 99);
        $this->assertSame(1, $page);
        $this->assertCount(2, $tail);
        [$match] = cohort_picker::search('#' . $first->id, 0);
        $this->assertSame([(int) $first->id], array_keys($match));
        [$match] = cohort_picker::search('WIN-00', 0);
        $this->assertSame([(int) $first->id], array_keys($match));
    }

    public function test_cohort_list_supports_utf8_bom_and_explicit_internal_id(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $first = $generator->create_cohort(['idnumber' => 'ГРУППА-1']);
        $second = $generator->create_cohort();
        $contents = "\xEF\xBB\xBFcohort\r\nГРУППА-1\r\n#" . $second->id . "\r\n";
        $this->assertSame([(int) $first->id, (int) $second->id], csv_import::cohorts($contents));
    }

    public function test_import_reads_shared_and_individual_windows_in_selected_zone(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $first = (int) $generator->create_cohort(['idnumber' => 'G1'])->id;
        $second = (int) $generator->create_cohort(['idnumber' => 'G2'])->id;
        $zone = new \DateTimeZone('Europe/Moscow');
        $day = new \DateTimeImmutable('tomorrow', $zone);
        $start = $day->setTime(9, 0);
        $end = $day->setTime(18, 0);
        $open = $start->format('Y-m-d H:i');
        $close = $end->format('Y-m-d H:i');
        $windows = csv_import::windows("cohort;stage;open;close\nset;exam;$open;$close\n", [$first, $second], true, $zone);
        $this->assertSame([$start->getTimestamp(), $end->getTimestamp()], $windows[$first][1]);
        $this->assertSame($windows[$first], $windows[$second]);
        $later = $day->setTime(10, 0);
        $lateropen = $later->format('Y-m-d H:i');
        $windows = csv_import::windows("cohort,stage,open,close\nG1,resit1,$open,$close\nG2,resit1,$lateropen,$close\n",
            [$first, $second], false, $zone);
        $this->assertSame([$start->getTimestamp(), $end->getTimestamp()], $windows[$first][2]);
        $this->assertSame([$later->getTimestamp(), $end->getTimestamp()], $windows[$second][2]);

        try {
            csv_import::windows("cohort;stage;open;close\nG1;exam;$open;$close\n", [$first, $second], false, $zone);
            $this->fail('Incomplete imports must be rejected');
        } catch (\moodle_exception $e) {
            $this->assertSame('importgrid', $e->errorcode);
        }
    }

    /** A group referenced by both forms of ID must not appear twice. */
    public function test_duplicate_aliases_are_rejected(): void {
        $this->resetAfterTest();
        $group = $this->getDataGenerator()->create_cohort(['idnumber' => 'GROUP-A']);
        $this->expectException(\moodle_exception::class);
        csv_import::cohorts("cohort\nGROUP-A\n#" . $group->id);
    }
}
