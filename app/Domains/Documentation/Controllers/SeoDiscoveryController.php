<?php

namespace App\Domains\Documentation\Controllers;

use App\Domains\Documentation\Models\CollectionDocumentation;
use App\Domains\Documentation\Services\DocumentationSeoService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

class SeoDiscoveryController extends Controller
{
    public function __construct(private readonly DocumentationSeoService $seoService) {}

    /**
     * Serve dynamic XML sitemap containing indexable public API documentation URLs.
     */
    public function sitemap(): Response
    {
        $docs = $this->seoService->getIndexablePublicDocs();

        $urlsXml = $docs->map(function (CollectionDocumentation $doc): string {
            $loc = htmlspecialchars(url("/docs/{$doc->collection_id}/{$doc->public_slug}"), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lastmod = $doc->updated_at
                ? "\n    <lastmod>".$doc->updated_at->toAtomString().'</lastmod>'
                : '';

            return "  <url>\n    <loc>{$loc}</loc>{$lastmod}\n  </url>";
        })->implode("\n");

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            ."<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            .($urlsXml !== '' ? "{$urlsXml}\n" : '')
            ."</urlset>\n";

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    /**
     * Serve dynamic robots.txt with public docs allowance and absolute Sitemap URL.
     */
    public function robots(): Response
    {
        $lines = [
            'User-agent: *',
            'Allow: /docs',
            'Allow: /sitemap.xml',
            'Allow: /llms.txt',
            'Disallow: /dashboard',
            'Disallow: /collections',
            'Disallow: /environments',
            'Disallow: /history',
            'Disallow: /documentation',
            'Disallow: /members',
            'Disallow: /settings',
            'Disallow: /teams',
            'Disallow: /import',
            'Disallow: /export',
            'Disallow: /requests',
            'Disallow: /api/',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            '',
            'Sitemap: '.url('/sitemap.xml'),
            '',
        ];

        return response(implode("\n", $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    /**
     * Serve llms.txt listing published public API documentation and OpenAPI spec URLs for AI systems.
     */
    public function llmsTxt(): Response
    {
        $appName = (string) config('app.name', 'InstaRequest');
        $docs = $this->seoService->getIndexablePublicDocs();

        $lines = [
            "# {$appName} API Documentation",
            '',
            '> Published public API documentation portals, endpoint references, and OpenAPI 3.0 specifications.',
            '',
            '## Public APIs',
            '',
        ];

        if ($docs->isEmpty()) {
            $lines[] = '- No public API documentation collections are currently published.';
        } else {
            foreach ($docs as $doc) {
                $collection = $doc->collection;
                $version = trim((string) ($doc->version ?: '1.0.0'));
                $endpointCount = $collection->requests()->count();
                $description = $this->seoService->resolveDescription($doc, $collection, $endpointCount, $version);
                $publicUrl = url("/docs/{$doc->collection_id}/{$doc->public_slug}");
                $openApiUrl = url("/docs/{$doc->collection_id}/{$doc->public_slug}/openapi.json");

                $lines[] = "- [{$collection->name} (v{$version})]({$publicUrl}): {$description} ([OpenAPI 3.0 JSON]({$openApiUrl}))";
            }
        }

        $lines[] = '';

        return response(implode("\n", $lines), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
