<?php

namespace Tests\Feature;

use App\Modules\Studio\Ai\BrandAi;
use App\Modules\Studio\Ai\Strategy;
use App\Modules\Studio\Ai\Ugc;
use App\Modules\Studio\Ai\Video;
use App\Modules\Studio\Ai\Week;
use App\Modules\Studio\Publishing;
use App\Modules\Studio\WhatsApp;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

// Pure logic ported from _shared/studio/*.ts: no database, no network.
class StudioParsersTest extends TestCase
{
    public function test_whatsapp_reply_parsing(): void
    {
        $this->assertSame(['approvals' => [1], 'skips' => [2], 'changes' => [], 'unknown' => []], WhatsApp::parseReply('1 ok 2 skip', 3));
        $this->assertSame([1, 3], WhatsApp::parseReply('ok 1 3 skip 2', 3)['approvals']);
        $this->assertSame([1, 2, 3], WhatsApp::parseReply('ok all', 3)['approvals']);
        $this->assertSame([1, 2], WhatsApp::parseReply('skip all', 2)['skips']);
        $this->assertSame([1], WhatsApp::parseReply('ok', 1)['approvals']);
        $this->assertNotEmpty(WhatsApp::parseReply('ok', 3)['unknown'], 'a lone ok for several items is ambiguous');
        $this->assertNotEmpty(WhatsApp::parseReply('9 ok', 3)['unknown'], 'out of range');
        $this->assertNotEmpty(WhatsApp::parseReply('1 ok 1 skip', 3)['unknown'], 'conflict');
        $this->assertNotEmpty(WhatsApp::parseReply('1 ok banana', 3)['unknown']);
        $this->assertSame([2], WhatsApp::parseReply('٢ موافق', 3)['approvals'], 'Arabic-Indic digits and words');
        $this->assertSame([1, 2, 3], WhatsApp::parseReply('موافق الكل', 3)['approvals']);
        $this->assertSame([2], WhatsApp::parseReply('1 تخطي 2 تعديل', 2)['changes'] ? [2] : []);
    }

    public function test_phone_normalisation(): void
    {
        $this->assertSame('+96171123456', WhatsApp::normalizePhone('71 123 456'));
        $this->assertSame('+96171123456', WhatsApp::normalizePhone('+961 (0)71 123 456'));
        $this->assertSame('+96171123456', WhatsApp::normalizePhone('0096171123456'));
        $this->assertSame('+447911123456', WhatsApp::normalizePhone('+44 7911 123456'));
        $this->assertNull(WhatsApp::normalizePhone(''));
        $this->assertNull(WhatsApp::normalizePhone('12'));
        $this->assertNull(WhatsApp::normalizePhone('+961 123'));
    }

    public function test_brand_helpers(): void
    {
        $this->assertGreaterThan(20, BrandAi::contrast('#000000', '#ffffff'));
        $this->assertSame('#111111', BrandAi::readableText('#ffffff', '#fefefe'));
        $this->assertSame('#ffffff', BrandAi::readableText('#000000', 'nope'));
        $a = 'AG-1';
        $this->assertSame('application/pdf', BrandAi::guidelineMediaType($a, "$a/x.PDF"));
        $this->assertNull(BrandAi::guidelineMediaType($a, "OTHER/x.pdf"));
        $this->assertNull(BrandAi::guidelineMediaType($a, "$a/../x.pdf"));
        $this->assertNull(BrandAi::guidelineMediaType($a, "$a/x.exe"));
        $g = BrandAi::parseGuideline(json_encode(['colors' => ['#ABCDEF', 'red', '#abcdef'], 'headingFont' => 'X', 'bodyFont' => null, 'tone' => '', 'dos' => ['a'], 'donts' => []]));
        $this->assertSame(['#abcdef'], $g['colors']);
        $this->assertNull($g['tone']);
    }

    public function test_strategy_must_cover_four_weeks(): void
    {
        $cal = fn (array $weeks) => array_map(fn ($w) => ['week' => $w, 'day' => 'd', 'theme' => 't', 'format' => 'f', 'idea' => 'i'], $weeks);
        $ok = ['goals' => ['g'], 'audience' => 'a', 'themes' => ['1', '2', '3'], 'postingRhythm' => 'r', 'calendar' => $cal([1, 2, 3, 4])];
        $this->assertCount(4, Strategy::parse(json_encode($ok))['calendar']);
        $this->expectException(InvalidArgumentException::class);
        Strategy::parse(json_encode(['calendar' => $cal([1, 1, 2, 3])] + $ok));
    }

    public function test_week_dates_and_parse(): void
    {
        $this->assertTrue(Week::isIsoDate('2026-11-09'));
        $this->assertFalse(Week::isIsoDate('2026-02-31'));
        $this->assertFalse(Week::isIsoDate('09/11/2026'));
        $this->assertSame('2026-12-21', Week::nextWeekStart(Carbon::parse('2026-12-16 10:00', 'UTC'))); // Wednesday -> next Monday
        $this->assertSame('2026-12-21', Week::nextWeekStart(Carbon::parse('2026-12-20 10:00', 'UTC'))); // Sunday -> next day
        $this->assertSame(1, Week::weekIndex('2026-11-09', '2026-11-09T10:00:00Z'));
        $this->assertSame(2, Week::weekIndex('2026-11-16', '2026-11-09T10:00:00Z'));
        $this->assertSame(1, Week::weekIndex('2026-12-07', '2026-11-09T10:00:00Z'), 'wraps 1-4');
        $p = Week::parse(json_encode(['posts' => [['title' => 't', 'caption' => 'c', 'hashtags' => ['#a b', 'c'], 'format' => 'story', 'headline' => 'h', 'cta' => 'x', 'prompt' => 'p', 'day' => 'Mon']]]));
        $this->assertSame(['ab', 'c'], $p[0]['hashtags']);
        $this->expectException(InvalidArgumentException::class);
        Week::parse(json_encode(['posts' => [['title' => 't', 'format' => 'reel']]]));
    }

    public function test_video_and_ugc_validators(): void
    {
        $s = ['durationSec' => 3, 'visualPrompt' => 'v', 'textLines' => ['a'], 'voiceover' => 'x', 'transition' => 'cut'];
        $this->assertSame(6.0, Video::parse(json_encode(['title' => 't', 'scenes' => [$s, $s]]))['totalSec']);
        try {
            Video::parse(json_encode(['title' => 't', 'scenes' => [$s]]));
            $this->fail('one scene');
        } catch (InvalidArgumentException) {
        }
        $words = fn ($n) => implode(' ', array_fill(0, $n, 'word'));
        $this->assertSame('word', explode(' ', Ugc::parse(json_encode(['hook' => $words(10), 'body' => $words(15), 'cta' => $words(5)]), 'english', 15)['hook'])[0]);
        foreach (['100% guaranteed result', 'my name is Sam', 'this is a miracle'] as $bad) {
            try {
                Ugc::parse(json_encode(['hook' => "$bad ".$words(10), 'body' => $words(15), 'cta' => $words(5)]), 'english', 15);
                $this->fail($bad);
            } catch (InvalidArgumentException) {
            }
        }
        $this->expectException(InvalidArgumentException::class);
        Ugc::parse(json_encode(['hook' => $words(5), 'body' => $words(5), 'cta' => $words(5)]), 'english', 30); // too short
    }

    public function test_publish_decision_only_notes_due_approved_posts_once(): void
    {
        $now = Carbon::parse('2026-12-16 12:00', 'UTC');
        $post = (object) ['status' => 'approved', 'scheduled_for' => '2026-12-16 11:00:00+00', 'external_post_id' => null];
        $this->assertSame(['action' => 'note', 'note' => 'ready_to_post'], Publishing::decide($post, null, false, [], $now));
        $this->assertSame('skip', Publishing::decide($post, null, false, ['ready_to_post'], $now)['action']);
        $this->assertSame('skip', Publishing::decide((object) array_merge((array) $post, ['status' => 'draft']), null, false, [], $now)['action']);
        $this->assertSame('skip', Publishing::decide((object) array_merge((array) $post, ['scheduled_for' => '2026-12-17 00:00:00+00']), null, false, [], $now)['action']);
        $this->assertSame('blocked: revoked', Publishing::decide($post, (object) ['status' => 'revoked'], true, [], $now)['note']);
        $this->assertSame('api', Publishing::decide($post, (object) ['status' => 'connected'], true, [], $now)['action']);
        $this->assertSame('note', Publishing::decide($post, (object) ['status' => 'connected'], false, [], $now)['action'], 'app not approved: download');
    }
}

