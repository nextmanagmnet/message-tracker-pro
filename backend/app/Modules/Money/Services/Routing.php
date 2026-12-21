<?php

namespace App\Modules\Money\Services;

use App\Modules\Money\Models\AgencyWalletSetting;
use App\Modules\Money\Support\Rules;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Support\Facades\DB;

// Which agency funds a client's ad accounts, and which wallets an agency may touch.
class Routing
{
    /** The agency whose Business Center holds the client's ad account(s); the client's own agency breaks ties. */
    public static function fundingAgencyOf(string $clientId, string $ownAgencyId, ?string $onlyAdvertiser = null): ?string
    {
        $ids = $onlyAdvertiser !== null
            ? [$onlyAdvertiser]
            : DB::table('tiktok_accounts')->where('client_id', $clientId)->pluck('advertiser_id')->all();
        if (! $ids) {
            return null;
        }

        return Rules::pickFundingAgency(DB::table('bc_accounts')->whereIn('advertiser_id', $ids)->pluck('agency_id')->all(), $ownAgencyId);
    }

    public static function settingsOf(?string $agencyId): ?AgencyWalletSetting
    {
        return $agencyId ? AgencyWalletSetting::find($agencyId) : null;
    }

    /**
     * Agency staff may only touch wallets of clients they serve: their own, or clients this agency funds. An agency that
     * merely shares a client's ad account cannot add credit that another agency would later pay out in real money.
     */
    public static function agencyServes(string $agencyId, string $clientId, string $clientAgencyId): bool
    {
        return $clientAgencyId === $agencyId || self::fundingAgencyOf($clientId, $clientAgencyId) === $agencyId;
    }

    /** The wallet behind a reference code, only when this agency serves its client. */
    public static function walletByCode(string $agencyId, string $code): ?array
    {
        $w = Wallet::where('reference_code', $code)->first();
        $client = $w ? DB::table('clients')->where('id', $w->client_id)->first() : null;
        if (! $client || ! self::agencyServes($agencyId, $w->client_id, $client->agency_id)) {
            return null;
        }

        return ['client_id' => $w->client_id, 'currency' => $w->currency, 'balance' => $w->balance, 'clientName' => $client->name];
    }
}
