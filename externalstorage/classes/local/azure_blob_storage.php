<?php
namespace assignsubmission_externalstorage\local;
defined('MOODLE_INTERNAL') || die();

class azure_blob_storage {

    private static function get_client() {
        global $CFG;

        require_once($CFG->dirroot . '/../vendor/autoload.php');

        $accounturl = trim(get_config(
            'assignsubmission_externalstorage',
            'azure_account_url'
        ));

        $sas = trim(get_config(
            'assignsubmission_externalstorage',
            'azure_sas_token'
        ));

        if (empty($accounturl) || empty($sas)) {
            throw new \moodle_exception('Azure configuration is incomplete');
        }

        $accounturl = rtrim($accounturl, '/');
        $sas = ltrim($sas, '?');

        $host = parse_url($accounturl, PHP_URL_HOST);

        if (!$host ||
            !preg_match('/^([a-z0-9]+)\.blob\.core\.windows\.net$/i', $host)) {
            throw new \moodle_exception('Invalid Azure Blob endpoint');
        }

        $connectionString =
            'BlobEndpoint=' . $accounturl . ';' .
            'SharedAccessSignature=' . $sas;

        $previousHandler = null;

        $temporaryHandler = function(
            $severity,
            $message,
            $file,
            $line
        ) use (&$previousHandler) {

            if (
                ($severity === E_DEPRECATED ||
                 $severity === E_USER_DEPRECATED) &&
                strpos(
                    $file,
                    '/vendor/microsoft/azure-storage-common/'
                ) !== false
            ) {
                return true;
            }

            if (is_callable($previousHandler)) {
                return $previousHandler(
                    $severity,
                    $message,
                    $file,
                    $line
                );
            }

            return false;
        };

        $previousHandler = set_error_handler($temporaryHandler);

        try {
            return \MicrosoftAzure\Storage\Blob\BlobRestProxy::createBlobService(
                $connectionString
            );
        } finally {
            restore_error_handler();
        }
    }

    private static function get_container(): string {
        $container = get_config(
            'assignsubmission_externalstorage',
            'azure_container'
        );

        if (empty($container)) {
            throw new \moodle_exception('Azure container is not configured');
        }

        return $container;
    }

    /**
     * Create a safe category folder name.
     */
    private static function safe_category_name(string $name): string {
        $name = trim($name);

        $name = clean_param($name, PARAM_FILE);

        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'Unnamed';
        }

        return $name;
    }

    /**
     * Get complete category hierarchy.
     *
     * Example:
     * Category_2026_12/Sem1_34
     */
    
public static function get_category_path(int $courseid): string {
    global $DB;

    $course = $DB->get_record(
        'course',
        ['id' => $courseid],
        'id, category',
        MUST_EXIST
    );

    $categoryid = (int)$course->category;

    if ($categoryid <= 0) {
        return 'Uncategorized_0';
    }

    $category = $DB->get_record(
        'course_categories',
        ['id' => $categoryid],
        'id, name, path',
        MUST_EXIST
    );

    $categoryids = array_filter(
        explode('/', trim($category->path, '/'))
    );

    $folders = [];

    foreach ($categoryids as $id) {
        $id = (int)$id;

        $record = $DB->get_record(
            'course_categories',
            ['id' => $id],
            'id, name'
        );

        if (!$record) {
            continue;
        }

        $name = self::safe_category_name($record->name);

        $folders[] = $name . '_' . $record->id;
    }

    if (empty($folders)) {
        throw new \moodle_exception(
            'Unable to resolve course category path'
        );
    }

    return implode('/', $folders);
}


    /**
     * Generate category-based Azure storage key.
     */
   
public static function build_submission_blob_name(
    int $courseid,
    int $assignmentid,
    int $submissionid,
    string $filename
): string {
    global $DB;

    $course = $DB->get_record(
        'course',
        ['id' => $courseid],
        'id, shortname',
        MUST_EXIST
    );

    $courseshortname = clean_param(
        $course->shortname,
        PARAM_FILE
    );

    if ($courseshortname === '') {
        throw new \moodle_exception('Invalid course shortname');
    }

    $filename = clean_param(basename($filename), PARAM_FILE);

    if ($filename === '') {
        throw new \moodle_exception('Invalid filename');
    }

    return self::get_category_path($courseid) .
        "/{$courseshortname}_{$courseid}" .
        "/assign_{$assignmentid}" .
        "/submission_{$submissionid}/" .
        $filename;
}


    /**
     * Validate generated or stored blob key.
     *
     * Supports both old and category-based paths.
     */
   

public static function is_valid_blob_name(string $blobname): bool {

    if (
        $blobname === '' ||
        strlen($blobname) > 1024 ||
        strpos($blobname, '\\') !== false ||
        strpos($blobname, "\0") !== false
    ) {
        return false;
    }

    $parts = explode('/', $blobname);

    // Minimum: course/assign/submission/file.
    if (count($parts) < 4) {
        return false;
    }

    // Reject empty or unsafe path segments.
    foreach ($parts as $part) {
        if (
            $part === '' ||
            $part === '.' ||
            $part === '..' ||
            preg_match('/[\x00-\x1F\x7F]/', $part)
        ) {
            return false;
        }
    }

    $total = count($parts);

    $filename = $parts[$total - 1];
    $submissionfolder = $parts[$total - 2];
    $assignmentfolder = $parts[$total - 3];
    $coursefolder = $parts[$total - 4];

    // Validate assignment folder.
    if (!preg_match('/^assign_[0-9]+$/', $assignmentfolder)) {
        return false;
    }

    // Validate submission folder.
    if (!preg_match('/^submission_[0-9]+$/', $submissionfolder)) {
        return false;
    }

    // Validate course folder.
    if ($total === 4) {

        // Old structure: course_74.
        if (!preg_match('/^course_[0-9]+$/', $coursefolder)) {
            return false;
        }

    } else {

        // New structure: CourseShortname_74.
        if (!preg_match('/^.+_[0-9]+$/u', $coursefolder)) {
            return false;
        }

        // Validate every category folder.
        for ($i = 0; $i < $total - 4; $i++) {
            if (!preg_match('/^.+_[0-9]+$/u', $parts[$i])) {
                return false;
            }
        }
    }

    // Validate filename: allow safe filenames without directory separators.
    if (
        $filename === '' ||
        $filename !== basename($filename) ||
        strpos($filename, '..') !== false
    ) {
        return false;
    }

    return true;
}

//vraj

    /**
     * Upload a file.
     */
    public static function upload(string $localpath, string $blobname): void {

        if (!self::is_valid_blob_name($blobname)) {
            throw new \moodle_exception('Invalid Azure blob path');
        }

        if (!is_readable($localpath)) {
            throw new \moodle_exception('Uploaded file is not readable');
        }

        $client = self::get_client();
        $stream = fopen($localpath, 'rb');

        if (!$stream) {
            throw new \moodle_exception('Unable to open uploaded file');
        }

        try {
            $client->createBlockBlob(
                self::get_container(),
                $blobname,
                $stream
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Download a blob.
     */
    public static function download(string $blobname) {

        if (!self::is_valid_blob_name($blobname)) {
            throw new \moodle_exception('Invalid Azure blob path');
        }

        try {
            $result = self::get_client()->getBlob(
                self::get_container(),
                $blobname
            );

            $stream = $result->getContentStream();

            if (!is_resource($stream)) {
                throw new \moodle_exception('Unable to retrieve Azure blob');
            }

            return $stream;

        } catch (\Throwable $e) {
            error_log('Azure download error: ' . $e->getMessage());

            throw new \moodle_exception(
                'Unable to download file from Azure Storage'
            );
        }
    }

    /**
     * Copy an Azure blob.
     */
    public static function copy_blob(
        string $sourceblob,
        string $destinationblob
    ): void {

        if (!self::is_valid_blob_name($sourceblob) ||
            !self::is_valid_blob_name($destinationblob)) {
            throw new \moodle_exception('Invalid Azure blob path');
        }

        self::get_client()->copyBlob(
            self::get_container(),
            $destinationblob,
            self::get_container(),
            $sourceblob
        );
    }
public static function download_blob(
    string $blobname,
    string $destination
): void {

    if (!self::is_valid_blob_name($blobname)) {
        throw new \moodle_exception('Invalid Azure blob path');
    }

    $blob = self::get_client()->getBlob(
        self::get_container(),
        $blobname
    );

    $content = $blob->getContent();

    if (file_put_contents($destination, $content) === false) {
        throw new \moodle_exception('cannotcreatetempfile');
    }

    @chmod($destination, 0600);
}
    /**
     * Delete an Azure blob.
     */
    public static function delete(string $blobname): void {

        if (!self::is_valid_blob_name($blobname)) {
            throw new \moodle_exception('Invalid Azure blob path');
        }

        self::get_client()->deleteBlob(
            self::get_container(),
            $blobname
        );
    }
}
