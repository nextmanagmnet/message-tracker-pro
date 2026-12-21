<?php

namespace App\Modules\Core;

// Team invites: what an owner may ask for, validated before anything is written (port of _shared/team.ts).
final class TeamAccess
{
    public const PERMISSIONS = ['clients', 'funding', 'ad_accounts', 'campaigns'];

    public const EMAIL = '/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/';

    /**
     * An admin must hold at least one permission; a viewer never carries any; "owner" can never be granted.
     *
     * @return array{role: string, permissions: list<string>}
     */
    public static function parse(array $body): array
    {
        $role = $body['role'] ?? null;
        if ($role !== 'admin' && $role !== 'viewer') {
            Access::fail('Choose a role', 400);
        }
        if ($role === 'viewer') {
            return ['role' => 'viewer', 'permissions' => []];
        }
        $asked = is_array($body['permissions'] ?? null) ? array_values($body['permissions']) : [];
        foreach ($asked as $p) {
            if (! in_array($p, self::PERMISSIONS, true)) {
                Access::fail('Unknown permission', 400);
            }
        }
        $permissions = array_values(array_filter(self::PERMISSIONS, fn ($p) => in_array($p, $asked, true)));
        if (! $permissions) {
            Access::fail('Choose at least one permission', 400);
        }

        return ['role' => 'admin', 'permissions' => $permissions];
    }

    public static function email(mixed $raw, string $message = 'Enter a valid email address'): string
    {
        $email = strtolower(trim((string) ($raw ?? '')));
        if (! preg_match(self::EMAIL, $email)) {
            Access::fail($message, 400);
        }

        return $email;
    }
}
