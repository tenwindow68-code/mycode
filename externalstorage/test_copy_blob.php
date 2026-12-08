<?php

require_once(__DIR__ . '/../../../../../config.php');

require_login();

$source = 'course_70/assign_54/submission_632/6b648df6002744c786c9296f7bd26e67.blob';

$destination = 'course_80/assign_52/submission_650/6b648df6002744c786c9296f7bd26e67.blob';

try {
    $result = \assignsubmission_externalstorage\local\azure_blob_storage::copy_blob(
        $source,
        $destination
    );

    echo '<pre>';
    var_dump($result);
    echo '</pre>';

} catch (\Throwable $e) {
    echo '<pre>';
    echo $e->getMessage();
    echo '</pre>';
}