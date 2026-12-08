<?php

namespace assignsubmission_externalstorage\local;

defined('MOODLE_INTERNAL') || die();

class azure_blob_storage {

    /**
     * Return Azure Blob client.
     *
     * @return BlobRestProxy
     */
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
        throw new \moodle_exception(
            'Azure configuration is incomplete'
        );
    }

    $accounturl = rtrim($accounturl, '/');
    $sas = ltrim($sas, '?');

    $host = parse_url($accounturl, PHP_URL_HOST);

    if (!$host ||
        !preg_match('/^([a-z0-9]+)\.blob\.core\.windows\.net$/i', $host, $matches)) {
        throw new \moodle_exception(
            'Invalid Azure Blob endpoint'
        );
    }

    $accountname = $matches[1];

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

    // Ignore only the known PHP 8.4 SDK deprecation.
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
    $client =
        \MicrosoftAzure\Storage\Blob\BlobRestProxy::createBlobService(
            $connectionString
        );
} finally {
    restore_error_handler();
}

return $client;
}
    /**
     * Get configured container.
     *
     * @return string
     */
    
private static function get_container(?string $container = null): string {
    if ($container === null) {
        $container = get_config(
            'assignsubmission_externalstorage',
            'azure_container'
        );
    }

    if (empty($container) ||
        !preg_match('/^[a-z0-9-]+$/', $container)) {
        throw new \moodle_exception(
            'Invalid Azure Blob container'
        );
    }

    return $container;
}


    /**
     * Upload a file to Azure.
     *
     * @param string $localpath Temporary uploaded file path.
     * @param string $blobname Azure blob name.
     * @return void
     */
    public static function upload(
    string $localpath,
    string $blobname,
    ?string $containername = null
): void {

        if (!is_readable($localpath)) {
            throw new \moodle_exception('Uploaded file is not readable.');
        }

        $client = self::get_client();
        $container = self::get_container($containername);

        $stream = fopen($localpath, 'rb');

        if ($stream === false) {
            throw new \moodle_exception('Unable to open uploaded file.');
        }

        try {
            $client->createBlockBlob(
                $container,
                $blobname,
                $stream
            );
        } finally {
            //fclose($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Download a blob.
     *
     * @param string $blobname Azure blob name.
     * @return resource
     */
public static function download(
    string $blobname,
    ?string $containername = null
) {

    $client = self::get_client();

    $container = self::get_container($containername);

    try {

        $result = $client->getBlob(
            $container,
            $blobname
        );

        $stream = $result->getContentStream();

        if (!is_resource($stream)) {
            throw new \moodle_exception(
                'Unable to retrieve Azure blob stream'
            );
        }

        return $stream;

    } catch (\Throwable $e) {

        error_log(
            'Azure Blob Download Error: ' . $e->getMessage()
        );

        throw new \moodle_exception(
            'Unable to download file from Azure Storage'
        );
    }
}
    /**
     * Delete a blob.
     *
     * @param string $blobname Azure blob name.
     * @return void
     */
    public static function delete(string $blobname): void {
        $client = self::get_client();

        $client->deleteBlob(
            self::get_container(),
            $blobname
        );
    }
    
/**
 * Copy an Azure Blob to another path.
 *
 * @param string $sourceblob Original blob name.
 * @param string $destinationblob Destination blob name.
 * @param string|null $destinationcontainer Destination container.
 * @return void
 */
public static function copy_blob(
    string $sourceblob,
    string $destinationblob,
    ?string $destinationcontainer = null
): void {

    global $CFG;

    $client = self::get_client();

    $sourcecontainer = self::get_container();
    $targetcontainer = self::get_container($destinationcontainer);

    $tempfile = $CFG->tempdir . '/azurecopy_' .
        bin2hex(random_bytes(16));

    try {
        // Retrieve original Azure file.
        $result = $client->getBlob(
            $sourcecontainer,
            $sourceblob
        );

        $stream = $result->getContentStream();

        if (!is_resource($stream)) {
            throw new \moodle_exception(
                'Unable to retrieve source Azure blob'
            );
        }

        // Save source to temporary file.
        $output = fopen($tempfile, 'wb');

        if ($output === false) {
            throw new \moodle_exception(
                'Unable to create temporary file'
            );
        }

        try {
            if (stream_copy_to_stream($stream, $output) === false) {
                throw new \moodle_exception(
                    'Unable to copy Azure blob stream'
                );
            }
        } finally {
            fclose($stream);
            fclose($output);
        }

        // Upload as a new independent Azure blob.
       // Upload as a new independent Azure blob.
            error_log('AZURE RESTORE: Upload started: ' . $destinationblob);

            self::upload(
                $tempfile,
                $destinationblob,
                $targetcontainer
            );

            if (!file_exists($tempfile) || filesize($tempfile) <= 0) {
                throw new \moodle_exception('Azure temporary copy file is empty');
            }

            error_log(
                'AZURE RESTORE: Upload completed: ' . $destinationblob .
                ' | Size: ' . filesize($tempfile)
            );

    } catch (\Throwable $e) {

        debugging(
            'Azure Blob copy failed: ' . $e->getMessage(),
            DEBUG_DEVELOPER
        );

        throw new \moodle_exception(
            'Unable to copy assignment file in Azure'
        );

    } finally {

        if (file_exists($tempfile)) {
            @unlink($tempfile);
        }
    }
}

}
