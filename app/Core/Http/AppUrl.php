<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Http;

final class AppUrl
{
    public static function basePath(): string
    {
        $path = parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_PATH);
        if (!is_string($path) || $path === '' || $path === '/') {
            return '';
        }

        return '/' . trim($path, '/');
    }

    public static function path(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            return $path;
        }

        $base = self::basePath();
        if ($base === '' || $path === $base || str_starts_with($path, $base . '/')) {
            return $path;
        }

        return $base . $path;
    }

    public static function stripBasePath(string $path): string
    {
        $base = self::basePath();
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }

        return $path === '' ? '/' : $path;
    }

    public static function rewriteHtml(string $html): string
    {
        $base = self::basePath();
        if ($base === '') {
            return $html;
        }

        return preg_replace_callback(
            '/(\\b(?:href|action|src|poster)\\s*=\\s*)(["\\\'])\\/(?!\\/)/i',
            static fn (array $match): string => $match[1] . $match[2] . $base . '/',
            $html
        ) ?? $html;
    }
}
