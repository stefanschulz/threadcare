<?php

// Test fixture of ThreadCare, a must-use plugin for slow-test.sh: lets the download of a package, or the search for
// plugin updates, take as many seconds as the options say, or lets the request end during that search. Nothing happens
// while they are not set.
add_filter('upgrader_pre_download', static function ($reply) {
    sleep((int) get_option('tc_slow_download', 0));

    return $reply;
});
add_filter('pre_http_request', static function ($reply, $args, $url) {
    $search = strpos((string) $url, '/plugins/update-check/') !== false;
    if ($search && get_option('tc_die_search')) {
        exit;
    }
    $seconds = $search ? (int) get_option('tc_slow_search', 0) : 0;
    if ($seconds === 0) {
        return $reply;
    }
    sleep($seconds);

    // an answer of its own, so that the test does not need the internet
    return ['headers' => [], 'body' => '{"plugins":[],"translations":[],"no_update":[]}', 'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [], 'filename' => null];
}, 10, 3);
