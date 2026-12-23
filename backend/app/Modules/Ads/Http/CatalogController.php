<?php

namespace App\Modules\Ads\Http;

use App\Models\Client;
use App\Modules\Ads\Models\Product;
use App\Modules\Ads\Support\CampaignAccess;
use App\Modules\Ads\Support\SiteProducts;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// catalog-import + the catalog/order settings the app used to write directly under RLS:
// members read products, owners/admins manage them (Supabase "Admins manage products").
class CatalogController
{
    private const PAGE_LIMIT = 2_500_000;

    private const IMAGE_LIMIT = 8_000_000;

    private const COPY_BUDGET = 80;

    private const IMAGES_PER_PRODUCT = 2;

    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    private function client(Request $request, string $id, bool $manage = false): Client
    {
        $client = Client::findOrFail($id);
        abort_unless($request->user()->canAccessClient($client), 403, 'Access denied');
        if ($manage) {
            CampaignAccess::agencyAdmin($request->user(), $client->agency_id, 'clients');
        }

        return $client;
    }

    /** Permanent signed link: img/video tags and WhatsApp cannot send a Bearer header, the signature is the authorization. */
    public static function fileUrl(string $path): string
    {
        return \Illuminate\Support\Facades\URL::signedRoute('ads.catalog.file', ['p' => $path]);
    }

    /** A product picture or video from the catalog form. Same permission as editing products. */
    public function upload(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client, true);
        $request->validate(['file' => 'required|file|max:51200|mimes:jpg,jpeg,png,webp,gif,mp4,mov,webm']);
        $f = $request->file('file');
        $path = $f->storeAs("catalog/{$c->id}", Str::uuid().'.'.strtolower($f->getClientOriginalExtension()), config('wob.media_disk'));

        return response()->json(['url' => self::fileUrl($path), 'isVideo' => str_starts_with((string) $f->getMimeType(), 'video/')], 201);
    }

    public function index(Request $request, string $client): JsonResponse
    {
        // Paged: ?page=1&per_page=100 (max 200). `products` stays the plain list the app reads; `total` tells it when to ask for more.
        $per = min(200, max(1, (int) $request->query('per_page', 100)));
        $q = Product::where('client_id', $this->client($request, $client)->id);

        return response()->json(['products' => (clone $q)->orderByDesc('created_at')->forPage(max(1, (int) $request->query('page', 1)), $per)->get(), 'total' => $q->count()]);
    }

    private function rules(): array
    {
        return ['name' => 'required|string|max:200', 'description' => 'nullable|string|max:5000', 'price' => 'nullable|numeric|min:0|max:9999999999',
            'currency' => 'nullable|string|size:3', 'in_stock' => 'boolean', 'images' => 'array', 'images.*' => 'string|max:2000', 'videos' => 'array', 'videos.*' => 'string|max:2000'];
    }

    public function store(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client, true);

        return response()->json(['product' => Product::create(['client_id' => $c->id] + $request->validate($this->rules()))], 201);
    }

    public function update(Request $request, string $client, string $product): JsonResponse
    {
        $c = $this->client($request, $client, true);
        $p = Product::where('client_id', $c->id)->findOrFail($product);
        $p->update($request->validate(array_map(fn ($r) => is_string($r) ? 'sometimes|'.$r : $r, $this->rules())));

        return response()->json(['product' => $p->fresh()]);
    }

    public function destroy(Request $request, string $client, string $product): JsonResponse
    {
        Product::where('client_id', $this->client($request, $client, true)->id)->findOrFail($product)->delete();

        return response()->json(['deleted' => true]);
    }

    public function showOrderSettings(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client);

        return response()->json(['settings' => (array) DB::table('clients')->where('id', $c->id)->first(['order_marker', 'delivery_marker', 'return_marker', 'purchase_trigger', 'default_order_value', 'default_order_currency'])]);
    }

    /** Order-confirmation / delivery / return phrases and the fallback order value (clients columns). */
    public function orderSettings(Request $request, string $client): JsonResponse
    {
        $c = $this->client($request, $client, true);
        $d = $request->validate([
            'order_marker' => 'string|max:200', 'delivery_marker' => 'string|max:200', 'return_marker' => 'string|max:200',
            'purchase_trigger' => 'in:confirmation,delivery', 'default_order_value' => 'nullable|numeric|gt:0|lt:1000000000',
            'default_order_currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
        ]);
        if ($d) {
            DB::table('clients')->where('id', $c->id)->update($d + ['updated_at' => now()]);
        }

        return response()->json(['settings' => (array) DB::table('clients')->where('id', $c->id)->first(['order_marker', 'delivery_marker', 'return_marker', 'purchase_trigger', 'default_order_value', 'default_order_currency'])]);
    }

    /** GET with a size cap and manual redirects, so a redirect can never lead somewhere unsafe. Null on any failure. */
    private function fetch(string $url, int $limit, string $accept, int $timeout = 8): ?array
    {
        $current = $url;
        for ($hop = 0; $hop < 4; $hop++) {
            $u = SiteProducts::safeUrl($current);
            if (! $u) {
                throw new \DomainException('blocked');
            }
            try {
                $res = Http::withOptions(['allow_redirects' => false])->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; WOBCatalogImport/1.0)', 'Accept' => $accept])->timeout($timeout)->get($u['href']);
            } catch (\Throwable) {
                return null;
            }
            if ($res->status() >= 300 && $res->status() < 400) {
                $next = $res->header('Location');
                if (! $next) {
                    return null;
                }
                $current = preg_match('#^https?://#i', $next) ? $next : $u['origin'].'/'.ltrim($next, '/');

                continue;
            }
            if (! $res->ok() || strlen($res->body()) > $limit) {
                return null;
            }

            return ['body' => $res->body(), 'type' => $res->header('Content-Type'), 'url' => $u['href']];
        }

        return null;
    }

    private function json(?array $r): mixed
    {
        return $r ? json_decode($r['body'], true) : null;
    }

    private function readProducts(array $site): array
    {
        $origin = $site['origin'];
        $shopify = $this->json($this->fetch("{$origin}/products.json?limit=250", self::PAGE_LIMIT, 'application/json'));
        if (! empty($shopify['products'])) {
            $shop = $this->json($this->fetch("{$origin}/meta.json", 200_000, 'application/json'));
            $products = SiteProducts::parseShopify($shopify, $origin, is_string($shop['currency'] ?? null) ? $shop['currency'] : null);
            if ($products) {
                return ['source' => 'shopify', 'products' => $products];
            }
        }
        $woo = SiteProducts::parseWoo($this->json($this->fetch("{$origin}/wp-json/wc/store/v1/products?per_page=100", self::PAGE_LIMIT, 'application/json')), $origin);
        if ($woo) {
            return ['source' => 'woocommerce', 'products' => $woo];
        }
        // Any other site: product data in the page itself, then in the product pages the sitemap points to.
        $page = $this->fetch($site['href'], self::PAGE_LIMIT, 'text/html');
        $html = $page['body'] ?? '';
        $found = [...SiteProducts::parseJsonLd($html, $site['href']), ...SiteProducts::parseMeta($html, $site['href'])];
        $locs = SiteProducts::sitemapLocs($this->fetch("{$origin}/sitemap.xml", self::PAGE_LIMIT, 'application/xml,text/xml')['body'] ?? '');
        if ($locs['index']) {
            $subs = array_slice([...array_filter($locs['locs'], fn ($l) => preg_match('/product/i', $l)), ...$locs['locs']], 0, 2);
            $all = [];
            foreach ($subs as $s) {
                array_push($all, ...SiteProducts::sitemapLocs($this->fetch($s, self::PAGE_LIMIT, 'application/xml')['body'] ?? '')['locs']);
            }
            $locs = ['locs' => $all, 'index' => false];
        }
        $pages = [];
        foreach (array_filter(SiteProducts::productLinks($locs['locs'], $site['host'], 30), fn ($l) => $l !== ($page['url'] ?? null)) as $l) {
            $h = $this->fetch($l, self::PAGE_LIMIT, 'text/html', 6)['body'] ?? '';
            $items = SiteProducts::parseJsonLd($h, $l);
            array_push($pages, ...($items ?: SiteProducts::parseMeta($h, $l)));
        }
        $products = array_slice(SiteProducts::dedupe([...$found, ...$pages]), 0, SiteProducts::MAX_PRODUCTS);

        return ['source' => $products ? 'website' : 'none', 'products' => $products];
    }

    /** Imports a business's products from its website. Owners/admins only (same rule as adding a product by hand). */
    public function import(Request $request): JsonResponse
    {
        try {
            $client = $this->client($request, (string) $request->input('clientId'), true);
            $site = is_string($request->input('url')) ? SiteProducts::safeUrl($request->input('url')) : null;
            if (! $site) {
                return response()->json(['error' => 'Enter your website address, for example myshop.com', 'code' => 'bad_url'], 400);
            }
            try {
                $result = $this->readProducts($site);
            } catch (\DomainException) {
                return response()->json(['error' => "That address can't be imported", 'code' => 'bad_url'], 400);
            }
            if (! $result['products']) {
                return response()->json(['error' => 'No products were found on that website', 'code' => 'none_found'], 404);
            }
            $have = Product::where('client_id', $client->id)->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->all();
            $fresh = array_values(array_filter($result['products'], fn ($p) => ! in_array(mb_strtolower($p['name']), $have, true)));

            $started = time();
            $imported = 0;
            foreach ($fresh as $p) {
                $images = [];
                foreach (array_slice($p['images'], 0, self::IMAGES_PER_PRODUCT) as $src) {
                    $kept = $src; // the website's own address if copying is not possible
                    if (time() - $started < self::COPY_BUDGET) {
                        try {
                            $img = $this->fetch($src, self::IMAGE_LIMIT, 'image/*');
                            $ext = self::EXT[strtolower(trim(explode(';', (string) ($img['type'] ?? ''))[0]))] ?? null;
                            if ($img && $ext) {
                                $path = "catalog/{$client->id}/".Str::uuid().".{$ext}";
                                Storage::disk(config('wob.media_disk'))->put($path, $img['body']);
                                $kept = self::fileUrl($path);
                            }
                        } catch (\Throwable) {
                            // keep the website's address
                        }
                    }
                    $images[] = $kept;
                }
                Product::create(['client_id' => $client->id, 'name' => $p['name'], 'description' => $p['description'], 'price' => $p['price'],
                    'currency' => $p['currency'] ?? 'USD', 'in_stock' => $p['inStock'], 'images' => $images, 'videos' => []]);
                $imported++;
            }

            return response()->json(['success' => true, 'source' => $result['source'], 'found' => count($result['products']), 'imported' => $imported, 'skipped' => count($result['products']) - count($fresh)]);
        } catch (QueryException $e) {
            report($e);

            return response()->json(['error' => 'Could not save the products'], 403);
        }
    }
}
