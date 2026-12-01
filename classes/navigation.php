<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU General Public License, version 3 or later.

namespace local_sessionmanager;

/**
 * Add the student session link to Moodle's main navigation.
 */
final class navigation {
    public static function extend(\core\hook\navigation\primary_extend $hook): void {
        if (isloggedin() && !isguestuser()) {
            $hook->get_primaryview()->add(
                get_string('my_session', schedule::COMPONENT),
                new \moodle_url('/local/sessionmanager/mysession.php'),
                \navigation_node::TYPE_CUSTOM, null, 'local_sessionmanager_my'
            );
        }
    }
}
