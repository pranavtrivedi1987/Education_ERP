<?php

declare(strict_types=1);

namespace EducationERP\Core\Auth;

final readonly class AuthenticatedUser
{
    public function __construct(
        public int $userId,
        public int $tenantId,
        public string $username,
        public ?string $email,
        public string $displayName
    ) {
    }
}
