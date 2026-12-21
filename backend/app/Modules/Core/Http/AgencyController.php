<?php

namespace App\Modules\Core\Http;

use App\Models\AgencyMember;
use App\Models\Client;
use App\Modules\Core\Access;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Reads and small writes the app did straight against Supabase tables / RPCs, now with explicit authorization.
class AgencyController
{
    /** get_agency_members: staff only; client logins are listed on the Clients page instead. */
    public function members(Request $request, string $agency)
    {
        Access::agency($agency);
        if (! $request->user()->inAgency($agency)) {
            Access::fail('Access denied', 403);
        }

        return DB::table('agency_members as am')->leftJoin('profiles as p', 'p.id', '=', 'am.user_id')
            ->where('am.agency_id', $agency)->where('am.role', '<>', 'client')->orderBy('am.created_at')
            ->get(['am.id as member_id', 'am.user_id', 'am.role', 'p.email', 'p.full_name', 'am.created_at', 'am.permissions'])
            ->map(fn ($m) => tap($m, fn ($m) => $m->permissions = $m->permissions === null ? null : json_decode($m->permissions, true)));
    }

    /** agency_client_metrics: what the agency sees about a linked user: numbers only, last 7 days. */
    public function linkedAccounts(Request $request, string $agency)
    {
        Access::agency($agency);
        if (! $request->user()->inAgency($agency)) {
            Access::fail('Access denied', 403);
        }
        if (! Schema::hasTable('tiktok_campaigns') || ! Schema::hasTable('leads')) {
            return [];
        }

        return DB::select(<<<'SQL'
SELECT l.id AS link_id, l.client_id, l.advertiser_id, l.advertiser_name, l.linked_at,
       COALESCE(c.spend, 0) AS spend, COALESCE(c.clicks, 0)::bigint AS clicks, COALESCE(c.impressions, 0)::bigint AS impressions,
       COALESCE(f.chats, 0) AS chats, COALESCE(f.real_chats, 0) AS real_chats, COALESCE(f.qualified, 0) AS qualified,
       COALESCE(f.orders, 0) AS orders, COALESCE(f.revenue, 0) AS revenue, f.currency, c.last_synced
FROM agency_client_links l
LEFT JOIN LATERAL (
  SELECT sum(t.spend) AS spend, sum(t.clicks) AS clicks, sum(t.impressions) AS impressions, max(t.updated_at) AS last_synced
  FROM tiktok_campaigns t WHERE t.client_id = l.client_id
) c ON true
LEFT JOIN LATERAL (
  SELECT count(*) AS chats,
         count(*) FILTER (WHERE x.stage IN ('real', 'qualified', 'client')) AS real_chats,
         count(*) FILTER (WHERE x.stage IN ('qualified', 'client')) AS qualified,
         count(*) FILTER (WHERE x.stage = 'client' AND x.order_status IS DISTINCT FROM 'returned') AS orders,
         COALESCE(sum(x.order_value) FILTER (WHERE x.stage = 'client' AND x.order_status IS DISTINCT FROM 'returned'), 0) AS revenue,
         mode() WITHIN GROUP (ORDER BY x.order_currency) FILTER (WHERE x.stage = 'client') AS currency
  FROM leads x WHERE x.client_id = l.client_id AND x.created_at >= now() - interval '7 days'
) f ON true
WHERE l.agency_id = ? AND l.status = 'active'
ORDER BY COALESCE(c.spend, 0) DESC
SQL, [$agency]);
    }

    /** agency_client_campaigns: campaign names and numbers of one linked client. */
    public function linkedCampaigns(Request $request, string $agency, string $client)
    {
        Access::agency($agency);
        if (! $request->user()->inAgency($agency)) {
            Access::fail('Access denied', 403);
        }
        if (! Str::isUuid($client) || ! Schema::hasTable('tiktok_campaigns') || ! Schema::hasTable('leads')) {
            return [];
        }

        return DB::select(<<<'SQL'
SELECT t.campaign_id, t.campaign_name, COALESCE(t.spend, 0) AS spend, COALESCE(t.clicks, 0)::bigint AS clicks, COALESCE(t.impressions, 0)::bigint AS impressions,
       COALESCE(f.chats, 0) AS chats, COALESCE(f.real_chats, 0) AS real_chats, COALESCE(f.qualified, 0) AS qualified,
       COALESCE(f.orders, 0) AS orders, COALESCE(f.revenue, 0) AS revenue
FROM tiktok_campaigns t
LEFT JOIN LATERAL (
  SELECT count(*) AS chats,
         count(*) FILTER (WHERE x.stage IN ('real', 'qualified', 'client')) AS real_chats,
         count(*) FILTER (WHERE x.stage IN ('qualified', 'client')) AS qualified,
         count(*) FILTER (WHERE x.stage = 'client' AND x.order_status IS DISTINCT FROM 'returned') AS orders,
         COALESCE(sum(x.order_value) FILTER (WHERE x.stage = 'client' AND x.order_status IS DISTINCT FROM 'returned'), 0) AS revenue
  FROM leads x WHERE x.client_id = t.client_id AND x.campaign_id = t.campaign_id AND x.created_at >= now() - interval '7 days'
) f ON true
WHERE t.client_id = ?
  AND EXISTS (SELECT 1 FROM agency_client_links l WHERE l.agency_id = ? AND l.client_id = ? AND l.status = 'active')
ORDER BY COALESCE(t.spend, 0) DESC
SQL, [$client, $agency, $client]);
    }

    /** The agency's clients: staff see all, the funding/campaign screens use this; client logins use /me. */
    public function clients(Request $request, string $agency)
    {
        Access::agency($agency);
        if (! $request->user()->inAgency($agency)) {
            Access::fail('Access denied', 403);
        }

        return Client::where('agency_id', $agency)->orderByDesc('created_at')->get();
    }

    public function createClient(Request $request, string $agency)
    {
        Access::agency($agency);
        Access::agencyPermission($request->user(), $agency, 'clients');
        $data = $request->validate(['name' => 'required|string|max:200']);
        try {
            return response()->json(Client::create(['agency_id' => $agency, 'name' => trim($data['name'])])->refresh(), 201);
        } catch (QueryException $e) {
            return $this->limitOr($e);
        }
    }

    public function updateClient(Request $request, string $client)
    {
        $c = Access::client($request->user(), $client);
        // Client logins never rename their client or move it (guard_client_user_update); staff need "clients".
        Access::agencyPermission($request->user(), $c->agency_id, 'clients');
        $c->update($request->validate(['name' => 'required|string|max:200']));

        return $c;
    }

    public function deleteClient(Request $request, string $client)
    {
        $c = Access::client($request->user(), $client);
        Access::agencyPermission($request->user(), $c->agency_id, 'clients');
        $c->delete();

        return response()->noContent();
    }

    /** set_link_run_ads: the user (not the agency) decides whether the managing agency may run campaigns. */
    public function setRunAds(Request $request, string $client)
    {
        $c = Access::client($request->user(), $client);
        $allow = $request->validate(['allow' => 'required|boolean'])['allow'];
        DB::table('agency_client_links')->where('client_id', $c->id)->where('status', 'active')->update(['can_run_ads' => $allow]);

        return response()->json(['success' => true]);
    }

    /** Pending team invites (owner only, like the RLS policy). */
    public function teamInvites(Request $request, string $agency)
    {
        Access::agency($agency);
        Access::owner($request->user(), $agency, 'Only the agency owner can manage the team');

        return DB::table('team_invites')->where('agency_id', $agency)->whereNull('accepted_at')->orderByDesc('created_at')
            ->get(['id', 'email', 'role', 'permissions', 'created_at'])
            ->map(fn ($i) => tap($i, fn ($i) => $i->permissions = json_decode($i->permissions, true)));
    }

    /** A client's pending invites and its logins (agency owners, or admins holding "clients"). */
    public function clientInvites(Request $request, string $client)
    {
        $c = Access::client($request->user(), $client);
        Access::agencyPermission($request->user(), $c->agency_id, 'clients');

        return [
            'invites' => DB::table('client_invites')->where('client_id', $c->id)->whereNull('accepted_at')->orderByDesc('created_at')->get(['id', 'email', 'created_at', 'accepted_at']),
            'users' => DB::table('agency_members as am')->leftJoin('profiles as p', 'p.id', '=', 'am.user_id')
                ->where('am.client_id', $c->id)->where('am.role', 'client')->get(['am.user_id', 'p.email']),
        ];
    }

    /** Remove a team member or a client login. Owners only; the owner row itself stays. */
    public function removeMember(Request $request, string $agency, string $member)
    {
        Access::agency($agency);
        Access::owner($request->user(), $agency, 'Only the agency owner can manage the team');
        $m = Str::isUuid($member) ? AgencyMember::where('agency_id', $agency)->find($member) : null;
        if (! $m) {
            Access::fail('Not found', 404);
        }
        if ($m->role === 'owner') {
            Access::fail("The owner can't be removed", 409);
        }
        $m->delete();

        return response()->noContent();
    }

    /** Owners and admins rename their agency. */
    public function updateAgency(Request $request, string $agency)
    {
        $a = Access::agency($agency);
        $u = $request->user();
        if (! $u->hasAgencyRole($agency, 'owner') && ! $u->hasAgencyRole($agency, 'admin')) {
            Access::fail('Access denied', 403);
        }
        $a->update($request->validate(['name' => 'required|string|max:200']));

        return $a;
    }

    /** Which setup steps a client has finished (onboarding). Tables owned by other modules are read only if they exist. */
    public function setupStatus(Request $request, string $client)
    {
        $c = Access::client($request->user(), $client);
        $has = fn (string $table, array $where = []) => Schema::hasTable($table) && DB::table($table)->where('client_id', $c->id)->where($where)->exists();

        return [
            'whatsapp' => $has('whatsapp_numbers', ['status' => 'connected']),
            'tiktok' => $has('tiktok_accounts'),
            'meta' => $has('meta_accounts'),
            'ai' => $has('ai_agent_settings'),
        ];
    }

    private function limitOr(QueryException $e)
    {
        if (str_contains($e->getMessage(), 'WOB_LIMIT')) {
            return response()->json(['error' => 'Individual accounts can have only one business.', 'code' => 'limit'], 409);
        }
        throw $e;
    }
}
