<?php

namespace App\Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * php artisan supabase:import export.json
 *
 * Reads a JSON file only (never connects to Supabase). Expected shape: an object whose keys are table names, each an
 * array of row objects exactly as Supabase returns them (arrays as JSON arrays, timestamps as ISO strings):
 *
 *   {
 *     "auth_users": [{"id","email","encrypted_password","email_confirmed_at","last_sign_in_at","created_at",
 *                     "updated_at","raw_user_meta_data":{"full_name","needs_password"}}],
 *     "profiles": [...], "agencies": [...], "clients": [...], "agency_members": [...],
 *     "team_invites": [...], "client_invites": [...], "platform_admins": [{"user_id"}],
 *     "modules": [...], "module_plans": [...], "agency_modules": [...], "agency_limits": [...],
 *     "<any other table that exists here>": [...]
 *   }
 *
 * auth_users becomes users (the bcrypt hash is kept, so passwords keep working). Every other table is upserted by its
 * key (id, or the composite keys below); columns the Laravel table does not have are skipped. Known tables load in
 * foreign-key order first, other tables after them in file order. Everything runs in one transaction.
 */
class SupabaseImport extends Command
{
    protected $signature = 'supabase:import {file : Path to the JSON export}';

    protected $description = 'Import a JSON export of auth.users and the core tables (no network access)';

    private const ORDER = ['profiles', 'agencies', 'clients', 'agency_members', 'team_invites', 'client_invites',
        'platform_admins', 'modules', 'module_plans', 'agency_modules', 'agency_limits'];

    private const KEYS = ['agency_modules' => ['agency_id', 'module_id'], 'agency_limits' => ['agency_id'], 'platform_admins' => ['user_id'], 'wallets' => ['client_id'], 'conversation_contacts' => ['conversation_id'], 'ai_agent_settings' => ['client_id']];

    public function handle(): int
    {
        $file = $this->argument('file');
        $data = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        if (! is_array($data)) {
            $this->error('Not a readable JSON file with an object at the top level');

            return self::FAILURE;
        }

        DB::transaction(function () use ($data) {
            $this->line('users: '.$this->users($data['auth_users'] ?? []));
            unset($data['auth_users']);
            $tables = array_unique([...self::ORDER, ...array_keys($data)]);
            foreach ($tables as $table) {
                if (empty($data[$table])) {
                    continue;
                }
                if (! Schema::hasTable($table)) {
                    $this->warn("$table: no such table here, skipped");

                    continue;
                }
                $this->line("$table: ".$this->upsert($table, $data[$table]));
            }
        });

        return self::SUCCESS;
    }

    private function users(array $rows): int
    {
        $out = [];
        foreach ($rows as $r) {
            $meta = $r['raw_user_meta_data'] ?? [];
            $out[] = [
                'id' => $r['id'],
                'name' => (string) ($meta['full_name'] ?? ''),
                'email' => strtolower($r['email']),
                'email_verified_at' => $r['email_confirmed_at'] ?? null,
                // GoTrue bcrypt hashes verify as they are; accounts without a password (OAuth, magic link) get an unusable one.
                'password' => ($r['encrypted_password'] ?? '') !== '' ? $r['encrypted_password'] : Hash::make(Str::random(40)),
                'needs_password' => ($meta['needs_password'] ?? false) === true,
                'last_sign_in_at' => $r['last_sign_in_at'] ?? null,
                'created_at' => $r['created_at'] ?? now(),
                'updated_at' => $r['updated_at'] ?? now(),
            ];
        }

        return $this->write('users', $out, ['id']);
    }

    private function upsert(string $table, array $rows): int
    {
        $columns = array_flip(Schema::getColumnListing($table));
        $clean = array_map(function ($row) use ($columns) {
            $row = array_intersect_key($row, $columns);

            return array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $row);
        }, $rows);

        return $this->write($table, $clean, self::KEYS[$table] ?? ['id']);
    }

    /** Upsert in groups of rows that share the same columns (a row may omit a column to keep its default). */
    private function write(string $table, array $rows, array $keys): int
    {
        $groups = [];
        foreach ($rows as $row) {
            ksort($row);
            $groups[implode(',', array_keys($row))][] = $row;
        }
        foreach ($groups as $group) {
            foreach (array_chunk($group, 500) as $chunk) {
                $update = array_values(array_diff(array_keys($chunk[0]), $keys));
                $update ? DB::table($table)->upsert($chunk, $keys, $update) : DB::table($table)->insertOrIgnore($chunk); // key-only tables
            }
        }

        return count($rows);
    }
}
