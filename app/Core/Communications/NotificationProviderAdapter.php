<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Communications;

use RuntimeException;

final class NotificationProviderAdapter
{
    public static function configuration(string $channel): ?array
    {
        if (!in_array($channel, ['email', 'sms', 'whatsapp'], true)) {
            return null;
        }
        $prefix = 'NOTIFY_' . strtoupper($channel) . '_';
        $endpoint = trim((string) env($prefix . 'ENDPOINT', ''));
        $provider = strtolower(trim((string) env($prefix . 'PROVIDER', '')));
        $token = (string) env($prefix . 'TOKEN', '');

        if ($provider === '') {
            $provider = $endpoint !== '' && $token !== '' ? 'generic' : '';
        }
        if ($provider === 'generic') {
            if (!self::httpsUrl($endpoint) || $token === '' || str_contains($token, "\r") || str_contains($token, "\n")) {
                return null;
            }
            return ['provider' => 'generic', 'endpoint' => $endpoint, 'token' => $token];
        }
        if ($provider === 'resend' && $channel === 'email') {
            $from = trim((string) env('NOTIFY_FROM_EMAIL', ''));
            if ($token === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) return null;
            $url = $endpoint !== '' ? $endpoint : 'https://api.resend.com/emails';
            return self::httpsUrl($url) ? ['provider' => 'resend', 'endpoint' => $url, 'token' => $token, 'from' => $from] : null;
        }
        if ($provider === 'sendgrid' && $channel === 'email') {
            $from = trim((string) env('NOTIFY_FROM_EMAIL', ''));
            if ($token === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) return null;
            $url = $endpoint !== '' ? $endpoint : 'https://api.sendgrid.com/v3/mail/send';
            return self::httpsUrl($url) ? ['provider' => 'sendgrid', 'endpoint' => $url, 'token' => $token, 'from' => $from] : null;
        }
        if ($provider === 'twilio' && $channel === 'sms') {
            $sid = trim((string) env('NOTIFY_SMS_ACCOUNT_SID', ''));
            $secret = (string) env('NOTIFY_SMS_AUTH_TOKEN', '');
            $from = trim((string) env('NOTIFY_SMS_FROM', ''));
            if (!preg_match('/^AC[0-9a-fA-F]{32}$/', $sid) || $secret === '' || !self::phone($from)) return null;
            $url = $endpoint !== '' ? $endpoint : 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';
            return self::httpsUrl($url) ? ['provider' => 'twilio', 'endpoint' => $url, 'account_sid' => $sid, 'auth_token' => $secret, 'from' => $from] : null;
        }
        if ($provider === 'meta' && $channel === 'whatsapp') {
            $phoneId = trim((string) env('NOTIFY_WHATSAPP_PHONE_NUMBER_ID', ''));
            $version = trim((string) env('NOTIFY_WHATSAPP_API_VERSION', 'v22.0'));
            if ($token === '' || !preg_match('/^[0-9]{5,30}$/', $phoneId) || !preg_match('/^v[0-9]+\.[0-9]+$/', $version)) return null;
            $url = $endpoint !== '' ? $endpoint : 'https://graph.facebook.com/' . $version . '/' . rawurlencode($phoneId) . '/messages';
            return self::httpsUrl($url) ? ['provider' => 'meta', 'endpoint' => $url, 'token' => $token, 'phone_number_id' => $phoneId] : null;
        }
        return null;
    }

    public static function buildRequest(string $channel, string $provider, array $message, array $config): array
    {
        $to = trim((string) ($message['to'] ?? ''));
        $text = (string) ($message['text'] ?? '');
        $subject = (string) ($message['subject'] ?? '');
        if ($to === '' || $text === '') throw new RuntimeException('Notification recipient and message body are required.');

        if ($provider === 'generic') {
            $payload = ['to' => $to, 'subject' => $subject, 'text' => $text, 'channel' => $channel];
            if (($config['from'] ?? '') !== '') $payload['from'] = $config['from'];
            return self::jsonRequest((string) $config['endpoint'], ['Authorization: Bearer ' . $config['token']], $payload);
        }
        if ($provider === 'resend' && $channel === 'email') {
            return self::jsonRequest((string) $config['endpoint'], ['Authorization: Bearer ' . $config['token']], [
                'from' => (string) $config['from'], 'to' => [$to], 'subject' => $subject,
                'text' => $text,
            ]);
        }
        if ($provider === 'sendgrid' && $channel === 'email') {
            return self::jsonRequest((string) $config['endpoint'], ['Authorization: Bearer ' . $config['token']], [
                'personalizations' => [['to' => [['email' => $to]]]],
                'from' => ['email' => (string) $config['from']],
                'subject' => $subject,
                'content' => [['type' => 'text/plain', 'value' => $text]],
            ]);
        }
        if ($provider === 'twilio' && $channel === 'sms') {
            if (!self::phone($to)) throw new RuntimeException('Twilio SMS recipient must be an international phone number.');
            $body = http_build_query(['To' => $to, 'From' => (string) $config['from'], 'Body' => $text], '', '&', PHP_QUERY_RFC3986);
            return [
                'url' => (string) $config['endpoint'], 'method' => 'POST',
                'headers' => ['Authorization: Basic ' . base64_encode((string) $config['account_sid'] . ':' . (string) $config['auth_token']), 'Content-Type: application/x-www-form-urlencoded'],
                'body' => $body,
            ];
        }
        if ($provider === 'meta' && $channel === 'whatsapp') {
            if (!self::phone($to)) throw new RuntimeException('WhatsApp recipient must be an international phone number.');
            return self::jsonRequest((string) $config['endpoint'], ['Authorization: Bearer ' . $config['token']], [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
                'to' => $to, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => $text],
            ]);
        }
        throw new RuntimeException('The configured notification provider does not support this channel.');
    }

    public static function send(string $channel, array $config, array $message): array
    {
        $request = self::buildRequest($channel, (string) $config['provider'], $message, $config);
        $headers = array_merge(['Accept: application/json'], $request['headers']);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST', 'timeout' => 20, 'ignore_errors' => true,
                'follow_location' => 0, 'max_redirects' => 0,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $request['body'],
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $response = @file_get_contents((string) $request['url'], false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) $status = (int) $match[1];
        }
        $decoded = [];
        if (is_string($response)) {
            $parsed = json_decode($response, true);
            if (is_array($parsed)) $decoded = $parsed;
        }
        $providerId = (string) ($decoded['id'] ?? $decoded['sid'] ?? $decoded['message_id'] ?? ($decoded['messages'][0]['id'] ?? ''));
        return [$status, $decoded, $providerId];
    }

    private static function jsonRequest(string $url, array $headers, array $payload): array
    {
        return [
            'url' => $url, 'method' => 'POST',
            'headers' => array_merge($headers, ['Content-Type: application/json']),
            'body' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    private static function httpsUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && parse_url($url, PHP_URL_USER) === null
            && parse_url($url, PHP_URL_PASS) === null;
    }

    private static function phone(string $value): bool
    {
        return preg_match('/^\+[1-9][0-9]{7,14}$/', $value) === 1;
    }
}
