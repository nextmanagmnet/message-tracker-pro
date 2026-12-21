<?php

namespace Tests\Feature;

use App\Modules\Ads\Support\AdReview;
use App\Modules\Ads\Support\Audiences;
use App\Modules\Ads\Support\Funnel;
use App\Modules\Ads\Support\Optimizer;
use App\Modules\Ads\Support\Orders;
use App\Modules\Ads\Support\Pixel;
use App\Modules\Ads\Support\SiteProducts;
use App\Modules\Ads\Support\TiktokAds;
use App\Modules\Ads\Support\WeeklyReport;
use Tests\TestCase;

// Ports of the Vitest specs for the pure helpers (no database).
class AdsPureTest extends TestCase
{
    public function test_funnel_only_moves_forward_and_not_lead_is_terminal(): void
    {
        $this->assertTrue(Funnel::canAdvance('new', 'real'));
        $this->assertFalse(Funnel::canAdvance('qualified', 'real'));
        $this->assertFalse(Funnel::canAdvance('not_lead', 'client'));
        $this->assertTrue(Funnel::canAdvance('client', 'not_lead'));
        $this->assertSame(['real', 'qualified', 'client'], Funnel::stagesPassed('new', 'client'));
        $this->assertSame(['client'], Funnel::stagesPassed('qualified', 'client'));
        $this->assertSame(['real', 'qualified'], Funnel::reportableStages(['real', 'qualified', 'client'], 'delivery'));
        $this->assertSame('L:client:meta', Funnel::eventId('L', 'client', 'meta'));
        $this->assertSame('Purchase', Funnel::eventName('tiktok', 'client'));
        $this->assertSame('Lead', Funnel::eventName('meta', 'qualified'));
    }

    public function test_meta_payload_has_fbc_only_with_fbclid(): void
    {
        $p = Funnel::metaPayload(['eventName' => 'Lead', 'eventId' => 'e', 'eventTime' => 100, 'phoneHash' => 'h', 'fbclid' => 'abc', 'value' => 5, 'currency' => 'USD']);
        $this->assertSame('fb.1.100000.abc', $p['data'][0]['user_data']['fbc']);
        $this->assertSame(5, $p['data'][0]['custom_data']['value']);
        $this->assertArrayNotHasKey('fbc', Funnel::metaPayload(['eventName' => 'Lead', 'eventId' => 'e', 'eventTime' => 1, 'phoneHash' => 'h'])['data'][0]['user_data']);
    }

    public function test_orders(): void
    {
        $this->assertSame(['value' => 45.0, 'currency' => 'USD'], Orders::parseOrder('ORDER CONFIRMED ... Total: 45 USD'));
        $this->assertSame(['value' => 1250.5, 'currency' => 'SAR'], Orders::parseOrder('المجموع: ١,٢٥٠.٥ ريال'));
        $this->assertSame(['value' => null, 'currency' => null], Orders::parseOrder('no amount here'));
        $this->assertSame(['value' => 10.0, 'currency' => 'EUR'], Orders::pickOrderValue(['value' => 10.0, 'currency' => null], ['value' => 99, 'currency' => 'EUR']));
        $this->assertSame(['value' => 99.0, 'currency' => 'EUR'], Orders::pickOrderValue(['value' => null, 'currency' => null], ['value' => '99', 'currency' => 'EUR']));
        $m = ['order' => 'ORDER CONFIRMED', 'delivery' => 'DELIVERED', 'return' => 'NOT DELIVERED'];
        $this->assertSame('return', Orders::eventFor('Your order was NOT DELIVERED', $m));
        $this->assertSame('deliver', Orders::eventFor('order delivered', $m));
        $this->assertSame('confirm', Orders::eventFor('order confirmed!', $m));
        $this->assertNull(Orders::eventFor('hello', $m));
        $this->assertSame('confirmed', Orders::nextStatus(null, 'confirm'));
        $this->assertNull(Orders::nextStatus('confirmed', 'confirm'));
        $this->assertNull(Orders::nextStatus('returned', 'deliver'));
        $this->assertSame('returned', Orders::nextStatus('delivered', 'return'));
    }

    public function test_launch_validation_and_builders(): void
    {
        $ok = $this->launchInput();
        $this->assertTrue(TiktokAds::validateLaunch($ok)['ok']);
        foreach ([['dailyBudget', 5], ['dailyBudget', 9999], ['ageMin', 16], ['gender', 'X'], ['launchId', 'nope'], ['texts', [str_repeat('x', 101)]], ['mediaIds', []]] as [$k, $v]) {
            $this->assertFalse(TiktokAds::validateLaunch([$k => $v] + $ok)['ok'], $k);
        }
        $this->assertFalse(TiktokAds::validateLaunch(['mediaIds' => range(1, 11), 'texts' => ['a', 'b']] + $ok)['ok']); // 22 ads
        $this->assertSame(['AGE_25_34', 'AGE_35_44'], TiktokAds::ageGroups(30, 40));
        $this->assertSame('2026-01-01 00:02:00', TiktokAds::scheduleTime(null, strtotime('2026-01-01 00:00:00 UTC')));
        $this->assertSame('https://x.test/go?to=96170123456&text=hi+there&px=PX&cid=__CAMPAIGN_ID__', TiktokAds::goLink('https://x.test/', '+961 70 123456', 'hi there', 'PX'));
        $this->assertSame('DISABLE', TiktokAds::campaignBody('1', 'n', false)['operation_status']);
        $ads = TiktokAds::adBody('1', '2', ['name' => 'N', 'creatives' => [['videoId' => 'v', 'imageIds' => ['i']], ['tiktokItemId' => 't']], 'texts' => ['a', 'b'],
            'identity' => ['id' => 'x', 'type' => 'BC_AUTH_TT', 'bcId' => 'bc'], 'landingUrl' => 'u', 'pixelId' => '123456789012345678', 'cta' => 'CONTACT_US', 'enabled' => false]);
        $this->assertCount(4, $ads['creatives']);
        $this->assertSame('N - 2.1', $ads['creatives'][2]['ad_name']);
        $this->assertSame('t', $ads['creatives'][2]['tiktok_item_id']);
        $this->assertSame('DISABLE', $ads['creatives'][0]['operation_status']);
        $this->assertNull(TiktokAds::parseSuggestion('not json'));
        $s = TiktokAds::parseSuggestion(json_encode(['texts' => ['a', str_repeat('x', 200), 'c'], 'message' => 'hi', 'country_code' => 'lb', 'age_min' => 5, 'age_max' => 500, 'gender' => 'bad', 'daily_budget' => 9999, 'cta' => 'nope', 'rationale' => 'r']));
        $this->assertSame(['a', 'c'], $s['texts']);
        $this->assertSame([18, 100, 'LB', 'GENDER_UNLIMITED', null, null], [$s['ageMin'], $s['ageMax'], $s['countryCode'], $s['gender'], $s['dailyBudget'], $s['cta']]);
    }

    private function launchInput(): array
    {
        return ['launchId' => '11111111-1111-4111-8111-111111111111', 'name' => 'Camp', 'locationIds' => ['1234'], 'ageMin' => 18, 'ageMax' => 45, 'gender' => 'GENDER_UNLIMITED',
            'dailyBudget' => 30, 'whatsappNumberId' => '22222222-2222-4222-8222-222222222222', 'message' => 'Hello there', 'cta' => 'CONTACT_US',
            'mediaIds' => ['video:1'], 'texts' => ['Buy now'], 'identity' => ['id' => 'i', 'type' => 'BC_AUTH_TT']];
    }

    public function test_ad_review_rules(): void
    {
        $codes = fn (array $p) => array_column(AdReview::reviewPlan($p), 'code');
        $base = ['dailyBudget' => 50, 'ageMin' => 18, 'ageMax' => 45, 'mediaCount' => 3, 'texts' => ['a', 'b'], 'message' => 'hello there', 'balance' => null, 'costPerChat' => null];
        $this->assertSame([], $codes($base));
        $this->assertContains('budget_low', $codes(['dailyBudget' => 25] + $base));
        $this->assertContains('too_many_ads', $codes(['dailyBudget' => 30, 'mediaCount' => 10, 'texts' => ['a', 'b', 'c']] + $base));
        $this->assertContains('learning_slow', $codes(['costPerChat' => 20] + $base));
        $this->assertContains('balance_short', $codes(['balance' => 100] + $base));
        $this->assertContains('text_style', $codes(['texts' => ['wow!!', 'b']] + $base));
        $this->assertNull(AdReview::parse('{"summary":""}', 500));
        $this->assertSame(40, AdReview::parse('{"summary":"ok","texts":[],"message":"","daily_budget":40}', 500)['dailyBudget']);
        $this->assertNull(AdReview::parse('{"summary":"ok","texts":[],"message":"","daily_budget":900}', 500)['dailyBudget']);
    }

    private function ent(string $level, string $id, array $o = []): array
    {
        return $o + ['level' => $level, 'id' => $id, 'name' => $id, 'parentId' => null, 'active' => true, 'budget' => null, 'dailyBudget' => false, 'optimizationEvent' => null,
            'last7' => Optimizer::emptyMetrics(), 'prev7' => Optimizer::emptyMetrics(), 'wob' => null];
    }

    public function test_optimizer_rules(): void
    {
        $this->assertSame(36.0, Optimizer::nextBudget(30, 0.2));
        $this->assertSame(39.0, Optimizer::nextBudget(30, 5)); // capped at +30%
        $this->assertSame(20.0, Optimizer::nextBudget(21, -0.3)); // never under TikTok's minimum
        $m = fn (array $o) => $o + Optimizer::emptyMetrics();
        $cheap = $this->ent('adgroup', 'g1', ['budget' => 100, 'dailyBudget' => true, 'last7' => $m(['spend' => 100, 'conversions' => 10])]);
        $dear = $this->ent('adgroup', 'g2', ['budget' => 100, 'dailyBudget' => true, 'last7' => $m(['spend' => 800, 'conversions' => 8])]);
        $hits = Optimizer::ruleHits([$cheap, $dear]); // avg cpq = 500/18 = 27.8; g1 = 10 (cheap), g2 = 50 (>= 2x)
        $kinds = array_map(fn ($h) => $h['targetId'].':'.$h['kind'], $hits);
        $this->assertContains('g1:increase_budget', $kinds);
        $this->assertContains('g2:decrease_budget', $kinds);
        $this->assertSame(120.0, $hits[0]['action']['to']);

        // an ad that spent with no qualified leads while a sibling got some is paused; a small spender is not judged
        $good = $this->ent('ad', 'a1', ['parentId' => 'g', 'last7' => $m(['spend' => 40, 'conversions' => 4])]);
        $bad = $this->ent('ad', 'a2', ['parentId' => 'g', 'last7' => $m(['spend' => 50])]);
        $small = $this->ent('ad', 'a3', ['parentId' => 'g', 'last7' => $m(['spend' => 5])]);
        $kinds = array_map(fn ($h) => $h['targetId'].':'.$h['kind'], Optimizer::ruleHits([$good, $bad, $small]));
        $this->assertSame(['a2:pause'], $kinds);

        // stopped delivering + clicks that never become chats
        $stopped = $this->ent('adgroup', 'g3', ['prev7' => $m(['impressions' => 900])]);
        $this->assertSame('not_delivering', Optimizer::ruleHits([$stopped])[0]['action']['topic']);
        $noChats = $this->ent('adgroup', 'g4', ['last7' => $m(['spend' => 30, 'clicks' => 80, 'impressions' => 5000])]);
        $this->assertSame('no_chats', Optimizer::ruleHits([$noChats], 0)[0]['action']['topic']);
        $this->assertSame([], Optimizer::ruleHits([$noChats], 3));

        $funnel = Optimizer::funnelBy([['campaign_id' => 'c', 'stage' => 'client', 'order_value' => 10], ['campaign_id' => 'c', 'stage' => null, 'order_value' => null], ['campaign_id' => null, 'stage' => 'real']], 'campaign_id');
        $this->assertSame(['chats' => 2, 'real' => 1, 'qualified' => 1, 'clients' => 1, 'revenue' => 10.0], $funnel['c']);
        $this->assertSame('Pause ad “x”', Optimizer::fallbackCopy(['kind' => 'pause', 'name' => 'x', 'action' => ['numbers' => []]], 'en')['title']);
        $this->assertSame([null, ['title' => 't', 'rationale' => 'r']], Optimizer::parseCopy('{"items":[{"index":5,"title":"x","rationale":"y"},{"index":1,"title":" t ","rationale":"r"}]}', 2));
    }

    public function test_audience_members_file(): void
    {
        $this->assertSame('+96170123456', Audiences::e164('96170123456:12@s.whatsapp.net'));
        $this->assertNull(Audiences::e164('123@s.whatsapp.net'));
        $f = Audiences::membersFile(['96170123456@s.whatsapp.net', '96170123456:3@s.whatsapp.net', 'bad', null]);
        $this->assertSame(1, $f['count']);
        $this->assertSame(hash('sha256', '+96170123456'), $f['csv']);
        $this->assertTrue(Audiences::needsReconnect(40104, ''));
        $this->assertTrue(Audiences::needsReconnect(1, 'no permission for this'));
        $this->assertFalse(Audiences::needsReconnect(1, 'Seed audience size needs to be at lease 1000'));
    }

    public function test_weekly_report_schedule_and_text(): void
    {
        $s = (object) ['enabled' => true, 'weekday' => 1, 'hour' => 9, 'timezone' => 'Asia/Beirut', 'last_sent_at' => null];
        $mon9 = strtotime('2026-12-14 07:05:00 UTC'); // Monday 09:05 in Beirut (UTC+2)
        $this->assertTrue(WeeklyReport::isDue($s, $mon9));
        $this->assertFalse(WeeklyReport::isDue($s, $mon9 + 3600));
        $this->assertFalse(WeeklyReport::isDue((object) (['enabled' => false] + (array) $s), $mon9));
        $this->assertFalse(WeeklyReport::isDue((object) (['last_sent_at' => gmdate('c', $mon9 - 86400)] + (array) $s), $mon9));
        $this->assertTrue(WeeklyReport::isDue((object) (['last_sent_at' => gmdate('c', $mon9 - 7 * 86400)] + (array) $s), $mon9));
        $w = WeeklyReport::weekWindows($mon9, 'Asia/Beirut');
        $this->assertSame(7 * 86400, $w['end'] - $w['start']);
        $this->assertSame(strtotime('2026-12-13 22:00:00 UTC'), $w['end']); // Beirut midnight
        $this->assertSame('96179393810', WeeklyReport::normalizePhone('+961 79-393 810'));
        $this->assertNull(WeeklyReport::normalizePhone('12345'));
        $this->assertSame(' (+100%)', WeeklyReport::change(20, 10, 'en'));
        $this->assertSame('', WeeklyReport::change(5, 0, 'en'));
        $this->assertSame('١٢٫٥٠', WeeklyReport::num(12.5, 'ar', 2));
        $leads = [(object) ['stage' => 'client', 'status' => 'verified', 'order_status' => 'confirmed', 'order_value' => 50, 'order_currency' => 'USD', 'campaign_id' => 'c1',
            'created_at' => gmdate('c', $w['start'] + 3600), 'order_confirmed_at' => gmdate('c', $w['start'] + 7200)],
            (object) ['stage' => 'client', 'status' => 'verified', 'order_status' => 'returned', 'order_value' => 70, 'order_currency' => 'USD', 'campaign_id' => 'c1',
                'created_at' => gmdate('c', $w['start'] + 3600), 'order_confirmed_at' => gmdate('c', $w['start'] + 7200)],
            (object) ['stage' => null, 'status' => 'trash', 'order_status' => null, 'order_value' => null, 'order_currency' => null, 'campaign_id' => null, 'created_at' => gmdate('c', $w['start'] + 5), 'order_confirmed_at' => null]];
        $r = WeeklyReport::buildReport($leads, [(object) ['campaign_id' => 'c1', 'campaign_name' => 'Camp', 'spend' => 100]], $mon9, 'Asia/Beirut');
        $this->assertSame(3, $r['current']['chats']);
        $this->assertSame(2, $r['current']['qualified']);
        $this->assertSame(1, $r['current']['orders']); // returned order left out
        $this->assertSame([['currency' => 'USD', 'amount' => 50.0]], $r['current']['revenue']);
        $this->assertSame(['name' => 'Camp', 'qualified' => 2], $r['best']);
        $text = WeeklyReport::format($r, 'en');
        $this->assertStringContainsString('Cost per order: 100.00 USD', $text);
        $this->assertStringContainsString('Best campaign: Camp (2 qualified)', $text);
    }

    public function test_site_products(): void
    {
        foreach (['localhost', 'http://127.0.0.1/x', 'https://shop.internal', 'ftp://shop.com', 'https://u:p@shop.com', 'https://shop.com:8080', 'https://[::1]/', ''] as $bad) {
            $this->assertNull(SiteProducts::safeUrl($bad), $bad);
        }
        $this->assertSame('https://myshop.com', SiteProducts::safeUrl('myshop.com')['origin']);
        $shop = SiteProducts::parseShopify(['products' => [['title' => 'Mug', 'body_html' => '<p>Nice &amp; big</p>', 'handle' => 'mug', 'variants' => [['price' => '12.50', 'available' => false], ['price' => '9.99', 'available' => true]],
            'images' => [['src' => '//cdn.test/a.jpg']]]]], 'https://s.com', 'usd');
        $this->assertSame([9.99, 'USD', true, 'Nice & big', ['https://cdn.test/a.jpg'], 'https://s.com/products/mug'], [$shop[0]['price'], $shop[0]['currency'], $shop[0]['inStock'], $shop[0]['description'], $shop[0]['images'], $shop[0]['url']]);
        $woo = SiteProducts::parseWoo([['name' => 'Cap', 'prices' => ['price' => '1250', 'currency_minor_unit' => 2, 'currency_code' => 'eur'], 'is_in_stock' => false, 'images' => [], 'permalink' => 'https://s.com/p/cap']], 'https://s.com');
        $this->assertSame([12.5, 'EUR', false], [$woo[0]['price'], $woo[0]['currency'], $woo[0]['inStock']]);
        $html = '<script type="application/ld+json">{"@graph":[{"@type":"Product","name":"Lamp","offers":{"price":"30","priceCurrency":"USD","availability":"https://schema.org/OutOfStock"},"image":"/l.png"}]}</script>';
        $ld = SiteProducts::parseJsonLd($html, 'https://s.com/lamp');
        $this->assertSame(['Lamp', 30.0, false, ['https://s.com/l.png']], [$ld[0]['name'], $ld[0]['price'], $ld[0]['inStock'], $ld[0]['images']]);
        $this->assertSame([], SiteProducts::parseMeta('<meta property="og:title" content="Home">', 'https://s.com'));
        $this->assertSame(7.5, SiteProducts::parseMeta('<meta property="og:title" content="Pen"><meta property="product:price:amount" content="7.5">', 'https://s.com')[0]['price']);
        $this->assertEquals(['index' => true, 'locs' => ['https://s.com/a.xml']], SiteProducts::sitemapLocs('<sitemapindex><loc>https://s.com/a.xml</loc></sitemapindex>'));
        $this->assertSame(['https://s.com/products/x'], SiteProducts::productLinks(['https://s.com/products/x', 'https://other.com/products/y', 'https://s.com/about', 'https://s.com/products/p.jpg'], 's.com', 5));
        $this->assertCount(1, SiteProducts::dedupe([['name' => 'A'], ['name' => 'a']]));
    }

    public function test_pixel_helpers(): void
    {
        $this->assertCount(3, Pixel::missingEvents([]));
        $this->assertSame(['SubmitForm'], array_column(Pixel::missingEvents([['event_type' => 'CONSULT'], ['event_type' => 'SHOPPING']]), 'event_name'));
        $list = [['pixel_code' => 'A'], ['pixel_code' => 'B']];
        $this->assertSame('B', Pixel::pick($list, 'B')['pixel_code']);
        $this->assertSame('A', Pixel::pick($list, 'zzz')['pixel_code']);
        $this->assertNull(Pixel::pick([], null));
        $this->assertSame('WOB Shop 1', Pixel::name('Shop 🎉1'));
        $this->assertSame(40, mb_strlen(Pixel::name(str_repeat('x', 80))));
    }
}
