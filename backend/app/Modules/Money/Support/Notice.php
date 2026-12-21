<?php

namespace App\Modules\Money\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// In-app notice for agency staff (Supabase `notifications`). That table belongs to another module; until it exists
// in the Supabase shape (agency_id, client_id, type, title, body, data) this is a no-op rather than an error.
class Notice
{
    public static function send(string $agencyId, ?string $clientId, string $type, string $title, ?string $body, array $data): void
    {
        if (! Schema::hasColumns('notifications', ['agency_id', 'client_id', 'type', 'title', 'body', 'data'])) {
            return;
        }
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'agency_id' => $agencyId, 'client_id' => $clientId, 'type' => $type,
            'title' => $title, 'body' => $body, 'data' => json_encode($data), 'created_at' => now()->toIso8601String(),
        ]);
    }
}
