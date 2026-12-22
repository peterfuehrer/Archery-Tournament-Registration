<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

set_error_handler(function ($sev, $msg, $file, $line) {
    echo "ERR [$sev]: $msg in $file:$line\n";
    return true;
});

register_shutdown_function(function () {
    $e = error_get_last();
    if ($e) {
        echo "SHUTDOWN: {$e['message']} in {$e['file']}:{$e['line']}\n";
    }
});

require __DIR__ . '/admin.php';