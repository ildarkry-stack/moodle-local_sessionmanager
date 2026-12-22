<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

use PHPUnit\Framework\Attributes\CoversClass;

/** Repeating semester boundaries and student visibility. */
#[CoversClass(terms::class)]
final class terms_test extends \advanced_testcase {
    /** Site-local boundary dates include midnight, including after New Year. */
    public function test_boundaries(): void {
        $zone = new \DateTimeZone(\core_date::get_server_timezone());
        foreach (['2026-07-31' => 4051, '2026-08-01' => 4052, '2027-01-01' => 4052,
                '2027-02-14' => 4052, '2027-02-15' => 4053, '2027-08-01' => 4054] as $date => $expected) {
            $timestamp = (new \DateTimeImmutable($date, $zone))->getTimestamp();
            $this->assertSame($expected, terms::period($timestamp, ['08-01', '02-15']));
        }
        $this->assertFalse(terms::valid('02-15', '08-01'));
        $this->assertFalse(terms::valid('08-01', '02-29'));
    }

    /** Hidden and missing courses cannot create empty sections or renumber later ones. */
    public function test_student_sections(): void {
        $links = $courses = [];
        foreach ([1, 2, 3, 4, 5] as $id) {
            $links[] = (object)['courseid' => $id, 'customint1' => 8];
            if ($id !== 5) {
                $courses[] = (object)['id' => $id, 'visible' => $id !== 2];
            }
        }
        $states = [8 => ['courses' => [1 => 4050, 2 => 4051, 3 => 4052, 4 => 4053, 5 => 4054],
            'start' => 1, 'anchor' => 4050]];
        $result = terms::group($courses, $links, $states);
        $this->assertSame([4053, 4052, 4050], array_keys($result));
        $this->assertSame([3], array_keys($result[4052]['numbers']));
        $this->assertSame([], terms::group([], $links, $states));
    }

    /** A duplicate link must not inflate counts and old disconnected history must not appear. */
    public function test_overview_counts_active_courses_once(): void {
        $links = [];
        foreach ([11, 12, 12, 13] as $course) {
            $links[] = (object)['courseid' => $course, 'customint1' => 8];
        }
        $states = [8 => ['courses' => [11 => 4052, 12 => 4051, 14 => 4052]]];
        $this->assertSame([8 => ['total' => 3, 'active' => 1, 'missing' => 1]],
            terms::overview($links, $states, 4052));
    }
}
