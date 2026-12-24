<?php

namespace App\Domains\Documentation\Services;

use App\Domains\Collections\Models\Collection;
use App\Domains\Documentation\Models\CollectionDocumentation;
use App\Domains\Environments\Models\Environment;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;

class DocumentationSeoService
{
    /**
     * Build SEO metadata and structured data for public documentation views.
     *
     * @param  iterable<int, array<string, mixed>>  $requests
     * @return array<string, mixed>
     */
    public function buildPublicViewerSeo(
        ?CollectionDocumentation $doc,
        ?Collection $collection,
        iterable $requests = [],
    ): array {
        $appName = (string) config('app.name', 'InstaRequest');

        if (! $doc || ! $collection) {
            $pageTitle = 'API Documentation Portal';
            $description = 'Browse published public API documentation, interactive endpoint references, code snippets, and OpenAPI specifications.';
            $canonical = url('/docs');

            return [
                'pageTitle' => $pageTitle,
                'fullTitle' => "{$pageTitle} - {$appName}",
                'description' => $description,
                'canonical' => $canonical,
                'robots' => 'noindex, follow',
                'ogType' => 'website',
                'ogTitle' => $pageTitle,
                'ogDescription' => $description,
                'ogUrl' => $canonical,
                'ogImage' => asset('og-image.png'),
                'twitterCard' => 'summary_large_image',
                'siteName' => $appName,
                'favicon' => null,
                'openApiUrl' => null,
                'jsonLdScript' => null,
            ];
        }

        $settings = is_array($doc->settings) ? $doc->settings : [];
        $version = trim((string) ($doc->version ?: '1.0.0'));
        $requestItems = collect($requests);
        $endpointCount = $requestItems->count();

        $customTitle = $this->cleanText($settings['seo_title'] ?? null);
        $pageTitle = $customTitle !== ''
            ? $customTitle
            : "{$collection->name} (v{$version}) - API Reference";
        $fullTitle = "{$pageTitle} - {$appName}";

        $description = $this->resolveDescription($doc, $collection, $endpointCount, $version);
        $canonical = url("/docs/{$collection->id}/{$doc->public_slug}");
        $openApiUrl = url("/docs/{$collection->id}/{$doc->public_slug}/openapi.json");
        $noindex = $this->isNoindex($settings);

        $robots = $noindex
            ? 'noindex, nofollow'
            : 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1';

        [$ogImage, $twitterCard] = $this->resolveSocialImage($settings);

        $favicon = ! empty($settings['favicon_path'])
            ? url('/storage/'.ltrim((string) $settings['favicon_path'], '/'))
            : null;

        $jsonLd = $this->buildJsonLd(
            doc: $doc,
            collection: $collection,
            pageTitle: $pageTitle,
            description: $description,
            canonical: $canonical,
            ogImage: $ogImage,
            appName: $appName,
            version: $version,
        );

        $jsonLdScript = json_encode(
            $jsonLd,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
        ) ?: null;

        return [
            'pageTitle' => $pageTitle,
            'fullTitle' => $fullTitle,
            'description' => $description,
            'canonical' => $canonical,
            'robots' => $robots,
            'ogType' => 'website',
            'ogTitle' => $pageTitle,
            'ogDescription' => $description,
            'ogUrl' => $canonical,
            'ogImage' => $ogImage,
            'twitterCard' => $twitterCard,
            'siteName' => $appName,
            'favicon' => $favicon,
            'openApiUrl' => $openApiUrl,
            'jsonLdScript' => $jsonLdScript,
        ];
    }

    /**
     * Build clean, semantic fallback HTML inside <noscript> for non-JS crawlers.
     *
     * @param  iterable<int, array<string, mixed>>  $requests
     * @param  iterable<int, array<string, mixed>>  $publicDocsList
     */
    public function buildPublicViewerCrawlerHtml(
        ?CollectionDocumentation $doc,
        ?Collection $collection,
        iterable $requests = [],
        ?Environment $environment = null,
        iterable $publicDocsList = [],
    ): string {
        $appName = (string) config('app.name', 'InstaRequest');

        if (! $doc || ! $collection) {
            return $this->buildEmptyCrawlerHtml($appName);
        }

        $version = trim((string) ($doc->version ?: '1.0.0'));
        $requestItems = collect($requests);
        $description = $this->resolveDescription($doc, $collection, $requestItems->count(), $version);
        $canonical = url("/docs/{$collection->id}/{$doc->public_slug}");
        $openApiUrl = url("/docs/{$collection->id}/{$doc->public_slug}/openapi.json");

        return $this->buildCrawlerHtml(
            doc: $doc,
            collection: $collection,
            description: $description,
            canonical: $canonical,
            openApiUrl: $openApiUrl,
            requestItems: $requestItems,
            environment: $environment,
            publicDocsList: collect($publicDocsList),
            version: $version,
        );
    }

    /**
     * Fetch all public, non-deleted, indexable collection documentations.
     *
     * @return SupportCollection<int, CollectionDocumentation>
     */
    public function getIndexablePublicDocs(): SupportCollection
    {
        return CollectionDocumentation::query()
            ->where('is_public', true)
            ->whereHas('collection')
            ->with('collection')
            ->orderByDesc('updated_at')
            ->get()
            ->filter(fn (CollectionDocumentation $doc): bool => ! $this->isNoindex($doc->settings ?? []))
            ->values();
    }

    /**
     * Resolve a short description for a public documentation entry.
     */
    public function resolveDescription(
        CollectionDocumentation $doc,
        Collection $collection,
        int $endpointCount,
        string $version,
    ): string {
        $settings = is_array($doc->settings) ? $doc->settings : [];
        $customDescription = $this->cleanText($settings['seo_description'] ?? null);

        if ($customDescription !== '') {
            return $this->truncateAtWord($customDescription, 160);
        }

        $collectionDescription = $this->cleanMarkdownText($collection->description);

        if (mb_strlen($collectionDescription) >= 20) {
            return $this->truncateAtWord($collectionDescription, 160);
        }

        $introExcerpt = $this->extractDescriptionFromIntro($doc->markdown_intro, $collection->name);

        if (mb_strlen($introExcerpt) >= 20) {
            return $this->truncateAtWord($introExcerpt, 160);
        }

        $endpointLabel = $endpointCount === 1 ? 'endpoint' : 'endpoints';

        return $this->truncateAtWord(
            "Explore {$collection->name} API documentation (v{$version}) with {$endpointCount} {$endpointLabel}, code snippets, and OpenAPI 3.0 specification.",
            160
        );
    }

    /**
     * Determine whether search engine indexing is disabled for a documentation record.
     *
     * @param  array<string, mixed>|mixed  $settings
     */
    public function isNoindex(mixed $settings): bool
    {
        if (! is_array($settings)) {
            return false;
        }

        return filter_var($settings['seo_noindex'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Sanitize and normalize documentation settings while preserving stored asset paths.
     *
     * @param  array<string, mixed>  $submittedSettings
     * @param  array<string, mixed>  $existingSettings
     * @return array<string, mixed>
     */
    public function sanitizeSettings(array $submittedSettings, array $existingSettings = []): array
    {
        $merged = array_merge($existingSettings, $submittedSettings);
        $clean = [];

        foreach (['logo_path', 'favicon_path', 'og_image_path'] as $assetKey) {
            $val = $this->cleanText($merged[$assetKey] ?? null);

            if ($val !== '') {
                $clean[$assetKey] = $val;
            }
        }

        $seoTitle = $this->cleanText($merged['seo_title'] ?? null);

        if ($seoTitle !== '') {
            $clean['seo_title'] = Str::limit($seoTitle, 160, '');
        }

        $seoDescription = $this->cleanText($merged['seo_description'] ?? null);

        if ($seoDescription !== '') {
            $clean['seo_description'] = Str::limit($seoDescription, 320, '');
        }

        if ($this->isNoindex($merged)) {
            $clean['seo_noindex'] = true;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{0: string, 1: string}
     */
    private function resolveSocialImage(array $settings): array
    {
        if (! empty($settings['og_image_path'])) {
            return [
                url('/storage/'.ltrim((string) $settings['og_image_path'], '/')),
                'summary_large_image',
            ];
        }

        if (! empty($settings['logo_path'])) {
            return [
                url('/storage/'.ltrim((string) $settings['logo_path'], '/')),
                'summary',
            ];
        }

        return [
            asset('og-image.png'),
            'summary_large_image',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildJsonLd(
        CollectionDocumentation $doc,
        Collection $collection,
        string $pageTitle,
        string $description,
        string $canonical,
        string $ogImage,
        string $appName,
        string $version,
    ): array {
        $webApiNode = [
            '@type' => 'WebAPI',
            '@id' => "{$canonical}#webapi",
            'name' => $collection->name,
            'description' => $description,
            'url' => $canonical,
            'documentation' => $canonical,
            'provider' => [
                '@type' => 'Organization',
                'name' => $appName,
                'url' => url('/'),
            ],
        ];

        $articleNode = [
            '@type' => 'TechArticle',
            '@id' => "{$canonical}#article",
            'headline' => $pageTitle,
            'description' => $description,
            'url' => $canonical,
            'version' => $version,
            'image' => $ogImage,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $canonical,
            ],
            'publisher' => [
                '@type' => 'Organization',
                'name' => $appName,
                'url' => url('/'),
            ],
            'about' => [
                '@id' => "{$canonical}#webapi",
            ],
        ];

        if ($doc->created_at) {
            $articleNode['datePublished'] = $doc->created_at->toAtomString();
        }

        if ($doc->updated_at) {
            $articleNode['dateModified'] = $doc->updated_at->toAtomString();
        }

        $breadcrumbNode = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => 'API Documentation',
                    'item' => url('/docs'),
                ],
                [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => $collection->name,
                    'item' => $canonical,
                ],
            ],
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $webApiNode,
                $articleNode,
                $breadcrumbNode,
            ],
        ];
    }

    /**
     * Build clean, semantic fallback HTML inside <noscript> for non-JS crawlers.
     *
     * @param  SupportCollection<int, array<string, mixed>>  $requestItems
     * @param  SupportCollection<int, array<string, mixed>>  $publicDocsList
     */
    private function buildCrawlerHtml(
        CollectionDocumentation $doc,
        Collection $collection,
        string $description,
        string $canonical,
        string $openApiUrl,
        SupportCollection $requestItems,
        ?Environment $environment,
        SupportCollection $publicDocsList,
        string $version,
    ): string {
        $envVariables = $environment?->variables
            ? collect($environment->variables)->filter(fn ($v): bool => $v->enabled !== false)->values()
            : collect();

        $parts = [];
        $parts[] = '<main>';
        $parts[] = '<nav aria-label="Breadcrumb"><a href="'.e(url('/docs')).'">API Documentation</a> / <a href="'.e($canonical).'">'.e($collection->name).'</a></nav>';
        $parts[] = '<header><h1>'.e($collection->name).' (v'.e($version).')</h1><p>'.e($description).'</p></header>';

        $introText = $this->cleanMarkdownText($doc->markdown_intro);

        if ($introText !== '') {
            $parts[] = '<section><h2>Overview</h2><p>'.e(Str::limit($introText, 1200)).'</p></section>';
        }

        $authText = $this->cleanMarkdownText($doc->auth_info);

        if ($authText !== '') {
            $parts[] = '<section><h2>Authentication</h2><p>'.e(Str::limit($authText, 800)).'</p></section>';
        }

        $parts[] = '<section><h2>API Endpoints ('.$requestItems->count().')</h2>';

        if ($requestItems->isNotEmpty()) {
            $parts[] = '<ul>';

            foreach ($requestItems as $req) {
                $method = strtoupper((string) ($req['method'] ?? 'GET'));
                $name = (string) ($req['name'] ?? 'Endpoint');
                $rawUrl = (string) ($req['url'] ?? '');
                $resolvedUrl = $this->substituteEnvVariables($rawUrl, $envVariables);
                $reqDesc = $this->cleanMarkdownText($req['description'] ?? null);
                $reqId = (string) ($req['id'] ?? '');

                $itemHtml = '<li>';
                $itemHtml .= '<article>';
                $itemHtml .= '<h3><a href="'.e($canonical.'#'.$reqId).'">'.e($method).' '.e($name).'</a></h3>';

                if ($resolvedUrl !== '') {
                    $itemHtml .= '<p><code>'.e($resolvedUrl).'</code></p>';
                }

                if ($reqDesc !== '') {
                    $itemHtml .= '<p>'.e(Str::limit($reqDesc, 400)).'</p>';
                }

                $itemHtml .= '</article>';
                $itemHtml .= '</li>';

                $parts[] = $itemHtml;
            }

            $parts[] = '</ul>';
        }

        $parts[] = '<p><a href="'.e($openApiUrl).'">Download OpenAPI 3.0 JSON Specification</a></p>';
        $parts[] = '</section>';

        if ($publicDocsList->count() > 1) {
            $parts[] = '<nav aria-label="Published API Collections"><h2>Other Published APIs</h2><ul>';

            foreach ($publicDocsList as $item) {
                $itemUrl = url("/docs/{$item['collection_id']}/{$item['public_slug']}");
                $itemName = (string) ($item['name'] ?? 'API');
                $itemVersion = (string) ($item['version'] ?? '1.0.0');
                $parts[] = '<li><a href="'.e($itemUrl).'">'.e($itemName).' (v'.e($itemVersion).')</a></li>';
            }

            $parts[] = '</ul></nav>';
        }

        $parts[] = '</main>';

        return implode("\n", $parts);
    }

    private function buildEmptyCrawlerHtml(string $appName): string
    {
        return '<main><h1>'.e($appName).' - API Documentation Portal</h1><p>No public API collections are currently published.</p></main>';
    }

    /**
     * @param  SupportCollection<int, mixed>  $envVariables
     */
    private function substituteEnvVariables(string $text, SupportCollection $envVariables): string
    {
        if ($text === '' || $envVariables->isEmpty()) {
            return $text;
        }

        $result = $text;

        foreach ($envVariables as $variable) {
            $key = (string) $variable->key;
            $val = ($variable->value !== null && $variable->value !== '')
                ? (string) $variable->value
                : "{{$key}}";
            $result = str_replace(["{{{$key}}}", "{{$key}}"], $val, $result);
        }

        return $result;
    }

    private function extractDescriptionFromIntro(?string $markdownIntro, string $collectionName): string
    {
        if (! $markdownIntro) {
            return '';
        }

        $lines = preg_split('/\r?\n/', trim($markdownIntro)) ?: [];

        // Skip leading H1 if there is meaningful body content beneath it
        if (count($lines) > 1 && preg_match('/^#\s+(.+)$/', $lines[0], $matches)) {
            $headingText = trim($matches[1]);
            $rest = trim(implode("\n", array_slice($lines, 1)));

            if ($rest !== '' && (stripos($headingText, $collectionName) !== false || stripos($headingText, 'API') !== false || stripos($headingText, 'Welcome') !== false)) {
                return $this->cleanMarkdownText($rest);
            }
        }

        return $this->cleanMarkdownText($markdownIntro);
    }

    public function cleanMarkdownText(?string $markdown): string
    {
        if (! $markdown) {
            return '';
        }

        $text = $markdown;
        // Remove fenced code blocks
        $text = preg_replace('/```[\s\S]*?```|~~~[\s\S]*?~~~/m', ' ', $text) ?? $text;
        // Replace markdown links [label](url) with label
        $text = preg_replace('/!?\[([^\]]*)\]\([^)]+\)/', '$1', $text) ?? $text;
        // Remove inline code backticks while preserving content
        $text = preg_replace('/`([^`]+)`/', '$1', $text) ?? $text;
        // Remove heading markers, blockquote markers, horizontal rules, emphasis, list markers
        $text = preg_replace('/^[ \t]*(?:#{1,6}\s+|>\s*|[-*_]{3,}\s*$|[-*+]\s+|\d+\.\s+)/m', '', $text) ?? $text;
        $text = str_replace(['**', '__', '*', '_', '|'], ' ', $text);
        $text = strip_tags($text);

        return $this->cleanText($text);
    }

    private function cleanText(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $trimmed = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        if (strtolower($trimmed) === 'null' || strtolower($trimmed) === 'undefined') {
            return '';
        }

        return $trimmed;
    }

    private function truncateAtWord(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        $slice = mb_substr($text, 0, $maxLength - 3);
        $lastSpace = mb_strrpos($slice, ' ');

        if ($lastSpace !== false && $lastSpace > (int) ($maxLength * 0.6)) {
            $slice = mb_substr($slice, 0, $lastSpace);
        }

        return rtrim($slice, " \t\n\r\0\x0B.,;:-").'...';
    }
}
