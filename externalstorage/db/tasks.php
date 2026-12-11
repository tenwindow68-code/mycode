
<?php

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' =>
            '\assignsubmission_externalstorage\task\cleanup_backup_files',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '3',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
