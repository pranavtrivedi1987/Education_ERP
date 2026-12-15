<?php
declare(strict_types=1);
namespace EducationERP\Core\Logging;

final class LoggerFactory
{
    public static function create(?string $channel = null): Logger
    {
        return new Logger(storage_path('logs/application.log'));
    }
}
