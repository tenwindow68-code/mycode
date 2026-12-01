<?php

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/classes/local/azure_blob_storage.php');

use assignsubmission_externalstorage\local\azure_blob_storage;
use assignsubmission_externalstorage\local\turnitin_bridge;

/**
 * Azure Blob Storage assignment submission plugin.
 */
class assign_submission_externalstorage extends assign_submission_plugin {

    const UPLOAD_ELEMENT = 'externalstorage_file';

    public function get_name() {
        return get_string('pluginname', 'assignsubmission_externalstorage');
    }

    /** Get this plugin's metadata for an assignment submission. */
    private function get_file_submission(int $submissionid) {
        global $DB;
        return $DB->get_record('assignsubmission_externalstorage', ['submission' => $submissionid], '*', IGNORE_MISSING);
    }

    public function get_form_elements($submission, MoodleQuickForm $mform, stdClass $data) {
        global $CFG;

        $mform->updateAttributes(['enctype' => 'multipart/form-data']);
        $record = ($submission && !empty($submission->id)) ?
            $this->get_file_submission((int)$submission->id) : false;

        $pluginmaxbytes = (int)get_config('assignsubmission_externalstorage', 'maxbytes');
        $course = $this->assignment->get_course();
        $moodlemaxbytes = get_max_upload_file_size($CFG->maxbytes, $course->maxbytes);
        if ($pluginmaxbytes > 0 && $moodlemaxbytes > 0) {
            $maxbytes = min($pluginmaxbytes, $moodlemaxbytes);
        } else {
            $maxbytes = $pluginmaxbytes > 0 ? $pluginmaxbytes : $moodlemaxbytes;
        }

        $mform->addElement('file', self::UPLOAD_ELEMENT,
            get_string('uploadfile', 'assignsubmission_externalstorage'),
            ['class' => 'externalstorage-file-input']);
        $mform->setMaxFileSize($maxbytes);
        $mform->setType('MAX_FILE_SIZE', PARAM_INT);

        if ($record) {
            $details = html_writer::div(
                html_writer::tag('strong', s($record->filename)) .
                html_writer::tag('span', display_size($record->filesize),
                    ['class' => 'externalstorage-file-size']),
                'externalstorage-current-file-details');
            $mform->addElement('static', 'externalstorage_current', '',
                html_writer::div($details, 'externalstorage-current-file'));
        }

        $mform->addElement('hidden', 'externalstorage_existing', $record ? 1 : 0);
        $mform->setType('externalstorage_existing', PARAM_INT);
        return true;
    }

    private function has_upload_attempt(): bool {
        return isset($_FILES[self::UPLOAD_ELEMENT]) &&
            ($_FILES[self::UPLOAD_ELEMENT]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    private function has_valid_upload(): bool {
        if (!$this->has_upload_attempt()) {
            return false;
        }
        $upload = $_FILES[self::UPLOAD_ELEMENT];
        return ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK &&
            !empty($upload['tmp_name']) && is_uploaded_file($upload['tmp_name']);
    }

    public function submission_is_empty(stdClass $data) {
        return !$this->has_upload_attempt() && empty($data->externalstorage_existing);
    }

    public function is_empty(stdClass $submissionorgrade) {
        return empty($submissionorgrade->id) ||
            !$this->get_file_submission((int)$submissionorgrade->id);
    }

    public function precheck_submission($submission) {
        if ($this->has_valid_upload()) {
            return true;
        }
        if ($this->has_upload_attempt()) {
            return get_string('uploadfailed', 'assignsubmission_externalstorage');
        }
        if ($submission && !empty($submission->id) &&
                $this->get_file_submission((int)$submission->id)) {
            return true;
        }
        return get_string('nofileuploaded', 'assignsubmission_externalstorage');
    }

    /** Resolve a legacy local-storage key without permitting path traversal. */
    private function get_absolute_path(string $storagekey) {
        $configured = get_config('assignsubmission_externalstorage', 'storagepath');
        if (empty($configured) || !is_dir($configured)) {
            return false;
        }
        $root = realpath($configured);
        if (!$root || !preg_match('#^course_[0-9]+/assign_[0-9]+/submission_[0-9]+/[a-f0-9]{32}\.blob$#', $storagekey)) {
            return false;
        }
        $path = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storagekey));
        if (!$path || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
            return false;
        }
        return $path;
    }

    /**
     * Save Azure metadata first; Turnitin is best-effort and never invalidates
     * a successful Azure submission.
     */
    public function save(stdClass $submission, stdClass $data) {
        global $DB;

        if (empty($submission->id)) {
            $this->set_error(get_string('uploadfailed', 'assignsubmission_externalstorage'));
            return false;
        }
        $submissionid = (int)$submission->id;
        $upload = $_FILES[self::UPLOAD_ELEMENT] ?? null;
        if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            if ($this->get_file_submission($submissionid)) {
                return true;
            }
            $this->set_error(get_string('nofileuploaded', 'assignsubmission_externalstorage'));
            return false;
        }
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
                empty($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) {
            $this->set_error(get_string('uploadfailed', 'assignsubmission_externalstorage'));
            return false;
        }

        $filename = clean_param(basename(str_replace('\\', '/', $upload['name'] ?? '')), PARAM_FILE);
        if ($filename === '') {
            $this->set_error(get_string('invalidfilename', 'assignsubmission_externalstorage'));
            return false;
        }
        $filesize = (int)($upload['size'] ?? 0);
        $maxbytes = (int)get_config('assignsubmission_externalstorage', 'maxbytes');
        if ($maxbytes > 0 && $filesize > $maxbytes) {
            $this->set_error(get_string('filetoolarge', 'assignsubmission_externalstorage'));
            return false;
        }

        $cm = $this->assignment->get_course_module();
        $courseid = (int)$this->assignment->get_course()->id;
        $assignmentid = (int)$cm->instance;
        try {
            $storagekey = 'course_' . $courseid . '/assign_' . $assignmentid .
                '/submission_' . $submissionid . '/' . bin2hex(random_bytes(16)) . '.blob';
        } catch (\Throwable $e) {
            $this->set_error(get_string('uploadfailed', 'assignsubmission_externalstorage'));
            return false;
        }

        $oldrecord = $this->get_file_submission($submissionid);
        $mimetype = (new \finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']) ?: 'application/octet-stream';

        try {
            azure_blob_storage::upload($upload['tmp_name'], $storagekey);
        } catch (\Throwable $e) {
            error_log('EXTERNAL STORAGE AZURE UPLOAD FAILED: ' . $e->getMessage());
            $this->set_error(get_string('uploadfailed', 'assignsubmission_externalstorage'));
            return false;
        }

        // The plugin schema contains these Turnitin fields; the integration
        // status reflects dispatch only, not a confirmed Turnitin report.
        $turnitinenabled = false;
        $turnitincheckfailed = false;
        try {
            $turnitinenabled = turnitin_bridge::is_enabled((int)$cm->id);
        } catch (\Throwable $e) {
            $turnitincheckfailed = true;
            error_log('EXTERNAL STORAGE TURNITIN ENABLE CHECK FAILED: ' . $e->getMessage());
        }

        $now = time();
        $record = (object)[
            'assignment' => $assignmentid,
            'submission' => $submissionid,
            'userid' => !empty($submission->userid) ? (int)$submission->userid : 0,
            'filename' => $filename,
            'storagekey' => $storagekey,
            'filesize' => $filesize,
            'mimetype' => $mimetype,
            'turnitinpathnamehash' => null,
            'turnitinstatus' => $turnitincheckfailed ? 'check_failed' : ($turnitinenabled ? 'pending' : 'disabled'),
            'turnitinlastchecked' => null,
            'timemodified' => $now,
        ];

        try {
            if ($oldrecord) {
                $record->id = $oldrecord->id;
                $record->timecreated = $oldrecord->timecreated;
                $DB->update_record('assignsubmission_externalstorage', $record);
            } else {
                $record->timecreated = $now;
                $record->id = $DB->insert_record('assignsubmission_externalstorage', $record);
            }
        } catch (\Throwable $e) {
            try {
                azure_blob_storage::delete($storagekey);
            } catch (\Throwable $cleanup) {
                error_log('Azure cleanup after DB failure failed: ' . $cleanup->getMessage());
            }
            error_log('EXTERNAL STORAGE METADATA SAVE FAILED: ' . $e->getMessage());
            $this->set_error(get_string('uploadfailed', 'assignsubmission_externalstorage'));
            return false;
        }

        if ($turnitincheckfailed) {
            $status = 'check_failed';
        } else if (!$turnitinenabled) {
            $status = 'disabled';
        } else {
            try {
                $pathnamehash = turnitin_bridge::submit($this->assignment, $submission, $upload['tmp_name'], $filename);
                $DB->set_field('assignsubmission_externalstorage', 'turnitinpathnamehash', $pathnamehash,
                    ['submission' => $submissionid]);
                $status = 'event_triggered';
            } catch (\Throwable $e) {
                $status = 'failed';
                error_log('EXTERNAL STORAGE TURNITIN DISPATCH FAILED: ' . $e->getMessage());
            }
        }

        // Never allow Turnitin errors to undo the Azure submission.
        try {
            $DB->set_field('assignsubmission_externalstorage', 'turnitinstatus', $status,
                ['submission' => $submissionid]);
            $DB->set_field('assignsubmission_externalstorage', 'turnitinlastchecked', $now,
                ['submission' => $submissionid]);
        } catch (\Throwable $e) {
            error_log('EXTERNAL STORAGE TURNITIN STATUS UPDATE FAILED: ' . $e->getMessage());
        }

        if ($oldrecord && $oldrecord->storagekey !== $storagekey) {
            try {
                azure_blob_storage::delete($oldrecord->storagekey);
            } catch (\Throwable $e) {
                error_log('OLD AZURE BLOB CLEANUP FAILED: ' . $e->getMessage());
            }
        }
        return true;
    }

    public function view_summary(stdClass $submission, &$showviewlink) {
        $showviewlink = false;
        $record = $this->get_file_submission((int)$submission->id);
        if (!$record) {
            return '';
        }
        $url = new moodle_url('/mod/assign/submission/externalstorage/download.php',
            ['submissionid' => $submission->id]);
        return html_writer::link($url, s($record->filename),
            ['target' => '_blank', 'rel' => 'noopener noreferrer']);
    }

    public function view(stdClass $submissionorgrade) {
        if (empty($submissionorgrade->id)) {
            return '';
        }
        $showviewlink = false;
        return $this->view_summary($submissionorgrade, $showviewlink);
    }

    public function remove(stdClass $submission) {
        global $DB;
        $record = $this->get_file_submission((int)$submission->id);
        if (!$record) {
            return true;
        }
        try {
            azure_blob_storage::delete($record->storagekey);
        } catch (\Throwable $e) {
            debugging('Submission deletion failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
        try {
            turnitin_bridge::delete_copy((int)$submission->id);
        } catch (\Throwable $e) {
            debugging('Turnitin copy cleanup failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        $DB->delete_records('assignsubmission_externalstorage', ['id' => $record->id]);
        return true;
    }

    public function delete_instance() {
        global $DB;
        $assignmentid = (int)$this->assignment->get_course_module()->instance;
        $records = $DB->get_records('assignsubmission_externalstorage', ['assignment' => $assignmentid]);
        foreach ($records as $record) {
            try {
                azure_blob_storage::delete($record->storagekey);
            } catch (\Throwable $e) {
                debugging('Assignment file cleanup failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return false;
            }
            try {
                turnitin_bridge::delete_copy((int)$record->submission);
            } catch (\Throwable $e) {
                debugging('Turnitin copy cleanup failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        $DB->delete_records('assignsubmission_externalstorage', ['assignment' => $assignmentid]);
        return true;
    }
}
