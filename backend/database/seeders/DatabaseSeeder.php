<?php

namespace Database\Seeders;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

// Local development data only: one agency, one client, one owner. The password comes from LOCAL_ADMIN_PASSWORD in .env.
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The demo seeder is for local development only');
        }
        $password = env('LOCAL_ADMIN_PASSWORD') ?: throw new RuntimeException('Set LOCAL_ADMIN_PASSWORD in .env');

        $user = User::updateOrCreate(['email' => 'admin@wob.test'], ['name' => 'Local Admin', 'password' => $password, 'email_verified_at' => now()]);
        $agency = Agency::firstOrCreate(['name' => 'Demo Agency']);
        Client::firstOrCreate(['agency_id' => $agency->id, 'name' => 'Demo Client']);
        AgencyMember::firstOrCreate(['agency_id' => $agency->id, 'user_id' => $user->id], ['role' => 'owner']);
    }
}
