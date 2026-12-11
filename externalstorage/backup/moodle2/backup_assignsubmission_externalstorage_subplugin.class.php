
<?php
// This file is part of Moodle.

defined('MOODLE_INTERNAL') || die();

/**
 * Backup structure for Azure external-storage submissions.
 *
 * @package assignsubmission_externalstorage
 */
class backup_assignsubmission_externalstorage_subplugin
        extends backup_subplugin {

    /**
     * Define assignment submission backup structure.
     *
     * @return backup_subplugin_element
     */
    protected function define_submission_subplugin_structure() {

        // Get the submission plugin element.
        $subplugin = $this->get_subplugin_element();

        // Create XML wrapper.
        $wrapper = new backup_nested_element(
            $this->get_recommended_name()
        );

        // Create submission metadata element.
        $submissionelement = new backup_nested_element(
            'submission_externalstorage',
            null,
            [
                'id',
                'assignment',
                'submission',
                'userid',
                'filename',
                'storagekey',
                'filesize',
                'mimetype',
                'timecreated',
                'timemodified'
            ]
        );

        // Connect elements.
        $subplugin->add_child($wrapper);
        $wrapper->add_child($submissionelement);

        // Get metadata for the current assignment submission.
        $submissionelement->set_source_table(
            'assignsubmission_externalstorage',
            [
                'submission' => backup::VAR_PARENTID
            ]
        );

        // Include Moodle File API files associated with this submission.
        $submissionelement->annotate_files(
            'assignsubmission_externalstorage',
            'backup_submission_files',
            'submission'
        );

        return $subplugin;
    }
}
