<?php

namespace App\Domains\Documentation\Controllers;

use App\Domains\Collections\Models\Collection;
use App\Domains\Documentation\Models\CollectionDocumentation;
use App\Domains\Documentation\Models\RequestResponseExample;
use App\Domains\Documentation\Services\DocumentationSeoService;
use App\Domains\Environments\Models\Environment;
use App\Domains\ImportExport\Services\ExportService;
use App\Domains\Requests\Models\Request as ApiRequest;
use App\Enums\ExportFormat;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DocumentationController extends Controller
{
    public function __construct(private readonly DocumentationSeoService $seoService) {}

    public function index(HttpRequest $request)
    {
        $team = $request->user()->currentTeam;

        $collections = Collection::where('team_id', $team->id)
            ->with(['folders', 'requests', 'documentation'])
            ->get();

        $doc = null;
        $requestsWithExamples = [];

        if ($request->has('collection_id') && $request->collection_id) {
            $collection = Collection::where('team_id', $team->id)->findOrFail($request->collection_id);

            $doc = CollectionDocumentation::firstOrCreate(
                ['collection_id' => $collection->id],
                [
                    'team_id' => $collection->team_id,
                    'is_public' => false,
                    'public_slug' => Str::slug($collection->name).'-'.Str::lower(Str::random(6)),
                    'version' => '1.0.0',
                ]
            );

            $requestsWithExamples = ApiRequest::where('collection_id', $collection->id)
                ->get()
                ->map(function ($req) {
                    return [
                        'id' => $req->id,
                        'folder_id' => $req->folder_id,
                        'name' => $req->name,
                        'description' => $req->description,
                        'method' => $req->method,
                        'url' => $req->url,
                        'headers' => $req->headers,
                        'query_params' => $req->query_params,
                        'body' => $req->body,
                        'auth' => $req->auth,
                        'examples' => RequestResponseExample::where('request_id', $req->id)->get(),
                    ];
                });
        }

        $environments = Environment::where('team_id', $team->id)
            ->with(['variables' => function ($q) {
                $q->where('enabled', true)->orderBy('key');
            }])
            ->orderBy('name')
            ->get();

        return Inertia::render('Documentation/Dashboard', [
            'collections' => $collections,
            'selectedCollectionId' => $request->collection_id ?: '',
            'documentation' => $doc,
            'requestsList' => $requestsWithExamples,
            'environments' => $environments,
        ]);
    }

    public function saveDoc(HttpRequest $request, Collection $collection)
    {
        $request->validate([
            'public_slug' => [
                'nullable',
                'string',
                Rule::unique('collection_documentations', 'public_slug')->ignore($collection->id, 'collection_id'),
            ],
            'environment_id' => 'nullable|uuid|exists:environments,id',
            'logo' => 'nullable|image|max:5120',
            'favicon' => 'nullable|mimes:ico,png,svg,jpeg,jpg,webp,gif|max:5120',
            'og_image' => 'nullable|image|max:5120',
            'settings' => 'nullable|array',
            'settings.seo_title' => 'nullable|string|max:160',
            'settings.seo_description' => 'nullable|string|max:320',
        ]);

        $existingDoc = CollectionDocumentation::where('collection_id', $collection->id)->first();
        $existingSettings = is_array($existingDoc?->settings) ? $existingDoc->settings : [];

        if ($request->has('settings')) {
            $preservedAssetPaths = array_intersect_key(
                $existingSettings,
                array_flip(['logo_path', 'favicon_path', 'og_image_path'])
            );
            $mergedSettings = $this->seoService->sanitizeSettings(
                (array) $request->input('settings', []),
                $preservedAssetPaths
            );
        } else {
            $mergedSettings = $existingSettings;
        }

        $doc = CollectionDocumentation::updateOrCreate(
            ['collection_id' => $collection->id],
            [
                'team_id' => $collection->team_id,
                'environment_id' => $request->input('environment_id') ?: null,
                'is_public' => $request->boolean('is_public'),
                'public_slug' => $request->input('public_slug') ?: (Str::slug($collection->name).'-'.Str::lower(Str::random(6))),
                'version' => $request->input('version', '1.0.0'),
                'markdown_intro' => $request->input('markdown_intro'),
                'auth_info' => $request->input('auth_info'),
                'settings' => $mergedSettings,
            ]
        );

        $settings = $doc->settings ?? [];
        $settingsDirty = false;

        $assetMappings = [
            ['file' => 'logo', 'remove' => 'remove_logo', 'key' => 'logo_path', 'dir' => 'documentations/logos'],
            ['file' => 'favicon', 'remove' => 'remove_favicon', 'key' => 'favicon_path', 'dir' => 'documentations/favicons'],
            ['file' => 'og_image', 'remove' => 'remove_og_image', 'key' => 'og_image_path', 'dir' => 'documentations/og-images'],
        ];

        foreach ($assetMappings as $asset) {
            if ($request->hasFile($asset['file'])) {
                if (isset($settings[$asset['key']])) {
                    Storage::disk('public')->delete($settings[$asset['key']]);
                }
                $settings[$asset['key']] = $request->file($asset['file'])->store($asset['dir'], 'public');
                $settingsDirty = true;
            } elseif ($request->boolean($asset['remove'])) {
                if (isset($settings[$asset['key']])) {
                    Storage::disk('public')->delete($settings[$asset['key']]);
                    unset($settings[$asset['key']]);
                }
                $settingsDirty = true;
            }
        }

        if ($settingsDirty) {
            $doc->settings = $settings;
            $doc->save();
        }

        // Update individual request descriptions if passed
        if ($request->has('requests_descriptions')) {
            foreach ($request->input('requests_descriptions') as $reqId => $desc) {
                ApiRequest::where('id', $reqId)->update(['description' => $desc]);
            }
        }

        return back();
    }

    public function storeExample(HttpRequest $request, ApiRequest $apiRequest)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'status_code' => 'required|integer|min:100|max:599',
            'body' => 'nullable|string',
        ]);

        $example = RequestResponseExample::create([
            'request_id' => $apiRequest->id,
            'name' => $request->input('name'),
            'status_code' => $request->input('status_code', 200),
            'headers' => $request->input('headers', []),
            'body' => $request->input('body'),
        ]);

        return back();
    }

    public function destroyExample(RequestResponseExample $example)
    {
        $example->delete();

        return back();
    }

    private function getPublicDocsList()
    {
        return CollectionDocumentation::where('is_public', true)
            ->with('collection')
            ->orderBy('updated_at', 'desc')
            ->get()
            ->filter(function ($doc) {
                return $doc->collection !== null && $doc->collection->deleted_at === null;
            })
            ->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'collection_id' => $doc->collection_id,
                    'public_slug' => $doc->public_slug,
                    'version' => $doc->version,
                    'name' => $doc->collection->name,
                ];
            })
            ->values();
    }

    public function publicIndex(HttpRequest $request)
    {
        $publicDocsList = $this->getPublicDocsList();

        if ($publicDocsList->isEmpty()) {
            $seo = $this->seoService->buildPublicViewerSeo(null, null);
            $crawlerHtml = $this->seoService->buildPublicViewerCrawlerHtml(null, null);

            return Inertia::render('Documentation/PublicViewer', [
                'documentation' => null,
                'collection' => null,
                'requests' => [],
                'environment' => null,
                'publicDocsList' => [],
                'seo' => $seo,
            ])->withViewData([
                'seo' => $seo,
                'crawlerHtml' => $crawlerHtml,
            ]);
        }

        $targetCollectionId = $request->query('collection_id') ?: $publicDocsList[0]['collection_id'];

        $doc = CollectionDocumentation::where('collection_id', $targetCollectionId)
            ->where('is_public', true)
            ->first();

        if (! $doc) {
            $doc = CollectionDocumentation::where('collection_id', $publicDocsList[0]['collection_id'])
                ->where('is_public', true)
                ->firstOrFail();
        }

        return $this->renderDoc($doc, $publicDocsList);
    }

    public function viewPublic(HttpRequest $request, string $collectionId, string $slug)
    {
        $doc = CollectionDocumentation::where('collection_id', $collectionId)
            ->where(function ($q) use ($slug) {
                $q->where('public_slug', $slug)
                    ->orWhere('public_slug', $slug.'.json');
            })
            ->where('is_public', true)
            ->firstOrFail();

        if (
            $request->query('format') === 'openapi' ||
            $request->query('format') === 'json' ||
            ($request->wantsJson() && ! $request->header('X-Inertia'))
        ) {
            return $this->openApiJson($collectionId, $slug);
        }

        return $this->renderDoc($doc, $this->getPublicDocsList());
    }

    public function openApiJson(string $collectionId, string $slug): Response
    {
        $doc = CollectionDocumentation::where('collection_id', $collectionId)
            ->where(function ($q) use ($slug) {
                $q->where('public_slug', $slug)
                    ->orWhere('public_slug', $slug.'.json');
            })
            ->where('is_public', true)
            ->firstOrFail();

        $collection = Collection::where('id', $doc->collection_id)->firstOrFail();

        $exportResult = app(ExportService::class)->generateExport($collection, ExportFormat::OpenApi3);

        return response($exportResult->content, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'inline; filename="'.$exportResult->filename.'"',
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Allow-Headers' => '*',
            'X-Robots-Tag' => 'noindex',
            'Link' => '<'.url("/docs/{$doc->collection_id}/{$doc->public_slug}").'>; rel="canonical"',
        ]);
    }

    public function corsOptions(): Response
    {
        return response('', 204, [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Allow-Headers' => '*',
        ]);
    }

    private function renderDoc(CollectionDocumentation $doc, $publicDocsList)
    {
        $collection = Collection::where('id', $doc->collection_id)
            ->with(['folders'])
            ->firstOrFail();

        $requests = ApiRequest::where('collection_id', $collection->id)
            ->get()
            ->map(function ($req) {
                return [
                    'id' => $req->id,
                    'folder_id' => $req->folder_id,
                    'name' => $req->name,
                    'description' => $req->description,
                    'method' => $req->method,
                    'url' => $req->url,
                    'headers' => $req->headers,
                    'path_variables' => $req->path_variables,
                    'query_params' => $req->query_params,
                    'body' => $req->body,
                    'auth' => $req->auth,
                    'examples' => RequestResponseExample::where('request_id', $req->id)->get(),
                ];
            });

        $environment = null;
        if ($doc->environment_id) {
            $environment = Environment::where('id', $doc->environment_id)
                ->with(['variables' => function ($q) {
                    $q->where('enabled', true)->orderBy('key');
                }])
                ->first();
        }

        $seo = $this->seoService->buildPublicViewerSeo(
            doc: $doc,
            collection: $collection,
            requests: $requests,
        );

        $crawlerHtml = $this->seoService->buildPublicViewerCrawlerHtml(
            doc: $doc,
            collection: $collection,
            requests: $requests,
            environment: $environment,
            publicDocsList: $publicDocsList,
        );

        return Inertia::render('Documentation/PublicViewer', [
            'documentation' => $doc,
            'collection' => $collection,
            'requests' => $requests,
            'environment' => $environment,
            'publicDocsList' => $publicDocsList,
            'seo' => $seo,
        ])->withViewData([
            'seo' => $seo,
            'crawlerHtml' => $crawlerHtml,
        ]);
    }
}
