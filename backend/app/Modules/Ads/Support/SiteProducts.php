<?php

namespace App\Modules\Ads\Support;

// Reads a business's products from its own website: Shopify (/products.json), WooCommerce store API, or schema.org /
// Open Graph markup on the pages. Pure (no network); catalog import does the fetching.
class SiteProducts
{
    public const MAX_PRODUCTS = 60;

    private const MAX_IMAGES = 4;

    private const ENTITIES = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => ' ', '#39' => "'"];

    private static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }

    private static function arr(mixed $v): array
    {
        return $v === null ? [] : (is_array($v) && array_is_list($v) ? $v : [$v]);
    }

    /**
     * The address a person typed, if it is safe for a server to fetch: web pages only, a public-looking host name,
     * no login in the address, normal ports. Blocks internal names and raw IP addresses (each redirect is re-checked).
     */
    public static function safeUrl(string $input): ?array
    {
        $text = trim($input);
        if ($text === '') {
            return null;
        }
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $text)) {
            $text = "https://{$text}";
        }
        $u = parse_url($text);
        if (! $u || empty($u['host']) || ! in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }
        if (isset($u['user']) || isset($u['pass'])) {
            return null;
        }
        if (isset($u['port']) && ! in_array($u['port'], [80, 443], true)) {
            return null;
        }
        $host = strtolower($u['host']);
        if (! str_contains($host, '.') || str_ends_with($host, '.')) {
            return null;
        }
        if (preg_match('/^[\d.]+$/', $host) || str_contains($host, ':') || str_starts_with($host, '[')) {
            return null; // IP addresses
        }
        if (preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|test|invalid|example)$/', $host)) {
            return null;
        }
        $u['scheme'] = strtolower($u['scheme']);
        $u['host'] = $host;
        $u['href'] = $text;
        $u['origin'] = $u['scheme'].'://'.$host.(isset($u['port']) ? ":{$u['port']}" : '');

        return $u;
    }

    /** Plain text from a product's HTML description. */
    public static function stripHtml(string $html, int $max = 600): string
    {
        $s = preg_replace('#<(script|style)[\s\S]*?</\1>#i', ' ', $html);
        $s = preg_replace('#<br\s*/?>|</(p|div|li|h\d)>#i', "\n", $s);
        $s = preg_replace('/<[^>]*>/', ' ', $s);
        $s = preg_replace_callback('/&(#?\w+);/', fn ($m) => self::ENTITIES[$m[1]] ?? $m[0], $s);
        $s = preg_replace('/[ \t]+/', ' ', $s);
        $s = preg_replace('/\s*\n\s*/', "\n", $s);

        return mb_substr(trim($s), 0, $max);
    }

    private static function absolute(string $href, string $base): ?string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $b = parse_url($base);
        if (! $b || empty($b['host'])) {
            return null;
        }
        $origin = ($b['scheme'] ?? 'https').'://'.$b['host'].(isset($b['port']) ? ":{$b['port']}" : '');
        if (str_starts_with($href, '//')) {
            return ($b['scheme'] ?? 'https').":{$href}";
        }
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return null;
        }

        return $origin.rtrim(dirname($b['path'] ?? '/'), '/').'/'.$href;
    }

    private static function money(mixed $v): ?float
    {
        if (is_string($v)) {
            $v = str_replace(',', '', trim($v));
        }
        if ($v === null || $v === '' || ! is_numeric($v) || $v < 0) {
            return null; // "" must not read as a free product
        }

        return round((float) $v, 2);
    }

    private static function finish(array $p, string $base): ?array
    {
        $name = trim(mb_substr($p['name'], 0, 200));
        if ($name === '') {
            return null;
        }
        $images = array_slice(array_values(array_unique(array_filter(array_map(fn ($i) => self::absolute($i, $base), $p['images'] ?? [])))), 0, self::MAX_IMAGES);

        return [
            'name' => $name, 'description' => ! empty($p['description']) ? $p['description'] : null, 'price' => $p['price'] ?? null,
            'currency' => ! empty($p['currency']) && preg_match('/^[A-Za-z]{3}$/', $p['currency']) ? strtoupper($p['currency']) : null,
            'inStock' => $p['inStock'] ?? true, 'images' => $images, 'url' => ! empty($p['url']) ? self::absolute($p['url'], $base) : null,
        ];
    }

    private static function compact(array $list): array
    {
        return array_slice(array_values(array_filter($list)), 0, self::MAX_PRODUCTS);
    }

    /** Shopify /products.json. Prices there are plain decimals; the shop's currency comes separately (meta.json). */
    public static function parseShopify(mixed $data, string $origin, ?string $currency = null): array
    {
        $list = is_array($data) ? ($data['products'] ?? null) : null;
        if (! is_array($list)) {
            return [];
        }

        return self::compact(array_map(function ($p) use ($origin, $currency) {
            $variants = self::arr($p['variants'] ?? []);
            $prices = array_values(array_filter(array_map(fn ($v) => self::money($v['price'] ?? null), $variants), fn ($n) => $n !== null && $n > 0));

            return self::finish([
                'name' => self::str($p['title'] ?? null), 'description' => self::stripHtml(self::str($p['body_html'] ?? null)),
                'price' => $prices ? min($prices) : null, 'currency' => $currency,
                'inStock' => ! $variants || (bool) array_filter($variants, fn ($v) => ($v['available'] ?? null) !== false),
                'images' => array_map(fn ($i) => self::str($i['src'] ?? null), self::arr($p['images'] ?? [])),
                'url' => ! empty($p['handle']) ? '/products/'.self::str($p['handle']) : null,
            ], $origin);
        }, $list));
    }

    /** WooCommerce Store API. Prices are in minor units ("1250" with 2 decimals = 12.50). */
    public static function parseWoo(mixed $data, string $origin): array
    {
        if (! is_array($data) || ! array_is_list($data)) {
            return [];
        }

        return self::compact(array_map(function ($p) use ($origin) {
            $prices = $p['prices'] ?? [];
            $minor = is_numeric($prices['currency_minor_unit'] ?? null) ? (int) $prices['currency_minor_unit'] : 2;
            $cents = self::money($prices['price'] ?? null);

            return self::finish([
                'name' => self::stripHtml(self::str($p['name'] ?? null), 200),
                'description' => self::stripHtml(self::str($p['short_description'] ?? null) ?: self::str($p['description'] ?? null)),
                'price' => $cents === null ? null : round($cents / 10 ** $minor, 2), 'currency' => self::str($prices['currency_code'] ?? null),
                'inStock' => ($p['is_in_stock'] ?? true) !== false, 'images' => array_map(fn ($i) => self::str($i['src'] ?? null), self::arr($p['images'] ?? [])),
                'url' => self::str($p['permalink'] ?? null),
            ], $origin);
        }, $data));
    }

    private static function collect(mixed $node, array &$found, int $depth = 0): void
    {
        if (! is_array($node) || $depth > 6) {
            return;
        }
        if (array_is_list($node)) {
            foreach ($node as $n) {
                self::collect($n, $found, $depth + 1);
            }

            return;
        }
        if (in_array('Product', array_map('strval', self::arr($node['@type'] ?? [])), true)) {
            $found[] = $node;
        }
        foreach (['@graph', 'itemListElement', 'item', 'mainEntity', 'hasVariant'] as $k) {
            self::collect($node[$k] ?? null, $found, $depth + 1);
        }
    }

    private static function offer(mixed $offers): array
    {
        $flat = [];
        foreach (self::arr($offers) as $o) {
            if (is_array($o) && ! empty($o['offers'])) {
                array_push($flat, ...self::arr($o['offers']));
            } else {
                $flat[] = $o;
            }
        }
        $priced = array_values(array_filter($flat, fn ($o) => is_array($o) && self::money($o['price'] ?? $o['lowPrice'] ?? null) !== null));
        $first = $priced[0] ?? ($flat[0] ?? null);
        $stock = array_values(array_filter(array_map(fn ($o) => self::str($o['availability'] ?? null), $flat)));

        return [
            'price' => is_array($first) ? self::money($first['price'] ?? $first['lowPrice'] ?? null) : null,
            'currency' => is_array($first) ? self::str($first['priceCurrency'] ?? null) : '',
            'inStock' => ! $stock || (bool) array_filter($stock, fn ($a) => ! preg_match('/OutOfStock|SoldOut|Discontinued/i', $a)),
        ];
    }

    /** schema.org Product data embedded in a page. */
    public static function parseJsonLd(string $html, string $pageUrl): array
    {
        $found = [];
        preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>([\s\S]*?)</script>#i', $html, $m);
        foreach ($m[1] as $block) {
            self::collect(json_decode(trim($block), true), $found);
        }

        return self::compact(array_map(function ($p) use ($pageUrl) {
            $offer = self::offer($p['offers'] ?? null);
            $img = array_map(fn ($i) => is_string($i) ? $i : self::str($i['url'] ?? null), self::arr($p['image'] ?? null));

            return self::finish([
                'name' => self::stripHtml(self::str($p['name'] ?? null), 200), 'description' => self::stripHtml(self::str($p['description'] ?? null)),
                'price' => $offer['price'], 'currency' => $offer['currency'], 'inStock' => $offer['inStock'], 'images' => $img,
                'url' => self::str($p['url'] ?? null) ?: $pageUrl,
            ], $pageUrl);
        }, $found));
    }

    private static function meta(string $html, string $prop): string
    {
        if (! preg_match('/<meta[^>]+(?:property|name)=["\']'.preg_quote($prop, '/').'["\'][^>]*>/i', $html, $tag)) {
            return '';
        }

        return preg_match('/content=["\']([^"\']*)["\']/i', $tag[0], $c) ? trim($c[1]) : '';
    }

    /** Open Graph product tags, for pages with no JSON-LD. Needs a price, so ordinary pages are not mistaken for products. */
    public static function parseMeta(string $html, string $pageUrl): array
    {
        $price = self::money(self::meta($html, 'product:price:amount') ?: self::meta($html, 'og:price:amount'));
        $name = self::meta($html, 'og:title');
        if ($price === null || $name === '') {
            return [];
        }
        $p = self::finish([
            'name' => self::stripHtml($name, 200), 'description' => self::stripHtml(self::meta($html, 'og:description')), 'price' => $price,
            'currency' => self::meta($html, 'product:price:currency') ?: self::meta($html, 'og:price:currency'),
            'images' => array_filter([self::meta($html, 'og:image')]), 'url' => $pageUrl,
        ], $pageUrl);

        return $p ? [$p] : [];
    }

    /** <loc> entries of a sitemap, and whether it is an index of other sitemaps. */
    public static function sitemapLocs(string $xml): array
    {
        preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)\s*(?:\]\]>)?\s*</loc>#i', $xml, $m);

        return ['locs' => $m[1], 'index' => (bool) preg_match('/<sitemapindex/i', $xml)];
    }

    /** Page addresses that look like product pages, on the same site, at most $limit. */
    public static function productLinks(array $locs, string $host, int $limit): array
    {
        $out = [];
        $bare = fn ($h) => preg_replace('/^www\./', '', $h);
        foreach ($locs as $loc) {
            $u = self::safeUrl($loc);
            if (! $u || $bare($u['host']) !== $bare($host)) {
                continue;
            }
            $path = $u['path'] ?? '';
            if (preg_match('#/(products?|shop|item|items|p|store|catalog|collections/[^/]+/products)/[^/?\#]+#i', $path) && ! preg_match('/\.(jpe?g|png|webp|gif|pdf)$/i', $path)) {
                $out[] = $u['href'];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Same product found twice counts once. */
    public static function dedupe(array $products): array
    {
        $seen = [];
        $out = [];
        foreach ($products as $p) {
            $k = mb_strtolower($p['name']);
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $p;
            }
        }

        return $out;
    }
}
