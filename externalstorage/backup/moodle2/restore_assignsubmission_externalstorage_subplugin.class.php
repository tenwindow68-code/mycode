
<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle 5.1 backup/restore support for external storage submissions.

defined('MOODLE_INTERNAL') || die();

/**
 * Restore subplugin for external storage assignment submissions.
 */
class restore_assignsubmission_externalstorage_subplugin extends restore_subplugin {

    /**
     * Define the submission structure to restore.
     *
     * @return array
     */
    protected function define_submission_subplugin_structure() {
        $paths = [];

        $elename = $this->get_namefor('submission');
        $elepath = $this->get_pathfor('/submission_externalstorage');

        $paths[] = new restore_path_element($elename, $elepath);

        return $paths;
    }

    /**
     * Restore one external storage submission.
     *
     * @param mixed $data Backup XML data.
     * @return void
     */
    public function process_assignsubmission_externalstorage_submission($data) {
        global $DB;

        $data = (object) $data;

        // Keep original IDs for mapping and logging.
        $oldid = $data->id;
        $oldsubmissionid = $data->submission;
        $olduserid = $data->userid;

        // Map assignment to the restored assignment.
        $data->assignment = $this->get_new_parentid('assign');

        // Map submission to the restored submission.
        $data->submission = $this->get_mappingid(
            'submission',
            $oldsubmissionid
        );

        // Map the original user to the restored user.
        $data->userid = $this->get_mappingid(
            'user',
            $olduserid,
            0
        );

        // Check required mappings.
        if (empty($data->assignment) || empty($data->submission)) {
            $this->log(
                'External storage submission skipped: assignment or submission mapping missing.',
                backup::LOG_WARNING
            );
            return;
        }

        if (empty($data->userid)) {
            $this->log(
                'External storage submission skipped: user mapping missing.',
                backup::LOG_WARNING
            );
            return;
        }

        // Original Azure Blob key from the backup.
        $sourceblob = $data->storagekey;

        if (empty($sourceblob)) {
            throw new restore_step_exception(
                'External storage backup is missing the original storage key.'
            );
        }

        // Create a unique destination key for the restored submission.
        $filename = clean_param($data->filename, PARAM_FILE);

        if (empty($filename)) {
            $filename = 'submission_file';
        }

        $destinationblob = 'restored/assign_' . $data->assignment .
            '/submission_' . $data->submission .
            '/' . bin2hex(random_bytes(8)) . '_' . $filename;

        // Copy the original Azure Blob to a new independent Blob.
        // The original Blob is not deleted or modified.
        try {
            \assignsubmission_externalstorage\local\azure_blob_storage::copy_blob(
                $sourceblob,
                $destinationblob
            );
        } catch (\Throwable $e) {
            debugging(
                'Azure Blob restore failed for submission ' .
                $oldsubmissionid . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );

            throw $e;
        }

        // Store the new Blob key in the restored metadata.
        $data->storagekey = $destinationblob;

        // Do not reuse the original database record ID.
        unset($data->id);

        // Apply Moodle course date offset.
        if (isset($data->timecreated)) {
            $data->timecreated = $this->apply_date_offset($data->timecreated);
        }

        if (isset($data->timemodified)) {
            $data->timemodified = $this->apply_date_offset($data->timemodified);
        }

        // Insert restored submission metadata.
        $newid = $DB->insert_record(
            'assignsubmission_externalstorage',
            $data
        );

        // Save the old/new record mapping.
        $this->set_mapping(
            'assignsubmission_externalstorage',
            $oldid,
            $newid
        );

        $this->log(
            'External storage submission restored. New record ID: ' .
            $newid . ', new Blob: ' . $destinationblob,
            backup::LOG_INFO
        );
    }
}
