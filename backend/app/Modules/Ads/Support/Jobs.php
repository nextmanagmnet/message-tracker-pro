<?php

namespace App\Modules\Ads\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// integration_jobs audit log (logJob in the edge functions).
class Jobs
{
    public static function log(string $name, string $status, ?string $clientId = null, array $details = [], ?string $error = null): void
    {
        DB::table('integration_jobs')->insert([
            'id' => (string) Str::uuid(), 'job_name' => $name, 'client_id' => $clientId, 'status' => $status,
            'details' => json_encode($details ?: new \stdClass), 'error_message' => $error, 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
