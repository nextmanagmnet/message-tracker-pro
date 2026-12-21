<?php

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Support\CampaignAccess;
use App\Modules\Ads\Support\Jobs;
use App\Modules\Ads\Support\WeeklyReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

// weekly-report: preview / send-test (any member previews, owners and admins send a test) + the settings table the agency edits.
class WeeklyReportController extends AdsController
{
    protected const ACTIONS = ['preview', 'send-test', 'get-settings', 'save-settings'];

    private function settings(string $clientId): ?object
    {
        return DB::table('weekly_report_settings')->where('client_id', $clientId)->first();
    }

    private function lang(mixed $v, string $fallback): string
    {
        return $v === 'ar' || $v === 'en' ? $v : $fallback;
    }

    protected function preview(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $s = $this->settings($client->id);
        $lang = $this->lang($request->input('language'), $this->lang($s->language ?? null, 'en'));
        $tz = is_string($request->input('timezone')) && $request->input('timezone') !== '' ? $request->input('timezone') : ($s->timezone ?? 'UTC');
        try {
            return response()->json(['text' => WeeklyReport::compose($client->id, $lang, $tz)]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'Could not build the report'], 500);
        }
    }

    protected function sendTest(Request $request): JsonResponse
    {
        $client = $this->client($request);
        if (! CampaignAccess::hasPermission($request->user(), $client->agency_id, 'clients')) {
            return response()->json(['error' => 'Only agency owners and admins can do this'], 403);
        }
        $s = $this->settings($client->id);
        if (! $s) {
            return response()->json(['error' => 'Save the weekly report settings first'], 400);
        }
        try {
            $reason = WeeklyReport::deliver($s, WeeklyReport::compose($client->id, $this->lang($s->language, 'en'), $s->timezone), false);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['error' => 'Could not build the report'], 500);
        }
        Jobs::log('weekly-report', $reason ? 'skipped' : 'success', $client->id, ['test' => true] + ($reason ? ['reason' => $reason] : []));

        return $reason ? response()->json(['error' => $reason], 409) : response()->json(['success' => true]);
    }

    protected function getSettings(Request $request): JsonResponse
    {
        return response()->json(['settings' => $this->settings($this->client($request)->id)]);
    }

    /** A plain setting the agency owner/admin edits (the Supabase "Admins manage weekly report" policy). */
    protected function saveSettings(Request $request): JsonResponse
    {
        $client = $this->client($request);
        CampaignAccess::agencyAdmin($request->user(), $client->agency_id, 'clients');
        $d = $request->validate([
            'enabled' => 'boolean', 'phone' => ['nullable', 'regex:/^\+?[0-9]{8,15}$/'], 'language' => 'in:en,ar',
            'weekday' => 'integer|between:0,6', 'hour' => 'integer|between:0,23', 'timezone' => ['string', 'max:64', fn ($a, $v, $fail) => in_array($v, timezone_identifiers_list(), true) || $fail('Unknown timezone')],
        ]);
        DB::table('weekly_report_settings')->upsert([['client_id' => $client->id, 'updated_at' => now()] + $d], ['client_id'], array_merge(array_keys($d), ['updated_at']));

        return response()->json(['settings' => $this->settings($client->id)]);
    }
}
