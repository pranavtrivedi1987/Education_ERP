<?php

declare(strict_types=1);

use EducationERP\\Core\\Communications\\NotificationDeliveryWorker;
use EducationERP\\Infrastructure\\Database\\Connection;

require dirname(__DIR__) . '/bootstrap/app.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This worker may only be run from the command line.\\n");
    exit(1);
}

$limit=isset($argv[1])&&ctype_digit((string)$argv[1])?(int)$argv[1]:25;
try {
    $result=(new NotificationDeliveryWorker(Connection::connect()))->run($limit);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\\n");
} catch (Throwable $exception) {
    error_log('Notification delivery worker failed: '.$exception->getMessage());
    fwrite(STDERR,"Notification delivery worker failed. Check the application log.\\n");
    exit(1);
}
