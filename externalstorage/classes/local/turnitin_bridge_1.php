<?php
namespace assignsubmission_externalstorage\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Bridge between Azure external storage and Turnitin.
 */
class turnitin_bridge {

    const COMPONENT = 'assignsubmission_externalstorage';
    const FILEAREA = 'turnitin_copy';

    /**
     * Create Moodle secondary file and trigger Turnitin.
     *
     * Azure remains the permanent storage.
     *
     * @param \assign $assignment
     * @param \stdClass $submission
     * @param string $filepath
     * @param string $filename
     * @return string
     */
    public static function submit(
        \assign $assignment,
        \stdClass $submission,
        string $filepath,
        string $filename
    ): string {

        global $USER;

        if (!is_file($filepath)) {
            throw new \moodle_exception('filenotfound');
        }

        $cm = $assignment->get_course_module();
        $context = \context_module::instance($cm->id);

        $fs = get_file_storage();

        $userid = (int)$submission->userid;
        $submissionid = (int)$submission->id;

        // Generate a unique temporary filename.
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        $temporaryname = 'turnitin_' .
            bin2hex(random_bytes(12));

        if ($extension !== '') {
            $temporaryname .= '.' . clean_param(
                $extension,
                PARAM_FILE
            );
        }

        $fileinfo = [
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => self::FILEAREA,
            'itemid' => $submissionid,
            'filepath' => '/',
            'filename' => $temporaryname,
            'userid' => $userid,
            'author' => fullname($USER),
            'license' => 'allrightsreserved',
            'timecreated' => time(),
            'timemodified' => time(),
        ];

        // Create Moodle secondary copy.
        $storedfile = $fs->create_file_from_pathname(
            $fileinfo,
            $filepath
        );

        if (!$storedfile) {
            throw new \moodle_exception('cannotcreatefile');
        }

        $pathnamehash = $storedfile->get_pathnamehash();

        // Native Moodle assignment upload event parameters.
        $params = [
            'context' => $context,
            'courseid' => (int)$assignment->get_course()->id,
            'objectid' => $submissionid,
            'other' => [
                'content' => '',
                'pathnamehashes' => [$pathnamehash],
            ],
        ];

        // Preserve student identity when someone else submits.
        if ($userid && $userid !== (int)$USER->id) {
            $params['relateduserid'] = $userid;
        }

        $files = [
            $pathnamehash => $storedfile
        ];

        $event =
            \assignsubmission_file\event\assessable_uploaded::create(
                $params
            );

        $event->set_legacy_files($files);

        $event->trigger();

        return $pathnamehash;
    }
    public static function is_enabled($cmid) {

        // Check whether Turnitin supports/enables assignments globally.
        $moduleenabled = plagiarism_plugin_turnitin::get_config_settings('mod_assign');

        if (empty($moduleenabled)) {
            return false;
        }

        // Get assignment-specific settings.
        $plugin = new plagiarism_plugin_turnitin();

        $settings = $plugin->get_settings($cmid);

        // Check teacher's assignment-level setting.
        return !empty($settings['use_turnitin']);
    }
}
