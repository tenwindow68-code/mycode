<?php

namespace assignsubmission_externalstorage\event;

defined('MOODLE_INTERNAL') || die();

class assessable_uploaded extends
    \core\event\assessable_uploaded {

    protected function init(): void {
        $this->data['objecttable'] = 'assign_submission';
        $this->data['crud'] = 'r';
        $this->data['edulevel'] =
            self::LEVEL_PARTICIPATING;
    }

    public static function get_name(): string {
        return get_string(
            'eventassessableuploaded',
            'assignsubmission_externalstorage'
        );
    }

    public function get_description(): string {
        return 'An external storage assignment submission ' .
            'was uploaded for Turnitin processing.';
    }

    public function get_url(): \moodle_url {
        return new \moodle_url(
            '/mod/assign/view.php',
            ['id' => $this->contextinstanceid]
        );
    }
}