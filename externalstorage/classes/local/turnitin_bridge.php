<?php
namespace assignsubmission_externalstorage\local;
defined('MOODLE_INTERNAL') || die();

/**
 * Bridge between Azure external storage and Turnitin.
 *
 * Azure remains the permanent storage.
 * Moodle stores a secondary copy only when Turnitin is enabled.
 */
class turnitin_bridge {

    const COMPONENT = 'assignsubmission_externalstorage';
    const FILEAREA = 'turnitin_copy';
//    const COMPONENT = 'assignsubmission_file';
//    const FILEAREA = 'submission_files';

    /**
     * Check global and assignment-level Turnitin settings.
     *
     * @param int $cmid Moodle course module ID, not assignment ID.
     * @return bool
     */
    public static function is_enabled(int $cmid): bool {
        global $CFG;

        if ($cmid <= 0) {
            return false;
        }

        // Load the official Moodle plagiarism API.
        require_once($CFG->dirroot . '/plagiarism/lib.php');

        // Load the official Turnitin plugin library if necessary.
        if (!class_exists('plagiarism_plugin_turnitin')) {
            $turnitinlib = $CFG->dirroot . '/plagiarism/turnitin/lib.php';

            if (!is_readable($turnitinlib)) {
                return false;
            }

            require_once($turnitinlib);
        }

        if (!class_exists('plagiarism_plugin_turnitin')) {
            return false;
        }

        $plugin = new \plagiarism_plugin_turnitin();

        // Administrator-level setting.
        $moduleenabled =
            $plugin->get_config_settings('mod_assign');

        if (empty($moduleenabled)) {
            return false;
        }

        // Teacher-level assignment setting.
        // get_settings() also applies the official locked settings.
        $settings = $plugin->get_settings($cmid);

        return !empty($settings['use_turnitin']);
    }

    /**
     * Create a Moodle secondary file and trigger Turnitin processing.
     *
     * @param \assign $assignment Moodle assignment object.
     * @param \stdClass $submission Moodle submission object.
     * @param string $filepath Temporary uploaded file path.
     * @param string $filename Original filename.
     * @return string Moodle pathnamehash.
     */
    public static function submit(
        \assign $assignment,
        \stdClass $submission,
        string $filepath,
        string $filename
    ): string {

        global $USER;

        if (!is_file($filepath) || !is_readable($filepath)) {
            throw new \moodle_exception('filenotfound');
        }

        if (empty($submission->id) || empty($submission->userid)) {
            throw new \moodle_exception('invalidsubmissionid');
        }

        // Verify that Turnitin is enabled for this assignment.
        $cm = $assignment->get_course_module();

        if (!self::is_enabled((int)$cm->id)) {
            throw new \moodle_exception('Turnitin is not enabled for this assignment');
        }

        $context = \context_module::instance($cm->id);

        $fs = get_file_storage();

        $userid = (int)$submission->userid;
        $submissionid = (int)$submission->id;

        // Create a unique secondary filename.
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        $temporaryname = 'turnitin_' .
            bin2hex(random_bytes(12));

        if ($extension !== '') {
            $extension = clean_param($extension, PARAM_FILE);

            if ($extension !== '') {
                $temporaryname .= '.' . $extension;
            }
        }

        $now = time();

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
            'timecreated' => $now,
            'timemodified' => $now,
        ];

        // Create the Moodle secondary copy.
        $storedfile = $fs->create_file_from_pathname(
            $fileinfo,
            $filepath
        );

        if (!$storedfile) {
            throw new \moodle_exception('cannotcreatefile');
        }

        $pathnamehash = $storedfile->get_pathnamehash();

        try {
            // Moodle assignment upload event.
//            $params = [
//                'context' => $context,
//                'courseid' => (int)$assignment->get_course()->id,
//                'objectid' => $submissionid,
//                'other' => [
//                    'content' => '',
//                    'pathnamehashes' => [$pathnamehash],
//                ],
//            ];

            
            $params = [
                        'context' => $context,
                        'courseid' => (int)$assignment->get_course()->id,
                        'objectid' => $submissionid,
                        'userid' => (int)$USER->id, // The person who submitted the event.
                        'other' => [
                            'content' => '',
                            'pathnamehashes' => [$pathnamehash],
                        ],
                    ];

                    if ($userid !== (int)$USER->id) {
                        $params['relateduserid'] = $userid; // Student author, if submitted on their behalf.
                    }



            // Preserve student identity when a teacher submits on behalf
            // of a student.
//            if ($userid && $userid !== (int)$USER->id) {
//                $params['relateduserid'] = $userid;
//            }

            $event =
                \assignsubmission_file\event\assessable_uploaded::create(
                    $params
                );

            // Make the file available to legacy event consumers.
            $event->set_legacy_files([
                $pathnamehash => $storedfile,
            ]);

            // Trigger the official Turnitin observer.
            $event->trigger();

        } catch (\Throwable $e) {

            // Remove the secondary file if event dispatch fails.
            try {
                $storedfile->delete();
            } catch (\Throwable $deleteerror) {
                debugging(
                    'Turnitin secondary file cleanup failed: ' .
                    $deleteerror->getMessage(),
                    DEBUG_DEVELOPER
                );
            }

            throw $e;
        }

        // This confirms event dispatch, not final Turnitin acceptance.
        return $pathnamehash;
    }
}
