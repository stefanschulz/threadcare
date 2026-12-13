<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('threadcare_secret');
delete_option('threadcare_searched');

$threadcare = wp_upload_dir(null, false)['basedir'] . '/threadcare';
if (is_file("$threadcare/nonces")) {
    unlink("$threadcare/nonces");
}
if (is_dir($threadcare)) {
    @rmdir($threadcare);
}
