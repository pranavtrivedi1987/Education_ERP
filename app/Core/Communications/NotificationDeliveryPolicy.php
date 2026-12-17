<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Communications;

final class NotificationDeliveryPolicy
{
    public static function attemptsExhausted(int $attemptCount,int $maxAttempts): bool
    {
        if($attemptCount<0||$maxAttempts<1) return true;
        return $attemptCount >= $maxAttempts;
    }
}
