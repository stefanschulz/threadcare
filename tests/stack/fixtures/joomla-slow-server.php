<?php

// Test fixture of ThreadCare for slow-test.sh, in the web root of a Joomla test site as tc-test/slow.php: the update
// server of the dummy tcpatch, which takes as many seconds as the file "seconds" beside it says.
sleep((int) @file_get_contents(__DIR__ . '/seconds'));
header('Content-Type: text/xml');
readfile(__DIR__ . '/tcpatch.xml');
