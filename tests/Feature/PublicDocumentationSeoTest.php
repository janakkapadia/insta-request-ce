<?php

use App\Domains\Collections\Models\Collection;
use App\Domains\Documentation\Models\CollectionDocumentation;
use App\Domains\Environments\Models\Environment;
use App\Domains\Environments\Models\EnvironmentVariable;
use App\Domains\Requests\Models\Request as ApiRequest;
use App\Domains\Teams\Models\Team;
use App\Enums\TeamRole;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function createDocumentationTeamOwner(): array
{
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $owner->switchTeam($team);

    return [$owner, $team];
}

test('public documentation url renders dynamic seo metadata, canonical, json-ld, and noscript crawler content', function () {
    config(['inertia.ssr.enabled' => false]);

    [, $team] = createDocumentationTeamOwner();

    $collection = Collection::create([
        'team_id' => $team->id,
        'name' => 'Payments API',
        'description' => 'Process global card payments, manage subscriptions, and verify webhook signatures securely.',
    ]);

    $environment = Environment::create([
        'team_id' => $team->id,
        'name' => 'Production',
    ]);

    EnvironmentVariable::create([
        'environment_id' => $environment->id,
        'key' => 'baseUrl',
        'value' => 'https://api.payments.example.com',
        'enabled' => true,
    ]);

    CollectionDocumentation::create([
        'collection_id' => $collection->id,
        'team_id' => $team->id,
        'environment_id' => $environment->id,
        'is_public' => true,
        'public_slug' => 'payments-api',
        'version' => '2.1.0',
        'markdown_intro' => "# Payments Overview\nAccept payments globally.",
        'auth_info' => 'Use `Bearer <token>` in the Authorization header.',
    ]);

    ApiRequest::create([
        'collection_id' => $collection->id,
        'name' => 'Create Charge',
        'description' => 'Creates a new payment charge <script>alert(1)</script>.',
        'method' => 'POST',
        'url' => '{{baseUrl}}/v1/charges',
    ]);

    $canonicalUrl = url("/docs/{$collection->id}/payments-api");
    $openApiUrl = url("/docs/{$collection->id}/payments-api/openapi.json");
    $appName = config('app.name', 'InstaRequest');

    $response = $this->get("/docs/{$collection->id}/payments-api?utm_source=google");
    $response->assertOk();

    $html = $response->getContent();

    // Exact title, no generic description leakage, single og:image
    expect($html)->toContain("<title data-inertia=\"\">Payments API (v2.1.0) - API Reference - {$appName}</title>");
    expect($html)->not->toContain('A powerful, modern API development environment designed to streamline building');
    expect(substr_count($html, 'property="og:image"'))->toBe(1);

    // Description, robots, canonical, OpenGraph, Twitter, OpenAPI discovery
    expect($html)->toContain('name="description" content="Process global card payments, manage subscriptions, and verify webhook signatures securely."');
    expect($html)->toContain('name="robots" content="index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1"');
    expect($html)->toContain("rel=\"canonical\" href=\"{$canonicalUrl}\"");
    expect($html)->toContain('property="og:title" content="Payments API (v2.1.0) - API Reference"');
    expect($html)->toContain("property=\"og:url\" content=\"{$canonicalUrl}\"");
    expect($html)->toContain('name="twitter:card" content="summary_large_image"');
    expect($html)->toContain("rel=\"alternate\" type=\"application/openapi+json\" href=\"{$openApiUrl}\"");

    // JSON-LD structured data
    expect($html)->toContain('<script data-inertia="jsonld" type="application/ld+json">');
    preg_match('/<script data-inertia="jsonld" type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);
    expect($matches)->toHaveCount(2);
    $jsonLd = json_decode($matches[1], true);
    expect($jsonLd['@context'])->toBe('https://schema.org');
    expect(collect($jsonLd['@graph'])->pluck('@type')->all())->toBe(['WebAPI', 'TechArticle', 'BreadcrumbList']);
    expect($jsonLd['@graph'][0]['name'])->toBe('Payments API');
    expect($jsonLd['@graph'][1]['version'])->toBe('2.1.0');

    // Noscript crawler fallback contains substituted endpoint URL and escapes HTML safely
    expect($html)->toContain('<noscript>');
    expect($html)->toContain('POST Create Charge');
    expect($html)->toContain('https://api.payments.example.com/v1/charges');
    expect($html)->not->toContain('<script>alert(1)</script>');
    expect($html)->toContain("href=\"{$openApiUrl}\"");

    // Inertia props also contain SEO payload
    $response->assertInertia(fn ($page) => $page
        ->component('Documentation/PublicViewer')
        ->where('seo.canonical', $canonicalUrl)
        ->where('seo.pageTitle', 'Payments API (v2.1.0) - API Reference')
        ->where('seo.openApiUrl', $openApiUrl)
    );
});

test('public docs index canonicalizes to active collection url and marks empty portal noindex', function () {
    config(['inertia.ssr.enabled' => false]);

    // Empty portal state
    $emptyResponse = $this->get('/docs');
    $emptyResponse->assertOk();
    $emptyHtml = $emptyResponse->getContent();
    expect($emptyHtml)->toContain('name="robots" content="noindex, follow"');
    expect($emptyHtml)->toContain('rel="canonical" href="'.url('/docs').'"');

    [, $team] = createDocumentationTeamOwner();

    $collection = Collection::create([
        'team_id' => $team->id,
        'name' => 'Orders API',
    ]);

    CollectionDocumentation::create([
        'collection_id' => $collection->id,
        'team_id' => $team->id,
        'is_public' => true,
        'public_slug' => 'orders-api',
        'version' => '1.0.0',
        'markdown_intro' => "# Orders API\nManage customer orders, fulfillment status, and shipping labels programmatically.",
    ]);

    $canonicalUrl = url("/docs/{$collection->id}/orders-api");

    $response = $this->get('/docs');
    $response->assertOk();
    $html = $response->getContent();

    expect($html)->toContain("rel=\"canonical\" href=\"{$canonicalUrl}\"");
    expect($html)->toContain('Manage customer orders, fulfillment status, and shipping labels programmatically.');
});

test('custom seo settings, og image, favicon, and noindex can be saved and reflected on public docs', function () {
    config(['inertia.ssr.enabled' => false]);
    Storage::fake('public');

    [$owner, $team] = createDocumentationTeamOwner();

    $collection = Collection::create([
        'team_id' => $team->id,
        'name' => 'Billing API',
        'description' => 'Default collection description that should be overridden.',
    ]);

    $ogImage = UploadedFile::fake()->image('social-card.png', 1200, 630);
    $favicon = UploadedFile::fake()->image('favicon.png', 32, 32);

    $this->actingAs($owner)
        ->post("/documentation/collection/{$collection->id}", [
            'is_public' => true,
            'public_slug' => 'billing-v3',
            'version' => '3.0.0',
            'og_image' => $ogImage,
            'favicon' => $favicon,
            'settings' => [
                'seo_title' => 'Acme Billing REST API Docs',
                'seo_description' => 'Custom SEO meta description for Acme Billing REST API developers.',
                'seo_noindex' => '1',
            ],
        ])
        ->assertRedirect();

    $doc = CollectionDocumentation::where('collection_id', $collection->id)->firstOrFail();
    expect($doc->settings['seo_title'])->toBe('Acme Billing REST API Docs');
    expect($doc->settings['seo_description'])->toBe('Custom SEO meta description for Acme Billing REST API developers.');
    expect($doc->settings['seo_noindex'])->toBeTrue();
    expect($doc->settings['og_image_path'])->not->toBeEmpty();
    expect($doc->settings['favicon_path'])->not->toBeEmpty();

    Storage::disk('public')->assertExists($doc->settings['og_image_path']);
    Storage::disk('public')->assertExists($doc->settings['favicon_path']);

    $appName = config('app.name', 'InstaRequest');
    $publicHtml = $this->get("/docs/{$collection->id}/billing-v3")->assertOk()->getContent();
    expect($publicHtml)->toContain("<title data-inertia=\"\">Acme Billing REST API Docs - {$appName}</title>");
    expect($publicHtml)->toContain('name="description" content="Custom SEO meta description for Acme Billing REST API developers."');
    expect($publicHtml)->toContain('name="robots" content="noindex, nofollow"');
    expect($publicHtml)->toContain('/storage/'.$doc->settings['og_image_path']);
    expect($publicHtml)->toContain('rel="icon" href="'.url('/storage/'.$doc->settings['favicon_path']).'"');

    // Removing OG image and turning indexing back on
    $oldOgPath = $doc->settings['og_image_path'];
    $this->actingAs($owner)
        ->post("/documentation/collection/{$collection->id}", [
            'is_public' => true,
            'public_slug' => 'billing-v3',
            'version' => '3.0.0',
            'remove_og_image' => '1',
            'settings' => [
                'seo_title' => '',
                'seo_description' => '',
                'seo_noindex' => '0',
            ],
        ])
        ->assertRedirect();

    $doc->refresh();
    Storage::disk('public')->assertMissing($oldOgPath);
    expect($doc->settings)->not->toHaveKey('og_image_path');
    expect($doc->settings)->not->toHaveKey('seo_title');
    expect($doc->settings)->not->toHaveKey('seo_description');
    expect($doc->settings)->not->toHaveKey('seo_noindex');
    expect($doc->settings['favicon_path'])->not->toBeEmpty();
});

test('api v1 documentation publish supports optional seo metadata', function () {
    [$owner, $team] = createDocumentationTeamOwner();
    $token = $owner->createToken('CI Token')->plainTextToken;

    $collection = Collection::create([
        'team_id' => $team->id,
        'name' => 'Inventory API',
    ]);

    $this->withToken($token)
        ->putJson("/api/v1/collections/{$collection->id}/documentation", [
            'is_public' => true,
            'public_slug' => 'inventory-api',
            'version' => '1.2.0',
            'seo_title' => 'Inventory API Reference',
            'seo_description' => 'Manage warehouse stock levels in real time.',
            'seo_noindex' => true,
        ])
        ->assertOk();

    $doc = CollectionDocumentation::where('collection_id', $collection->id)->firstOrFail();
    expect($doc->settings['seo_title'])->toBe('Inventory API Reference');
    expect($doc->settings['seo_description'])->toBe('Manage warehouse stock levels in real time.');
    expect($doc->settings['seo_noindex'])->toBeTrue();
});

test('sitemap.xml, robots.txt, and llms.txt expose only public indexable docs and exclude private, noindex, or deleted collections', function () {
    [, $team] = createDocumentationTeamOwner();

    $publicCol = Collection::create(['team_id' => $team->id, 'name' => 'Public Searchable API', 'description' => 'Public API description for indexing.']);
    CollectionDocumentation::create([
        'collection_id' => $publicCol->id,
        'team_id' => $team->id,
        'is_public' => true,
        'public_slug' => 'public-searchable',
        'version' => '1.0.0',
    ]);

    $noindexCol = Collection::create(['team_id' => $team->id, 'name' => 'Unlisted Public API']);
    CollectionDocumentation::create([
        'collection_id' => $noindexCol->id,
        'team_id' => $team->id,
        'is_public' => true,
        'public_slug' => 'unlisted-api',
        'version' => '1.0.0',
        'settings' => ['seo_noindex' => true],
    ]);

    $privateCol = Collection::create(['team_id' => $team->id, 'name' => 'Private Draft API']);
    CollectionDocumentation::create([
        'collection_id' => $privateCol->id,
        'team_id' => $team->id,
        'is_public' => false,
        'public_slug' => 'private-draft',
        'version' => '1.0.0',
    ]);

    $deletedCol = Collection::create(['team_id' => $team->id, 'name' => 'Deleted API']);
    CollectionDocumentation::create([
        'collection_id' => $deletedCol->id,
        'team_id' => $team->id,
        'is_public' => true,
        'public_slug' => 'deleted-api',
        'version' => '1.0.0',
    ]);
    $deletedCol->delete();

    $publicUrl = url("/docs/{$publicCol->id}/public-searchable");
    $openApiUrl = url("/docs/{$publicCol->id}/public-searchable/openapi.json");

    // Sitemap XML
    $sitemap = $this->get('/sitemap.xml');
    $sitemap->assertOk();
    expect($sitemap->headers->get('Content-Type'))->toContain('application/xml');
    $sitemapXml = $sitemap->getContent();
    expect($sitemapXml)->toContain("<loc>{$publicUrl}</loc>");
    expect($sitemapXml)->toContain('<lastmod>');
    expect($sitemapXml)->not->toContain('unlisted-api');
    expect($sitemapXml)->not->toContain('private-draft');
    expect($sitemapXml)->not->toContain('deleted-api');
    expect(@simplexml_load_string($sitemapXml))->not->toBeFalse();

    // Robots.txt
    $robots = $this->get('/robots.txt');
    $robots->assertOk();
    expect($robots->headers->get('Content-Type'))->toContain('text/plain');
    $robotsText = $robots->getContent();
    expect($robotsText)->toContain('Allow: /docs');
    expect($robotsText)->toContain('Disallow: /dashboard');
    expect($robotsText)->toContain('Sitemap: '.url('/sitemap.xml'));

    // llms.txt
    $llms = $this->get('/llms.txt');
    $llms->assertOk();
    expect($llms->headers->get('Content-Type'))->toContain('text/plain');
    $llmsText = $llms->getContent();
    expect($llmsText)->toContain($publicUrl);
    expect($llmsText)->toContain($openApiUrl);
    expect($llmsText)->toContain('Public Searchable API');
    expect($llmsText)->not->toContain('unlisted-api');
    expect($llmsText)->not->toContain('private-draft');
    expect($llmsText)->not->toContain('deleted-api');
});

test('public openapi json endpoints send noindex and canonical link headers', function () {
    [, $team] = createDocumentationTeamOwner();

    $collection = Collection::create(['team_id' => $team->id, 'name' => 'Spec API']);
    CollectionDocumentation::create([
        'collection_id' => $collection->id,
        'team_id' => $team->id,
        'is_public' => true,
        'public_slug' => 'spec-api',
        'version' => '1.0.0',
    ]);

    $canonicalUrl = url("/docs/{$collection->id}/spec-api");

    $response = $this->get("/docs/{$collection->id}/spec-api/openapi.json");
    $response->assertOk();
    $response->assertHeader('X-Robots-Tag', 'noindex');
    $response->assertHeader('Link', "<{$canonicalUrl}>; rel=\"canonical\"");
});
