<?php

declare(strict_types=1);

namespace EducationERP\Core\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly string $content = '',
        private readonly int $status = 200,
        private readonly array $headers = []
    ) {
    }

    public static function html(string $content, int $status = 200): self
    {
        return new self($content, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function json(array $data, int $status = 200): self
    {
        return new self(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self('', $status, ['Location' => AppUrl::path($location)]);
    }

    public static function download(string $content, string $filename, string $mimeType): self
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($filename)) ?: 'document';
        $safeMime = preg_match('/^[A-Za-z0-9.+-]+\/[A-Za-z0-9.+-]+$/', $mimeType) ? $mimeType : 'application/octet-stream';

        return new self($content, 200, [
            'Content-Type' => $safeMime,
            'Content-Length' => (string) strlen($content),
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo str_starts_with(strtolower($this->headers['Content-Type'] ?? ''), 'text/html')
            ? AppUrl::rewriteHtml($this->content)
            : $this->content;
    }
}
