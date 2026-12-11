
<?php
// Download assignment submissions from Azure Blob Storage.

require_once(__DIR__ . '/../../../../config.php');

require_once(__DIR__ . '/classes/local/azure_blob_storage.php');

use assignsubmission_externalstorage\local\azure_blob_storage;

$submissionid = required_param('submissionid', PARAM_INT);

// Get submission.
$submission = $DB->get_record(
    'assign_submission',
    ['id' => $submissionid],
    '*',
    MUST_EXIST
);

// Get assignment.
$assignment = $DB->get_record(
    'assign',
    ['id' => $submission->assignment],
    '*',
    MUST_EXIST
);

// Get course module.
$cm = get_coursemodule_from_instance(
    'assign',
    $assignment->id,
    $assignment->course,
    false,
    MUST_EXIST
);

// Verify login and permissions.
require_login($assignment->course, false, $cm);

$context = context_module::instance($cm->id);

require_capability('mod/assign:view', $context);

// Allow submission owner or grading user.
if (!has_capability('mod/assign:grade', $context) &&
    (int)$submission->userid !== (int)$USER->id) {

    throw new required_capability_exception(
        $context,
        'mod/assign:view',
        'nopermissions',
        ''
    );
}

// Get Azure file metadata.
$record = $DB->get_record(
    'assignsubmission_externalstorage',
    ['submission' => $submissionid],
    '*',
    MUST_EXIST
);

// Validate old and category-based storage keys.
if (!azure_blob_storage::is_valid_blob_name($record->storagekey)) {
    throw new moodle_exception('filenotfound');
}

// Validate filename.
$filename = clean_filename($record->filename);

if ($filename === '') {
    throw new moodle_exception('filenotfound');
}

// Check Azure download.
try {

    $stream = azure_blob_storage::download($record->storagekey);

} catch (\Throwable $e) {

    error_log(
        'Azure assignment download failed: ' . $e->getMessage()
    );

    throw new moodle_exception('filenotfound');
}

if (!is_resource($stream)) {
    throw new moodle_exception('filenotfound');
}

// Create temporary file outside public web directory.
$tempdir = $CFG->tempdir;

if (!is_dir($tempdir) || !is_writable($tempdir)) {
    fclose($stream);
    throw new moodle_exception('filenotfound');
}

$tempfile = tempnam($tempdir, 'azureassign_');

if ($tempfile === false) {
    fclose($stream);
    throw new moodle_exception('filenotfound');
}
// Set restrictive permissions on temporary file.
if (!chmod($tempfile, 0600)) {
    fclose($stream);
    @unlink($tempfile);
    throw new moodle_exception('cannotcreatetempfile');
}

// Open temporary destination.
$destination = fopen($tempfile, 'wb');

if ($destination === false) {
    fclose($stream);
    @unlink($tempfile);
    throw new moodle_exception('cannotcreatetempfile');
}

// Copy Azure stream.
try {

    $copied = stream_copy_to_stream($stream, $destination);

} catch (\Throwable $e) {

    $copied = false;

    error_log('Azure stream copy failed: ' . $e->getMessage());

} finally {

    fclose($stream);
    fclose($destination);
}

// Verify downloaded file.
if ($copied === false ||
    (int)$copied !== (int)$record->filesize ||
    !is_readable($tempfile)) {

    @unlink($tempfile);

    throw new moodle_exception('filenotfound');
}

// Remove temporary file after download finishes.
register_shutdown_function(static function() use ($tempfile) {

    if (is_file($tempfile)) {
        @unlink($tempfile);
    }

});

// Determine MIME type.
$mimetype = !empty($record->mimetype)
    ? $record->mimetype
    : get_mimetype_for_sending($filename);

// Allow browser preview for selected extensions.
$extension = strtolower(
    pathinfo($filename, PATHINFO_EXTENSION)
);

$inlineextensions = [
    'pdf',
    'jpg',
    'jpeg',
    'png',
    'gif',
    'webp',
    'txt',
    'mp3',
    'wav',
    'ogg',
    'mp4',
    'webm',
];

$openinline = in_array(
    $extension,
    $inlineextensions,
    true
);

// Clear accidental output buffers.
if (ob_get_level() > 0) {
    ob_clean();
}

// Send file to browser.
send_file(
    $tempfile,
    $filename,
    0,
    0,
    false,
    !$openinline,
    $mimetype
);
