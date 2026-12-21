<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\User;
use App\Modules\Wallet\Whish\WhishClient;
use App\Modules\Wallet\Whish\WhishPayments;
use Illuminate\Console\Command;

// Manual Sandbox checks for Whish's test cases. Never prints the secret.
class WhishTest extends Command
{
    protected $signature = 'whish:test {amount? : USD amount for a test payment, e.g. 1} {--balance : only check the credentials}';

    protected $description = 'Check the Whish credentials, or create a test payment for the demo client and print its link';

    public function handle(WhishClient $whish, WhishPayments $payments): int
    {
        if ($this->option('balance') || $this->argument('amount') === null) {
            $r = $whish->balance('USD');
            $this->line('Whish answered HTTP '.$r['http'].', status='.json_encode($r['status'] ?? null).', code='.json_encode($r['code'] ?? null));
            $this->line(($r['status'] ?? false) === true ? 'Credentials accepted.' : 'Credentials NOT accepted (check WHISH_* in .env).');

            return ($r['status'] ?? false) === true ? self::SUCCESS : self::FAILURE;
        }

        if (preg_match('#^https?://(localhost|127\.|\[::1\])#', config('app.url'))) {
            $this->warn('APP_URL is localhost: Whish rejects non-public callback URLs (HTTP 403). Set APP_URL to a public tunnel address first.');

            return self::FAILURE;
        }
        $amount = WhishClient::amount((float) $this->argument('amount'), 'USD');
        if (isset($amount['error'])) {
            $this->error($amount['error']);

            return self::FAILURE;
        }
        $client = Client::where('name', 'Demo Client')->firstOrFail();
        $out = $payments->checkout($client, $amount['value'], User::where('email', 'admin@wob.test')->value('id'));
        $this->info("Created test payment {$out['externalId']}");
        $this->line('Open this link, then click Simulate Success or Simulate Failure:');
        $this->line($out['collectUrl']);

        return self::SUCCESS;
    }
}
