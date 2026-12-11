
<?php
namespace assignsubmission_externalstorage\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Clean up temporary external-storage backup files.
 *
 * @package assignsubmission_externalstorage
 */
class cleanup_backup_files extends \core\task\scheduled_task {

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string(
            'cleanupbackupfiles',
            'assignsubmission_externalstorage'
        );
    }

    /**
     * Execute cleanup.
     *
     * Files older than seven days are deleted.
     *
     * @return void
     */
    
public function execute() {
    global $DB;

    $cutoff = time() - (7 * DAYSECS);
    $fs = get_file_storage();

    $deleted = 0;
    $lastid = 0;

    while (true) {

        $records = $DB->get_records_select(
            'files',
            'component = ? AND filearea = ? AND filename <> ? ' .
                'AND timecreated < ? AND id > ?',
            [
                'assignsubmission_externalstorage',
                'backup_submission_files',
                '.',
                $cutoff,
                $lastid
            ],
            'id ASC',
            '*',
            0,
            500
        );

        if (!$records) {
            break;
        }

        foreach ($records as $record) {

            $lastid = max($lastid, (int)$record->id);

            try {
                $file = $fs->get_file_instance($record);

                if ($file && !$file->is_directory()) {
                    $file->delete();
                    $deleted++;
                }

            } catch (\Throwable $e) {
                mtrace(
                    'Cleanup failed for file ID ' .
                    $record->id . ': ' . $e->getMessage()
                );
            }
        }
    }

    mtrace(
        'External storage backup cleanup completed. Deleted: ' .
        $deleted
    );
}

}
