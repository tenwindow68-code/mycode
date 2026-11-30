// Last update 30 nov 2026-02:00 pm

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

    /**
     * Return plugin name.
     */
    public function get_name() {
        return get_string(
            'pluginname',
            'assignsubmission_externalstorage'
        );
    }

    /**
     * Get submission metadata.
     */
    private function get_file_submission(int $submissionid) {
        global $DB;

        return $DB->get_record(
            'assignsubmission_externalstorage',
            ['submission' => $submissionid],
            '*',
            IGNORE_MISSING
        );
    }

    /**
     * Add upload element to assignment form.
     */
    
public function get_form_elements(
    $submission,
    MoodleQuickForm $mform,
    stdClass $data
) {
    global $CFG;

    $mform->updateAttributes([
        'enctype' => 'multipart/form-data'
    ]);

    $record = false;

    if ($submission && !empty($submission->id)) {
        $record = $this->get_file_submission(
            (int)$submission->id
        );
    }

    $pluginmaxbytes = (int)get_config(
        'assignsubmission_externalstorage',
        'maxbytes'
    );

    $course = $this->assignment->get_course();

    $moodlemaxbytes = get_max_upload_file_size(
        $CFG->maxbytes,
        $course->maxbytes
    );

    if ($pluginmaxbytes > 0 && $moodlemaxbytes > 0) {
        $maxbytes = min($pluginmaxbytes, $moodlemaxbytes);
    } else if ($pluginmaxbytes > 0) {
        $maxbytes = $pluginmaxbytes;
    } else {
        $maxbytes = $moodlemaxbytes;
    }
    // Moodle native file picker.
    $mform->addElement(
        'file',
        self::UPLOAD_ELEMENT,
        get_string(
            'uploadfile',
            'assignsubmission_externalstorage'
        ),
        ['class' => 'externalstorage-file-input']
    );

    $mform->setMaxFileSize($maxbytes);
    $mform->setType('MAX_FILE_SIZE', PARAM_INT);



    // Display existing submission.
    if ($record) {

        $filedetails = html_writer::div(
            html_writer::tag(
                'strong',
                s($record->filename)
            ) .
            html_writer::tag(
                'span',
                display_size($record->filesize),
                ['class' => 'externalstorage-file-size']
            ),
            'externalstorage-current-file-details'
        );

        $currentfile = html_writer::div(
            html_writer::div(
                'Existing submission',
                'externalstorage-current-file-heading'
            ) .
            $filedetails,
            'externalstorage-current-file'
        );

        $mform->addElement(
            'static',
            'externalstorage_current',
            '',
            $currentfile
        );
    }

    // Preserve existing submission state.
    $mform->addElement(
        'hidden',
        'externalstorage_existing',
        $record ? 1 : 0
    );

    $mform->setType(
        'externalstorage_existing',
        PARAM_INT
    );

    return true;
}


    /**
     * Check whether a file upload was attempted.
     */
    private function has_upload_attempt(): bool {
        if (!isset($_FILES[self::UPLOAD_ELEMENT])) {
            return false;
        }

        return (
            $_FILES[self::UPLOAD_ELEMENT]['error']
            ?? UPLOAD_ERR_NO_FILE
        ) !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * Check uploaded file validity.
     */
    private function has_valid_upload(): bool {
        if (!$this->has_upload_attempt()) {
            return false;
        }

        $upload = $_FILES[self::UPLOAD_ELEMENT];

        return ($upload['error'] ?? UPLOAD_ERR_NO_FILE)
                === UPLOAD_ERR_OK
            && !empty($upload['tmp_name'])
            && is_uploaded_file($upload['tmp_name']);
    }

    /**
     * Check whether the submission form is empty.
     */
    public function submission_is_empty(stdClass $data) {
        if ($this->has_upload_attempt()) {
            return false;
        }

        return empty($data->externalstorage_existing);
    }

    /**
     * Check whether a submission has a file.
     */
    public function is_empty(stdClass $submissionorgrade) {
        if (empty($submissionorgrade->id)) {
            return true;
        }

        return !$this->get_file_submission(
            (int)$submissionorgrade->id
        );
    }

    /**
     * Validate submission before saving.
     */
    public function precheck_submission($submission) {

        if ($this->has_valid_upload()) {
            return true;
        }

        if ($this->has_upload_attempt()) {
            return get_string(
                'uploadfailed',
                'assignsubmission_externalstorage'
            );
        }

        if ($submission && !empty($submission->id)) {
            if ($this->get_file_submission(
                (int)$submission->id
            )) {
                return true;
            }
        }

        return get_string(
            'nofileuploaded',
            'assignsubmission_externalstorage'
        );
    }

    /**
     * Get configured legacy local storage directory.
     */
    private function get_storage_root() {
        $configured = get_config(
            'assignsubmission_externalstorage',
            'storagepath'
        );

        if (empty($configured) ||
                !is_dir($configured) ||
                !is_writable($configured)) {
            return false;
        }

        return realpath($configured);
    }

    /**
     * Resolve a legacy local file path safely.
     */
    private function get_absolute_path(string $storagekey) {
        $root = $this->get_storage_root();

        if (!$root) {
            return false;
        }

        if (!preg_match(
            '#^course_[0-9]+/assign_[0-9]+/submission_[0-9]+/[a-f0-9]{32}\.blob$#',
            $storagekey
        )) {
            return false;
        }

        $path = $root . DIRECTORY_SEPARATOR .
            str_replace('/', DIRECTORY_SEPARATOR, $storagekey);

        if (!is_file($path)) {
            return false;
        }

        $realpath = realpath($path);

        if (!$realpath ||
                strpos(
                    $realpath,
                    $root . DIRECTORY_SEPARATOR
                ) !== 0) {
            return false;
        }

        return $realpath;
    }

    /**
     * Save assignment submission to Azure Blob Storage.
     */
    
public function save(stdClass $submission, stdClass $data) {
    global $DB;

    if (empty($submission->id)) {
        $this->set_error(
            get_string('uploadfailed', 'assignsubmission_externalstorage')
        );
        return false;
    }

    $submissionid = (int)$submission->id;

    $upload = $_FILES[self::UPLOAD_ELEMENT] ?? null;

    // Keep existing file if no replacement is uploaded.
    if (!$upload ||
        ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {

        if ($this->get_file_submission($submissionid)) {
            return true;
        }

        $this->set_error(
            get_string('nofileuploaded', 'assignsubmission_externalstorage')
        );
        return false;
    }

    // Validate upload.
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
        empty($upload['tmp_name']) ||
        !is_uploaded_file($upload['tmp_name'])) {

        $this->set_error(
            get_string('uploadfailed', 'assignsubmission_externalstorage')
        );
        return false;
    }

    // Validate filename.
    $originalname = str_replace('\\', '/', $upload['name'] ?? '');

    $filename = clean_param(
        basename($originalname),
        PARAM_FILE
    );

    if ($filename === '') {
        $this->set_error(
            get_string('invalidfilename', 'assignsubmission_externalstorage')
        );
        return false;
    }

    $filesize = (int)$upload['size'];

    $maxbytes = (int)get_config(
        'assignsubmission_externalstorage',
        'maxbytes'
    );

    if ($maxbytes > 0 && $filesize > $maxbytes) {
        $this->set_error(
            get_string('filetoolarge', 'assignsubmission_externalstorage')
        );
        return false;
    }

    // Assignment information.
    $cm = $this->assignment->get_course_module();

    $courseid = (int)$this->assignment->get_course()->id;
    $assignmentid = (int)$cm->instance;

    
    
        // Check Turnitin settings using the Moodle course module ID.
        $turnitinenabled = false;
        $turnitincheckfailed = false;

        try {
            $turnitinenabled = turnitin_bridge::is_enabled(
                (int)$cm->id
            );
        } catch (\Throwable $e) {

            $turnitincheckfailed = true;

            error_log(
                'TURNITIN CONFIGURATION CHECK FAILED: ' .
                $e->getMessage()
            );
        }



    // Generate storage key.
    try {
        $randomname = bin2hex(random_bytes(16)) . '.blob';
    } catch (\Throwable $e) {
        $this->set_error(
            get_string('uploadfailed', 'assignsubmission_externalstorage')
        );
        return false;
    }

    $storagekey = "course_{$courseid}/assign_{$assignmentid}" .
        "/submission_{$submissionid}/{$randomname}";

    
    // Upload original assignment file directly to Azure.
try {

    azure_blob_storage::upload(
        $upload['tmp_name'],
        $storagekey
    );

} catch (\Throwable $e) {

    error_log(
        'AZURE UPLOAD FAILED: ' . $e->getMessage()
    );

    $this->set_error(
        get_string(
            'uploadfailed',
            'assignsubmission_externalstorage'
        )
    );

    return false;
}
    // Preserve existing metadata.
    $oldrecord = $this->get_file_submission($submissionid);

    // MIME type.
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mimetype = $finfo->file($upload['tmp_name']);

    if (!$mimetype) {
        $mimetype = 'application/octet-stream';
    }

    /*
     * Prepare database record.
     * Preserve existing Turnitin information.
     */
    $now = time();

    $record = new \stdClass();

    $record->assignment = $assignmentid;
    $record->submission = $submissionid;

    $record->userid = !empty($submission->userid)
        ? (int)$submission->userid
        : 0;

    $record->filename = $filename;
    $record->storagekey = $storagekey;
    $record->filesize = $filesize;
    $record->mimetype = $mimetype;

    
/*
 * A new uploaded file is a new Turnitin submission attempt.
 * Do not preserve the previous file's pathnamehash.
 */
        $record->turnitinlastchecked =
        $oldrecord->turnitinlastchecked ?? '';
        $record->turnitinpathnamehash = '';
        $record->moodleitemid = '';
        if ($turnitincheckfailed) {
            $record->turnitinstatus = 'check_failed';
        } else if ($turnitinenabled) {
            $record->turnitinstatus = 'pending';
        } else {
            $record->turnitinstatus = 'disabled';
        }

    /*
     * Save initial metadata before Turnitin processing.
     */
    try {

        if ($oldrecord) {
            $DB->update_record(
                'assignsubmission_externalstorage',
                $record
            );
        } else {
            $record->id = $DB->insert_record(
                'assignsubmission_externalstorage',
                $record
            );
        }

    } catch (\Throwable $e) {

        error_log(
            'EXTERNAL STORAGE DATABASE ERROR: ' .
            $e->getMessage()
        );

        error_log($e->getTraceAsString());

        $this->set_error(
            get_string('uploadfailed', 'assignsubmission_externalstorage')
        );

        return false;
    }

    /*
     * Process Turnitin after metadata exists.
     */
    

/*
 * Process Turnitin after Azure upload and metadata saving.
 *
 * Turnitin must never cancel a successful Azure submission.
 */

if (!isset($turnitincheckfailed)) {
    $turnitincheckfailed = false;
}

if (!isset($turnitinenabled)) {
    $turnitinenabled = false;
}

if ($turnitincheckfailed) {

    error_log(
        'TURNITIN SKIPPED: Configuration check failed.'
    );

} else if (!$turnitinenabled) {

    // Turnitin disabled: Azure submission remains successful.
    error_log(
        'TURNITIN SKIPPED: Disabled for this assignment.'
    );

    try {
        $DB->set_field(
            'assignsubmission_externalstorage',
            'turnitinstatus',
            'disabled',
            ['submission' => $submissionid]
        );
    } catch (\Throwable $e) {
        error_log(
            'TURNITIN STATUS UPDATE FAILED: ' .
            $e->getMessage()
        );
    }

} else {

    // Turnitin enabled: attempt secondary Moodle file creation.
    try {

        $pathnamehash = turnitin_bridge::submit(
            $this->assignment,
            $submission,
            $upload['tmp_name'],
            $filename
        );

        if (empty($pathnamehash)) {
            throw new \moodle_exception(
                'Turnitin bridge returned an empty pathnamehash'
            );
        }

        $DB->set_field(
            'assignsubmission_externalstorage',
            'turnitinpathnamehash',
            $pathnamehash,
            ['submission' => $submissionid]
        );

        $DB->set_field(
            'assignsubmission_externalstorage',
            'turnitinstatus',
            'event_triggered',
            ['submission' => $submissionid]
        );

        $DB->set_field(
            'assignsubmission_externalstorage',
            'turnitinlastchecked',
            time(),
            ['submission' => $submissionid]
        );

        error_log(
            'TURNITIN EVENT TRIGGERED: ' . $pathnamehash
        );

    } catch (\Throwable $e) {

        error_log(
            'TURNITIN BRIDGE ERROR: ' . $e->getMessage()
        );

        // Do not allow Turnitin errors to cancel Azure submission.
        try {
            $DB->set_field(
                'assignsubmission_externalstorage',
                'turnitinstatus',
                'failed',
                ['submission' => $submissionid]
            );
        } catch (\Throwable $dbe) {
            error_log(
                'TURNITIN DATABASE UPDATE ERROR: ' .
                $dbe->getMessage()
            );
        }
    }
}

    /*
     * Delete previous blob only after successful metadata save.
     */
    if ($oldrecord &&
        $oldrecord->storagekey !== $storagekey) {

        try {
            azure_blob_storage::delete(
                $oldrecord->storagekey
            );
        } catch (\Throwable $e) {
            error_log(
                'OLD AZURE BLOB CLEANUP ERROR: ' .
                $e->getMessage()
            );
        }
    }

    return true;
}


    /**
     * Display submission summary and download link.
     */
    public function view_summary(
        stdClass $submission,
        &$showviewlink
    ) {
        $showviewlink = false;

        $record = $this->get_file_submission(
            (int)$submission->id
        );

        if (!$record) {
            return '';
        }

        $url = new moodle_url(
            '/mod/assign/submission/externalstorage/download.php',
            [
                'submissionid' => $submission->id
            ]
        );

        return html_writer::link(
            $url,
            s($record->filename),
            [
                'target' => '_blank',
                'rel' => 'noopener noreferrer'
            ]
        );
    }

    /**
     * Display submitted file.
     */
    public function view(stdClass $submissionorgrade) {
        if (empty($submissionorgrade->id)) {
            return '';
        }

        $showviewlink = false;

        return $this->view_summary(
            $submissionorgrade,
            $showviewlink
        );
    }

    /**
     * Remove a submission file.
     */
    public function remove(stdClass $submission) {
        global $DB;

        $record = $this->get_file_submission(
            (int)$submission->id
        );

        if (!$record) {
            return true;
        }

        $path = $this->get_absolute_path(
            $record->storagekey
        );

        try {
            if ($path && is_file($path)) {
                if (!unlink($path)) {
                    return false;
                }
            } else {
                azure_blob_storage::delete(
                    $record->storagekey
                );
            }
        } catch (\Throwable $e) {
            debugging(
                'Submission deletion failed: ' .
                    $e->getMessage(),
                DEBUG_DEVELOPER
            );

            return false;
        }

        $DB->delete_records(
            'assignsubmission_externalstorage',
            ['id' => $record->id]
        );

        return true;
    }

    /**
     * Delete all files belonging to an assignment.
     */
    public function delete_instance() {
        global $DB;

        $assignmentid = (int)$this->assignment
            ->get_course_module()->instance;

        $records = $DB->get_records(
            'assignsubmission_externalstorage',
            ['assignment' => $assignmentid]
        );

        foreach ($records as $record) {
            $path = $this->get_absolute_path(
                $record->storagekey
            );

            try {
                if ($path && is_file($path)) {
                    if (!unlink($path)) {
                        return false;
                    }
                } else {
                    azure_blob_storage::delete(
                        $record->storagekey
                    );
                }
            } catch (\Throwable $e) {
                debugging(
                    'Assignment file cleanup failed: ' .
                        $e->getMessage(),
                    DEBUG_DEVELOPER
                );

                return false;
            }
        }

        $DB->delete_records(
            'assignsubmission_externalstorage',
            ['assignment' => $assignmentid]
        );

        return true;
    }
}
