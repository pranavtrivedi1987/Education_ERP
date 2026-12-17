<?php

declare(strict_types=1);

namespace EducationERP\Core\Communications;

use RuntimeException;

final class NotificationAddressCipher
{
    public static function isConfigured(): bool
    {
        return strlen((string)env('APP_KEY',''))>=32;
    }

    private static function key(): string
    {
        $secret=(string) env('APP_KEY','');
        if(strlen($secret)<32) throw new RuntimeException('APP_KEY must contain at least 32 characters before external notification delivery can be enabled.');
        return hash('sha256',$secret,true);
    }

    public static function encrypt(string $value): string
    {
        if($value==='') throw new RuntimeException('Notification recipient address is empty.');
        $nonce=random_bytes(12);$tag='';
        $cipher=openssl_encrypt($value,'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,$nonce,$tag,'education-erp-notification-address',16);
        if($cipher===false||strlen($tag)!==16) throw new RuntimeException('Unable to encrypt notification recipient address.');
        return $nonce.$tag.$cipher;
    }

    public static function decrypt(string $value): string
    {
        if(strlen($value)<29) throw new RuntimeException('Encrypted notification address is invalid.');
        $plain=openssl_decrypt(substr($value,28),'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,substr($value,0,12),substr($value,12,16),'education-erp-notification-address');
        if($plain===false) throw new RuntimeException('Unable to decrypt notification recipient address; verify APP_KEY.');
        return $plain;
    }

    public static function fingerprint(string $value): string
    {
        return hash_hmac('sha256',strtolower(trim($value)),self::key());
    }
}
