<?php

namespace App\Modules\Ads\Http;

use App\Models\AgencyMember;
use App\Models\Client;
use App\Modules\Ads\Models\TiktokAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

// Reads the browser did directly under RLS (members of the client) + the public ad-click bridge + signed media files.
// Provider tokens are never selected.
class AdsReadController
{
    private function client(Request $request, string $id): Client
    {
        $client = Client::findOrFail($id);
        abort_unless($request->user()->canAccessClient($client), 403, 'Access denied');

        return $client;
    }

    public function accounts(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client);

        return response()->json([
            'tiktok' => DB::table('tiktok_accounts')->where('client_id', $c->id)->get(['id', 'client_id', 'advertiser_id', 'advertiser_name', 'token_expires_at', 'connected_at', 'updated_at']),
            'pixel' => DB::table('tiktok_pixels')->where('client_id', $c->id)->first(['id', 'pixel_code', 'pixel_name']),
            'meta' => DB::table('meta_accounts')->where('client_id', $c->id)->first(['id', 'ad_account_id', 'ad_account_name', 'dataset_id', 'dataset_name', 'token_expires_at']),
        ]);
    }

    /** Same rule as meta-connect writes: any member of the business except read-only viewers. */
    private function writableClient(Request $request, string $id): Client
    {
        $c = $this->client($request, $id);
        $role = AgencyMember::where('user_id', $request->user()->id)->where('agency_id', $c->agency_id)->value('role');
        abort_if($role === 'viewer', 403, "You don't have permission to do this");

        return $c;
    }

    public function savePixel(Request $request, string $client): JsonResponse
    {
        $c = $this->writableClient($request, $client);
        $code = $request->validate(['pixel_code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/']])['pixel_code'];
        DB::table('tiktok_pixels')->updateOrInsert(['client_id' => $c->id], ['pixel_code' => $code, 'updated_at' => now()]);

        return response()->json(['pixel' => DB::table('tiktok_pixels')->where('client_id', $c->id)->first(['id', 'pixel_code', 'pixel_name'])]);
    }

    /** Removes the login only; campaign history and the saved pixel stay. Agency-managed accounts are left via agency-join. */
    public function deleteAccount(Request $request, string $client, string $account): JsonResponse
    {
        $c = $this->writableClient($request, $client);
        $a = TiktokAccount::where('client_id', $c->id)->findOrFail($account);
        abort_if($a->managed_by_agency_id, 409, 'This account is managed by an agency');
        $a->delete();

        return response()->json(['deleted' => true]);
    }

    /** Agencies that manage this business's ad accounts (the user can stop them running ads). */
    public function managedLinks(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client);

        return response()->json(['links' => Schema::hasTable('agency_client_links')
            ? DB::table('agency_client_links')->where('client_id', $c->id)->where('status', 'active')->get(['id', 'agency_name', 'advertiser_id', 'can_run_ads'])
            : []]);
    }

    /** Linking agency staff: does the account's owner let them run ads? */
    public function linkAccess(Request $request, string $agency, string $client): JsonResponse
    {
        abort_unless($request->user()->inAgency($agency), 403, 'Access denied');
        $link = Schema::hasTable('agency_client_links')
            ? DB::table('agency_client_links')->where('agency_id', $agency)->where('client_id', $client)->where('status', 'active')->first(['can_run_ads'])
            : null;
        abort_unless($link, 404);

        return response()->json(['can_run_ads' => (bool) $link->can_run_ads]);
    }

    /** Per-business lead statuses (date range) and total campaign spend, for the agency overview. Staff only. */
    public function overview(Request $request, string $agency): JsonResponse
    {
        abort_unless($request->user()->inAgency($agency), 403, 'Access denied');
        $ids = Client::where('agency_id', $agency)->pluck('id');
        $leads = DB::table('leads')->whereIn('client_id', $ids)
            ->when(is_string($request->query('from')), fn ($q) => $q->where('created_at', '>=', $request->query('from')))
            ->when(is_string($request->query('to')), fn ($q) => $q->where('created_at', '<=', $request->query('to')))
            ->limit(5000)->get(['status', 'client_id']);

        return response()->json(['leads' => $leads,
            'spend' => DB::table('tiktok_campaigns')->whereIn('client_id', $ids)->groupBy('client_id')->selectRaw('client_id, sum(spend) as spend')->pluck('spend', 'client_id')]);
    }

    /** Recent background jobs of this agency (sync, token refresh, ...). Staff only. */
    public function jobs(Request $request, string $agency): JsonResponse
    {
        abort_unless($request->user()->inAgency($agency), 403, 'Access denied');
        $ids = Client::where('agency_id', $agency)->pluck('id');

        return response()->json(['jobs' => DB::table('integration_jobs')->where(fn ($q) => $q->where('agency_id', $agency)->orWhereIn('client_id', $ids))
            ->orderByDesc('started_at')->limit(8)->get(['id', 'job_name', 'status', 'error_message', 'started_at'])]);
    }

    public function conversionsSent(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client);

        return response()->json(['count' => DB::table('conversion_events')->where('client_id', $c->id)->where('status', 'sent')
            ->when(is_string($request->query('from')), fn ($q) => $q->where('sent_at', '>=', $request->query('from')))
            ->when(is_string($request->query('to')), fn ($q) => $q->where('sent_at', '<=', $request->query('to')))->count()]);
    }

    public function campaigns(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client);

        return response()->json([
            'tiktok' => DB::table('tiktok_campaigns')->where('client_id', $c->id)->orderByDesc('spend')->limit(500)->get(),
            'meta' => DB::table('meta_campaigns')->where('client_id', $c->id)->orderByDesc('spend')->limit(500)->get(),
        ]);
    }

    public function conversionEvents(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client);

        return response()->json(['events' => DB::table('conversion_events')->where('client_id', $c->id)->orderByDesc('created_at')->limit(200)->get()]);
    }

    /** record_ad_click: called anonymously by the /go bridge (public ad traffic), so it only inserts, with sizes capped. */
    public function recordClick(Request $request): JsonResponse
    {
        $id = DB::table('ad_clicks')->insertGetId([
            'ttclid' => mb_substr((string) $request->input('ttclid'), 0, 500) ?: null, 'campaign_id' => mb_substr((string) $request->input('campaignId'), 0, 64) ?: null,
            'to_number' => mb_substr((string) $request->input('to'), 0, 20) ?: null, 'created_at' => now(),
        ]);

        return response()->json(['id' => $id]);
    }

    /** Signed, short-lived link TikTok fetches an uploaded ad video/picture from. */
    public function catalogFile(Request $request)
    {
        $p = (string) $request->query('p');
        abort_unless(str_starts_with($p, 'catalog/') && ! str_contains($p, '..'), 404);

        return Storage::disk(config('wob.media_disk'))->response($p);
    }

    public function mediaFile(Request $request)
    {
        $p = (string) $request->query('p');
        abort_if($p === '' || str_contains($p, '..'), 404);

        return Storage::disk(config('wob.media_disk'))->response("ad-media/{$p}");
    }
}
