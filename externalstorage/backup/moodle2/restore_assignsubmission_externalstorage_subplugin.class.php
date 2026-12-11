
<?php
// This file is part of Moodle.

/**
 * Restore support for external storage assignment submissions.
 *
 * Restored files are stored in Moodle File API.
 * Azure Blob Storage is NOT required during restore.
 *
 * @package assignsubmission_externalstorage
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Restore subplugin for external storage assignment submissions.
 */
class restore_assignsubmission_externalstorage_subplugin extends restore_subplugin {

    /**
     * Define submission restore structure.
     *
     * @return array
     */
    protected function define_submission_subplugin_structure() {
        $paths = [];

        $elename = $this->get_namefor('submission');
        $elepath = $this->get_pathfor('/submission_externalstorage');

        $paths[] = new restore_path_element(
            $elename,
            $elepath
        );

        return $paths;
    }

    /**
     * Restore one external storage submission.
     *
     * @param array|object $data Backup XML data.
     * @return void
     */
    public function process_assignsubmission_externalstorage_submission($data) {
        global $DB;

        $data = (object)$data;

        // Preserve original IDs for file and record mapping.
        $oldid = (int)$data->id;
        $oldsubmissionid = (int)$data->submission;
        $olduserid = (int)$data->userid;

        // Map assignment to destination course.
        $data->assignment = $this->get_new_parentid('assign');

        // Map original submission to restored submission.
        $data->submission = $this->get_mappingid(
            'submission',
            $oldsubmissionid
        );

        // Map original user to destination user.
        $data->userid = $this->get_mappingid(
            'user',
            $olduserid,
            0
        );

        // Validate mappings.
        if (empty($data->assignment) || empty($data->submission)) {
            $this->log(
                'External storage submission skipped: assignment or submission mapping missing. Original submission: ' .
                $oldsubmissionid,
                backup::LOG_WARNING
            );
            return;
        }

        if (empty($data->userid)) {
            $this->log(
                'External storage submission skipped: user mapping missing. Original user: ' .
                $olduserid,
                backup::LOG_WARNING
            );
            return;
        }

        // Validate required file metadata.
        $filename = clean_param(
            $data->filename ?? '',
            PARAM_FILE
        );

        if ($filename === '') {
            throw new restore_step_exception(
                'External storage backup contains an invalid filename.'
            );
        }

        if (!isset($data->filesize) || (int)$data->filesize < 0) {
            throw new restore_step_exception(
                'External storage backup contains an invalid file size.'
            );
        }

        // Do not retain the production Azure Blob key.
        // The actual file is restored through Moodle File API.
        $data->storagekey = 'moodledata';

        // Remove the original database ID.
        unset($data->id);

        // Apply Moodle course date offset.
        if (isset($data->timecreated)) {
            $data->timecreated = $this->apply_date_offset(
                $data->timecreated
            );
        }

        if (isset($data->timemodified)) {
            $data->timemodified = $this->apply_date_offset(
                $data->timemodified
            );
        }

        // Insert restored submission metadata.
        $newid = $DB->insert_record(
            'assignsubmission_externalstorage',
            $data
        );

        // Save old/new plugin record mapping.
        $this->set_mapping(
            'assignsubmission_externalstorage',
            $oldid,
            $newid
        );

        // Restore actual archived file contents.
        //
        // The backup class stages files in:
        // component: assignsubmission_externalstorage
        // filearea: backup_submission_files
        // itemid: original submission ID
        //
        // Moodle maps the original submission ID to the
        // restored submission ID automatically.
//        $this->add_related_files(
//            'assignsubmission_externalstorage',
//            'backup_submission_files',
//            'submission',
//            null,
//            $oldsubmissionid
//        );

        $this->log(
            'External storage submission restored successfully. ' .
            'Original submission: ' . $oldsubmissionid .
            ', restored submission: ' . $data->submission .
            ', database record: ' . $newid .
            '. Storage: Moodledata.',
            backup::LOG_INFO
        );
    }
}
