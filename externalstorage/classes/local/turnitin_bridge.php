<?php
namespace assignsubmission_externalstorage\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Bridge to the Moodle Turnitin plagiarism plugin.
 *
 * This bridge only prepares Moodle File API content and triggers the standard
 * assignment plagiarism event. The official plagiarism_turnitin plugin owns
 * Turnitin submission, status, report, and retry processing.
 */
class turnitin_bridge {

    const COMPONENT = 'assignsubmission_externalstorage';
    const FILEAREA = 'turnitin_copy';

    public static function is_enabled(int $cmid): bool {
        global $CFG;

        if ($cmid <= 0) {
            return false;
        }

        if (!get_config('plagiarism_turnitin', 'enabled')) {
            return false;
        }

        require_once($CFG->dirroot . '/plagiarism/lib.php');

        $turnitinlib = $CFG->dirroot . '/plagiarism/turnitin/lib.php';
        if (!class_exists('plagiarism_plugin_turnitin')) {
            if (!is_readable($turnitinlib)) {
                return false;
            }
            require_once($turnitinlib);
        }

        if (!class_exists('plagiarism_plugin_turnitin')) {
            return false;
        }

        $plugin = new \plagiarism_plugin_turnitin();
        $moduleenabled = $plugin->get_config_settings('mod_assign');
        if (empty($moduleenabled)) {
            return false;
        }

        $settings = $plugin->get_settings($cmid);
        return !empty($settings['use_turnitin']);
    }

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

        $cm = $assignment->get_course_module();
        if (!self::is_enabled((int)$cm->id)) {
            throw new \moodle_exception('turnitinnotenabled', 'assignsubmission_externalstorage');
        }

        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $userid = (int)$submission->userid;
        $submissionid = (int)$submission->id;

        $fs->delete_area_files($context->id, self::COMPONENT, self::FILEAREA, $submissionid);

        $extension = clean_param(pathinfo($filename, PATHINFO_EXTENSION), PARAM_FILE);
        $temporaryname = 'turnitin_' . bin2hex(random_bytes(12));
        if ($extension !== '') {
            $temporaryname .= '.' . $extension;
        }

        $now = time();
        $storedfile = $fs->create_file_from_pathname([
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
        ], $filepath);

        if (!$storedfile) {
            throw new \moodle_exception('cannotcreatefile');
        }

        $pathnamehash = $storedfile->get_pathnamehash();

        try {
            $params = [
                'context' => $context,
                'courseid' => (int)$assignment->get_course()->id,
                'objectid' => $submissionid,
                'other' => [
                    'content' => '',
                    'pathnamehashes' => [$pathnamehash],
                ],
            ];

            if ($userid && $userid !== (int)$USER->id) {
                $params['relateduserid'] = $userid;
            }

            $event = \assignsubmission_file\event\assessable_uploaded::create($params);
            $event->set_legacy_files([$pathnamehash => $storedfile]);
            $event->trigger();
        } catch (\Throwable $e) {
            try {
                $storedfile->delete();
            } catch (\Throwable $deleteerror) {
                debugging('Turnitin secondary file cleanup failed: ' . $deleteerror->getMessage(), DEBUG_DEVELOPER);
            }
            throw $e;
        }

        return $pathnamehash;
    }

    public static function delete_copy(int $submissionid): void {
        global $DB;

        $record = $DB->get_record('assign_submission', ['id' => $submissionid], 'id, assignment', IGNORE_MISSING);
        if (!$record) {
            return;
        }

        $cm = get_coursemodule_from_instance('assign', $record->assignment);
        if (!$cm) {
            return;
        }

        get_file_storage()->delete_area_files(
            \context_module::instance($cm->id)->id,
            self::COMPONENT,
            self::FILEAREA,
            $submissionid
        );
    }
}
