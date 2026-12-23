<?php

namespace App\Modules\Ads\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

// Weekly WhatsApp report to the business owner: schedule, stats and message text (pure helpers) + the cron/preview runner.
class WeeklyReport
{
    private const DAY = 86400;

    private const RESEND_GAP = 6 * self::DAY;

    private const RANK = ['not_lead' => -1, 'new' => 0, 'real' => 1, 'qualified' => 2, 'client' => 3];

    // ---------- Time zones ----------

    private static function zone(string $tz): DateTimeZone
    {
        try {
            return new DateTimeZone($tz);
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /** Wall-clock parts of the instant in tz (UTC on a bad zone); weekday 0 = Sunday. */
    public static function zonedParts(int $at, string $tz): array
    {
        $d = (new DateTimeImmutable("@{$at}"))->setTimezone(self::zone($tz));

        return ['year' => (int) $d->format('Y'), 'month' => (int) $d->format('n'), 'day' => (int) $d->format('j'), 'hour' => (int) $d->format('G'),
            'minute' => (int) $d->format('i'), 'second' => (int) $d->format('s'), 'weekday' => (int) $d->format('w'), 'offset' => $d->getOffset()];
    }

    /** UTC instant of local midnight of the local day containing $at. */
    public static function localMidnight(int $at, string $tz): int
    {
        $p = self::zonedParts($at, $tz);

        // ponytail: uses the offset at $at; off by an hour only when a DST switch falls between midnight and now.
        return gmmktime(0, 0, 0, $p['month'], $p['day'], $p['year']) - $p['offset'];
    }

    /** The last 7 full local days before today, and the 7 days before that. */
    public static function weekWindows(int $now, string $tz): array
    {
        $end = self::localMidnight($now, $tz);
        $start = self::localMidnight($end - 7 * self::DAY + 12 * 3600, $tz);
        $prev = self::localMidnight($start - 7 * self::DAY + 12 * 3600, $tz);

        return ['prevStart' => $prev, 'start' => $start, 'end' => $end];
    }

    /** True when the cron run at $now should send this client's report. */
    public static function isDue(object $s, int $now): bool
    {
        if (! $s->enabled) {
            return false;
        }
        $p = self::zonedParts($now, $s->timezone);
        if ($p['weekday'] !== (int) $s->weekday || $p['hour'] !== (int) $s->hour) {
            return false;
        }

        return ! $s->last_sent_at || $now - strtotime($s->last_sent_at) > self::RESEND_GAP;
    }

    // ---------- Stats ----------

    private static function rank(object $l): int
    {
        if ($l->stage) {
            return self::RANK[$l->stage] ?? 0;
        }

        return $l->status === 'verified' ? 1 : ($l->status === 'trash' ? -1 : 0);
    }

    private static function inRange(string $iso, int $from, int $to): bool
    {
        $t = strtotime($iso);

        return $t >= $from && $t < $to;
    }

    /** Chats by creation date; orders/revenue by confirmation date (creation date for older orders). */
    public static function weekStats(array $leads, int $from, int $to): array
    {
        $started = array_filter($leads, fn ($l) => self::inRange($l->created_at, $from, $to));
        $orders = array_filter($leads, fn ($l) => $l->stage === 'client' && $l->order_status !== 'returned' && self::inRange($l->order_confirmed_at ?? $l->created_at, $from, $to));
        $by = [];
        foreach ($orders as $o) {
            if ($o->order_value !== null && $o->order_currency) {
                $by[$o->order_currency] = ($by[$o->order_currency] ?? 0) + (float) $o->order_value;
            }
        }
        arsort($by);

        return [
            'chats' => count($started), 'real' => count(array_filter($started, fn ($l) => self::rank($l) >= 1)),
            'qualified' => count(array_filter($started, fn ($l) => self::rank($l) >= 2)), 'orders' => count($orders),
            'revenue' => array_map(fn ($c, $a) => ['currency' => $c, 'amount' => $a], array_keys($by), array_values($by)),
        ];
    }

    public static function buildReport(array $leads, array $campaigns, int $now, string $tz): array
    {
        ['prevStart' => $prev, 'start' => $start, 'end' => $end] = self::weekWindows($now, $tz);
        $counts = [];
        foreach ($leads as $l) {
            if ($l->campaign_id && self::rank($l) >= 2 && self::inRange($l->created_at, $start, $end)) {
                $counts[$l->campaign_id] = ($counts[$l->campaign_id] ?? 0) + 1;
            }
        }
        arsort($counts);
        $best = null;
        if ($counts) {
            $id = array_key_first($counts);
            $name = collect($campaigns)->firstWhere('campaign_id', $id)->campaign_name ?? null;
            $best = ['name' => $name ?: $id, 'qualified' => $counts[$id]];
        }

        return [
            'current' => self::weekStats($leads, $start, $end), 'previous' => self::weekStats($leads, $prev, $start),
            'spend' => array_sum(array_map(fn ($c) => (float) $c->spend, $campaigns)), 'best' => $best,
        ];
    }

    // ---------- Message ----------

    private const TEXT = [
        'en' => ['title' => '📊 *Your week on WOB*', 'chats' => 'Chats', 'real' => 'Real conversations', 'qualified' => 'Qualified leads', 'orders' => 'Orders',
            'revenue' => 'Revenue', 'also' => 'also', 'spend' => 'Ad spend', 'cpl' => 'Cost per qualified lead', 'cpo' => 'Cost per order',
            'best' => 'Best campaign', 'qualifiedShort' => 'qualified', 'vs' => 'vs last week', 'dashboard' => 'Full dashboard'],
        'ar' => ['title' => '📊 *أسبوعك على WOB*', 'chats' => 'المحادثات', 'real' => 'محادثات حقيقية', 'qualified' => 'عملاء محتملون مؤهلون', 'orders' => 'الطلبات',
            'revenue' => 'الإيرادات', 'also' => 'وأيضًا', 'spend' => 'الإنفاق الإعلاني', 'cpl' => 'تكلفة العميل المؤهل', 'cpo' => 'تكلفة الطلب',
            'best' => 'أفضل حملة', 'qualifiedShort' => 'مؤهل', 'vs' => 'مقارنة بالأسبوع الماضي', 'dashboard' => 'لوحة التحكم الكاملة'],
    ];

    /** Arabic messages use Arabic-Indic digits, so numbers never flip inside RTL text. */
    public static function num(float $n, string $lang, int $decimals = 0): string
    {
        if ($lang !== 'ar') {
            return number_format($n, $decimals);
        }
        $s = number_format($n, $decimals, '.', ',');

        return strtr($s, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩', '.' => '٫', ',' => '٬']);
    }

    // Isolate Latin text (campaign names, currency codes) so it cannot reorder the Arabic around it.
    private static function iso(string $s, string $lang): string
    {
        return $lang === 'ar' ? "\u{2068}{$s}\u{2069}" : $s;
    }

    private static function money(float $n, string $cur, string $lang): string
    {
        return self::num($n, $lang, 2).' '.self::iso($cur, $lang);
    }

    /** "+20%" style week-over-week change; empty when there is no base to compare with. */
    public static function change(float $cur, float $prev, string $lang): string
    {
        if ($prev <= 0) {
            return '';
        }
        $pct = (int) round((($cur - $prev) / $prev) * 100);
        $sign = $pct > 0 ? '+' : ($pct < 0 ? '-' : '±');

        return ' ('.$sign.self::num(abs($pct), $lang).'%)';
    }

    public static function format(array $r, string $lang, ?string $insight = null): string
    {
        $t = self::TEXT[$lang];
        $c = $r['current'];
        $p = $r['previous'];
        $line = fn ($label, $cur, $prev) => "• {$label}: ".self::num($cur, $lang).self::change($cur, $prev, $lang);
        $lines = [$t['title'], '', $line($t['chats'], $c['chats'], $p['chats']), $line($t['real'], $c['real'], $p['real']),
            $line($t['qualified'], $c['qualified'], $p['qualified']), $line($t['orders'], $c['orders'], $p['orders'])];
        if ($c['revenue']) {
            [$main, $others] = [$c['revenue'][0], array_slice($c['revenue'], 1)];
            $prevMain = collect($p['revenue'])->firstWhere('currency', $main['currency'])['amount'] ?? 0;
            $rev = "• {$t['revenue']}: ".self::money($main['amount'], $main['currency'], $lang).self::change($main['amount'], $prevMain, $lang);
            if ($others) {
                $rev .= " ({$t['also']} ".implode($lang === 'ar' ? '، ' : ', ', array_map(fn ($o) => self::money($o['amount'], $o['currency'], $lang), $others)).')';
            }
            $lines[] = $rev;
        }
        if ($r['spend'] > 0) {
            $lines[] = '';
            $lines[] = "• {$t['spend']}: ".self::money($r['spend'], 'USD', $lang);
            $c['qualified'] > 0 && $lines[] = "• {$t['cpl']}: ".self::money($r['spend'] / $c['qualified'], 'USD', $lang);
            $c['orders'] > 0 && $lines[] = "• {$t['cpo']}: ".self::money($r['spend'] / $c['orders'], 'USD', $lang);
        }
        if ($r['best']) {
            $lines[] = "🏆 {$t['best']}: ".self::iso($r['best']['name'], $lang).' ('.self::num($r['best']['qualified'], $lang)." {$t['qualifiedShort']})";
        }
        if ($insight) {
            array_push($lines, '', "💡 {$insight}");
        }
        $lines[] = '';
        if (collect($lines)->contains(fn ($l) => str_contains($l, '%)'))) {
            $lines[] = "(%) {$t['vs']}";
        }
        $lines[] = "{$t['dashboard']}: ".config('ads.dashboard_url');

        return implode("\n", $lines);
    }

    /** Enough activity for an AI one-liner to say something real. */
    public static function worthInsight(array $r): bool
    {
        return $r['current']['chats'] + $r['previous']['chats'] >= 10;
    }

    /** "+961 79-393 810" -> "96179393810"; null when it is not a plausible international number. */
    public static function normalizePhone(string $raw): ?string
    {
        $d = preg_replace('/^00/', '', preg_replace('/^\+/', '', preg_replace('/[\s\-().]/', '', $raw)));

        return preg_match('/^[1-9][0-9]{7,14}$/', $d) ? $d : null;
    }

    // ---------- Running ----------

    public static function load(string $clientId, string $tz, int $now): array
    {
        $since = gmdate('c', self::weekWindows($now, $tz)['prevStart']);
        $leads = DB::table('leads')->where('client_id', $clientId)->where(fn ($q) => $q->where('created_at', '>=', $since)->orWhere('order_confirmed_at', '>=', $since))
            ->get(['stage', 'status', 'order_status', 'order_value', 'order_currency', 'campaign_id', 'created_at', 'order_confirmed_at'])->all();
        $campaigns = [...DB::table('tiktok_campaigns')->where('client_id', $clientId)->get(['campaign_id', 'campaign_name', 'spend'])->all(),
            ...DB::table('meta_campaigns')->where('client_id', $clientId)->get(['campaign_id', 'campaign_name', 'spend'])->all()];

        return self::buildReport($leads, $campaigns, $now, $tz);
    }

    private static function insight(array $report, string $lang): ?string
    {
        if (! Llm::has() || ! self::worthInsight($report)) {
            return null;
        }
        $raw = Llm::json(config('ads.classifier_model'),
            'You write one short, practical insight (max 20 words) for a small business owner about their week of WhatsApp leads from ads. '
            .'Use only the numbers given; no greetings, no emojis, no invented facts. Write in '.($lang === 'ar' ? 'Arabic' : 'English').'.',
            json_encode(['thisWeek' => $report['current'], 'lastWeek' => $report['previous'], 'adSpendUsd' => $report['spend'], 'best' => $report['best']]),
            ['type' => 'object', 'properties' => ['insight' => ['type' => 'string']], 'required' => ['insight'], 'additionalProperties' => false], 'low', 300);
        $i = json_decode($raw ?? '', true)['insight'] ?? null;

        return is_string($i) && trim($i) !== '' ? mb_substr(trim($i), 0, 200) : null;
    }

    public static function compose(string $clientId, string $lang, string $tz): string
    {
        $report = self::load($clientId, $tz, time());

        return self::format($report, $lang, self::insight($report, $lang));
    }

    /** Sends from the client's own connected Evolution line; returns a reason when it cannot. */
    public static function deliver(object $s, string $text, bool $markSent): ?string
    {
        $phone = $s->phone ? self::normalizePhone($s->phone) : null;
        if (! $phone) {
            return 'no valid owner phone';
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('whatsapp_numbers')) {
            return 'no connected WhatsApp line';
        }
        $line = DB::table('whatsapp_numbers')->where('client_id', $s->client_id)->where('status', 'connected')->where('waba_id', 'evolution')->first();
        if (! $line) {
            return 'no connected WhatsApp line';
        }
        $base = config('ads.evolution_url');
        $key = config('ads.evolution_key');
        if (! $base || ! $key) {
            return 'Evolution API not configured';
        }
        $res = Http::withHeaders(['apikey' => $key])->timeout(20)->post(rtrim($base, '/').'/message/sendText/'.$line->phone_number_id, ['number' => $phone, 'text' => $text]);
        if (! $res->ok()) {
            return 'send failed';
        }
        // A test send does not count, so it never pushes back the scheduled report.
        if ($markSent) {
            DB::table('weekly_report_settings')->where('client_id', $s->client_id)->update(['last_sent_at' => now()]);
        }

        return null;
    }

    /** One client's report if it is due (re-checked here, so a duplicate job never double-sends). Returns true when sent. */
    public static function runOne(string $clientId): bool
    {
        $s = DB::table('weekly_report_settings')->where('client_id', $clientId)->where('enabled', true)->first();
        if (! $s || ! self::isDue($s, time())) {
            return false;
        }
        try {
            $reason = self::deliver($s, self::compose($s->client_id, $s->language === 'ar' ? 'ar' : 'en', $s->timezone), true);
            if ($reason) {
                Jobs::log('weekly-report', 'skipped', $s->client_id, ['reason' => $reason]);

                return false;
            }
            Jobs::log('weekly-report', 'success', $s->client_id);

            return true;
        } catch (RateLimited $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            Jobs::log('weekly-report', 'error', $s->client_id, [], $e->getMessage());

            return false;
        }
    }

    /** Settings rows that might be due this hour; the unit does the exact check. */
    public static function candidates()
    {
        return DB::table('weekly_report_settings')->where('enabled', true);
    }

    /** Synchronous loop (CLI and tests); production runs one queued job per client. */
    public static function runCron(): array
    {
        $sent = 0;
        foreach (self::candidates()->pluck('client_id') as $clientId) {
            $sent += self::runOne($clientId) ? 1 : 0;
        }

        return ['success' => true, 'sent' => $sent];
    }
}
