<?php

declare(strict_types=1);

namespace EducationERP\Core\Logging;

use Monolog\Handler\StreamHandler;
use Monolog\Logger as MonologLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class LoggerFactory
{
    public static function create(?string $channel = null): LoggerInterface
    {
        $channel ??= (string) config('app.name', 'EducationERP');
        $logDirectory = storage_path('logs');

        if (!is_dir($logDirectory) && !mkdir($logDirectory, 0770, true) && !is_dir($logDirectory)) {
            throw new RuntimeException('The application log directory could not be created.');
        }

        $logger = new MonologLogger($channel);
        $logger->pushHandler(new StreamHandler(
            $logDirectory . DIRECTORY_SEPARATOR . 'application.log',
            MonologLogger::toMonologLevel((string) env('LOG_LEVEL', 'info'))
        ));

        return $logger;
    }
}
