<?php

namespace App\Modules\Core;

// Pure helpers for agency-links / agency-join (port of _shared/agencyLinks.ts).
final class AgencyLinks
{
    public const INVITE_INVALID = ['status' => 400, 'error' => 'This invite link is no longer valid. Ask your agency for a new one.', 'code' => 'invite_invalid'];

    /** 32 random bytes as 64 hex chars. Shown once; only its hash is stored. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Tokens are exactly 64 lowercase hex chars; anything else cannot be valid. */
    public static function isTokenShape(mixed $t): bool
    {
        return is_string($t) && preg_match('/^[0-9a-f]{64}$/', $t) === 1;
    }

    /** The join link on the first APP_ORIGINS entry. Null when it is unset. */
    public static function joinUrl(string $token): ?string
    {
        $origin = Invites::origins()[0] ?? null;

        return $origin ? "$origin/join?token=$token" : null;
    }

    /**
     * joined = an active link; invited = an open, unexpired invite; revoked = only ended links; else not_invited.
     *
     * @param  iterable<object>  $accounts  bc_accounts rows
     * @param  iterable<object>  $invites  open ad_account_invites rows
     * @param  iterable<object>  $links  agency_client_links rows
     */
    public static function buildList(iterable $accounts, iterable $invites, iterable $links, ?int $now = null): array
    {
        $now ??= time();
        $open = $active = $ended = [];
        foreach ($invites as $i) {
            if (strtotime($i->expires_at) > $now) {
                $open[$i->advertiser_id] = $i;
            }
        }
        foreach ($links as $l) {
            if ($l->status === 'active') {
                $active[$l->advertiser_id] = $l;
            } else {
                $ended[$l->advertiser_id] = true;
            }
        }
        $out = [];
        foreach ($accounts as $a) {
            $row = ['advertiserId' => $a->advertiser_id, 'name' => $a->advertiser_name ?? $a->advertiser_id, 'bcId' => $a->bc_id, 'bcName' => $a->bc_name ?? null];
            if ($l = $active[$a->advertiser_id] ?? null) {
                $row += ['status' => 'joined', 'linkId' => $l->id, 'linkedAt' => $l->linked_at];
            } elseif ($i = $open[$a->advertiser_id] ?? null) {
                $row += ['status' => 'invited', 'inviteId' => $i->id, 'invitedAt' => $i->created_at, 'expiresAt' => $i->expires_at];
            } else {
                $row['status'] = isset($ended[$a->advertiser_id]) ? 'revoked' : 'not_invited';
            }
            $out[] = $row;
        }
        $n = fn (string ...$s) => count(array_filter($out, fn ($r) => in_array($r['status'], $s, true)));

        return ['accounts' => $out, 'counts' => [
            'total' => count($out), 'notInvited' => $n('not_invited', 'revoked'), 'invited' => $n('invited'), 'joined' => $n('joined'),
        ]];
    }
}
