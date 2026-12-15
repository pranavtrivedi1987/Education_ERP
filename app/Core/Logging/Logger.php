<?php
declare(strict_types=1);
namespace EducationERP\Core\Logging;
use RuntimeException;
use Throwable;

final class Logger
{
    public function __construct(private readonly string $filePath)
    {
        $directory = dirname($filePath);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('The application log directory could not be created.');
        }
    }
    public function info(string $message, array $context = []): void { $this->write('INFO', $message, $context); }
    public function warning(string $message, array $context = []): void { $this->write('WARNING', $message, $context); }
    public function error(string $message, array $context = []): void { $this->write('ERROR', $message, $context); }

    private function write(string $level, string $message, array $context): void
    {
        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $context[$key] = ['type' => $value::class, 'message' => $value->getMessage(), 'file' => $value->getFile(), 'line' => $value->getLine()];
            } elseif (!is_scalar($value) && $value !== null) {
                $context[$key] = get_debug_type($value);
            }
        }
        $json = json_encode(['time' => date(DATE_ATOM), 'level' => $level, 'message' => $message, 'context' => $context], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($this->filePath, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log($message);
        }
    }
}
