<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade for assignsubmission_externalstorage.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_assignsubmission_externalstorage_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026120101) {
        $table = new xmldb_table('assignsubmission_externalstorage');

        $fields = [
            new xmldb_field('turnitinpathnamehash', XMLDB_TYPE_CHAR, '255', null, null, null, null,
                'mimetype'),
            new xmldb_field('turnitinstatus', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, 'disabled',
                'turnitinpathnamehash'),
            new xmldb_field('turnitinlastchecked', XMLDB_TYPE_INTEGER, '10', null, null, null, null,
                'turnitinstatus'),
        ];

        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_plugin_savepoint(true, 2026120101, 'assignsubmission', 'externalstorage');
    }

    return true;
}
