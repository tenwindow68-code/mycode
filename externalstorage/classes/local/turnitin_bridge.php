<?php
namespace assignsubmission_externalstorage\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Bridge to the Moodle Turnitin plagiarism plugin. Azure is the primary store;
 * Moodle holds a secondary copy only for assignments where Turnitin is enabled.
 */
class turnitin_bridge {

    const COMPONENT = 'assignsubmission_externalstorage';
    const FILEAREA = 'turnitin_copy';

    /** Check the global assignment-module and per-assignment Turnitin settings. */
    public static function is_enabled(int $cmid): bool {
        global $CFG;

        if ($cmid <= 0) {
            return false;
        }
        $lib = $CFG->dirroot . '/plagiarism/lib.php';
        $turnitinlib = $CFG->dirroot . '/plagiarism/turnitin/lib.php';
        if (!is_readable($lib) || !is_readable($turnitinlib)) {
            return false;
        }
        require_once($lib);
        if (!class_exists('plagiarism_plugin_turnitin')) {
            require_once($turnitinlib);
        }
        if (!class_exists('plagiarism_plugin_turnitin')) {
            return false;
        }

        $plugin = new \plagiarism_plugin_turnitin();
        if (empty($plugin->get_config_settings('mod_assign'))) {
            return false;
        }
        $settings = $plugin->get_settings($cmid);
        return !empty($settings['use_turnitin']);
    }

    /** Store a Moodle-side copy and dispatch the standard assignment upload event. */
    public static function submit(\assign $assignment, \stdClass $submission, string $filepath, string $filename): string {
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
        if (!class_exists('assignsubmission_file\\event\\assessable_uploaded')) {
            throw new \moodle_exception('Turnitin assignment upload event is unavailable');
        }

        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $submissionid = (int)$submission->id;
        $userid = (int)$submission->userid;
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
                'other' => ['content' => '', 'pathnamehashes' => [$pathnamehash]],
            ];
            if ($userid !== (int)$USER->id) {
                $params['relateduserid'] = $userid;
            }
            $event = \assignsubmission_file\event\assessable_uploaded::create($params);
            $event->set_legacy_files([$pathnamehash => $storedfile]);
            $event->trigger();
        } catch (\Throwable $e) {
            $storedfile->delete();
            throw $e;
        }

        // A successful event dispatch is not confirmation that Turnitin has
        // accepted the submission or generated a similarity report.
        return $pathnamehash;
    }

    /** Delete only this assignment submission's retained secondary copies. */
    public static function delete_copy(int $submissionid): void {
        global $DB;
        $submission = $DB->get_record('assign_submission', ['id' => $submissionid], 'id, assignment', IGNORE_MISSING);
        if (!$submission) {
            return;
        }
        $cm = get_coursemodule_from_instance('assign', $submission->assignment);
        if (!$cm) {
            return;
        }
        $context = \context_module::instance($cm->id);
        get_file_storage()->delete_area_files($context->id, self::COMPONENT, self::FILEAREA, $submissionid);
    }
}
