<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('threadcare_secret');
delete_option('threadcare_searched');
delete_option('threadcare_allows');
delete_option('threadcare_welcome');
delete_metadata('user', 0, 'threadcare_seen', '', true);

$threadcare = wp_upload_dir(null, false)['basedir'] . '/threadcare';
if (is_file("$threadcare/nonces")) {
    unlink("$threadcare/nonces");
}
foreach (glob("$threadcare/jobs/*") ?: [] as $file) {
    unlink($file);
}
if (is_dir("$threadcare/jobs")) {
    @rmdir("$threadcare/jobs");
}
if (is_dir($threadcare)) {
    @rmdir($threadcare);
}
