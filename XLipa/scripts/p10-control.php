<?php

/** Source entrypoint only: invocation requires separately authorized disposable runtime work. */
require __DIR__.'/../backend/vendor/autoload.php';

use App\Staging\StagingIdentity;
use App\Staging\StagingP10Custodian;

try {
    StagingIdentity::check(PHP_SAPI === 'cli' && count($argv) >= 3);
    $context = StagingIdentity::load($argv[1]);
    $result = StagingP10Custodian::handle($context, $argv[2], array_slice($argv, 3));
    echo StagingIdentity::encode($result).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Fictional P10 command denied or unresolved. Inspect preserved command evidence; do not replay automatically.\n");
    exit(1);
}
