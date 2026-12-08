
<?php

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade external storage submission plugin.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_assignsubmission_externalstorage_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026112500) {

        $table = new xmldb_table(
            'assignsubmission_externalstorage'
        );

        // Add Turnitin pathname hash.
        $field = new xmldb_field(
            'turnitinpathnamehash',
            XMLDB_TYPE_CHAR,
            '64',
            null,
            null,
            null,
            null
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Add Turnitin status.
        $field = new xmldb_field(
            'turnitinstatus',
            XMLDB_TYPE_CHAR,
            '30',
            null,
            null,
            null,
            null
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Add last checked timestamp.
        $field = new xmldb_field(
            'turnitinlastchecked',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            null,
            null,
            null
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(
            true,
            2026112500,
            'assignsubmission',
            'externalstorage'
        );
    }

    return true;
}
