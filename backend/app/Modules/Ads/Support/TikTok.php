<?php

namespace App\Modules\Ads\Support;

use Illuminate\Support\Facades\Http;

// The one way to call TikTok's Business API: GET with query params, POST with a JSON body, 20 s timeout,
// the {code, message, data} envelope unwrapped (call) or returned as is (raw).
class TikTok
{
    public const API = 'https://business-api.tiktok.com/open_api/v1.3';

    /** Envelope as TikTok sent it ({code, message, data}); never throws on a TikTok error code. */
    public static function raw(string $path, string $token, array $params = [], ?array $body = null): array
    {
        $req = Http::withHeaders(['Access-Token' => $token])->timeout(20)->acceptJson();
        $url = self::API.'/'.ltrim($path, '/');
        $res = $body === null ? $req->get($url, $params) : $req->post($url.($params ? '?'.http_build_query($params) : ''), $body);
        $json = $res->json();
        RateLimited::guard($res->status(), is_array($json) ? (string) ($json['message'] ?? '') : null, null, $res->header('Retry-After'));

        return is_array($json) ? $json : ['code' => -1, 'message' => "Unreadable response ({$res->status()})"];
    }

    /** Unwrapped data; throws TikTokApiError with TikTok's message. Array params are JSON-encoded in the query. */
    public static function call(string $path, string $token, array $params = [], ?array $body = null): array
    {
        $params = array_map(fn ($v) => is_string($v) || is_int($v) ? (string) $v : json_encode($v), $params);
        $r = self::raw($path, $token, $params, $body);
        if (($r['code'] ?? -1) !== 0) {
            throw new TikTokApiError($path, (int) ($r['code'] ?? -1), (string) ($r['message'] ?? 'Unknown error'));
        }

        return is_array($r['data'] ?? null) ? $r['data'] : [];
    }

    /** Multipart upload (audience files). */
    public static function upload(string $path, string $token, array $fields, string $field, string $contents, string $name): array
    {
        $res = Http::withHeaders(['Access-Token' => $token])->timeout(30)->attach($field, $contents, $name)
            ->post(self::API.'/'.$path, $fields);
        $j = $res->json() ?: ['code' => -1, 'message' => "Unreadable response ({$res->status()})"];
        RateLimited::guard($res->status(), (string) ($j['message'] ?? ''), null, $res->header('Retry-After'));
        if (($j['code'] ?? -1) !== 0) {
            throw new TikTokApiError($path, (int) ($j['code'] ?? -1), (string) ($j['message'] ?? 'Upload failed'));
        }

        return $j['data'] ?? [];
    }
}
