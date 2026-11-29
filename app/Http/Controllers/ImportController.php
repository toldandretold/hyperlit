<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\PgLibrary;
use App\Models\PgNode;
use App\Models\PgFootnote;
use App\Helpers\SubBookIdHelper;
use App\Http\Controllers\DbLibraryController;
use Illuminate\Support\Str;
use App\Services\DocumentImport\ValidationService;
use App\Services\DocumentImport\FileHelpers;
use App\Services\DocumentImport\Processors\MarkdownProcessor;
use App\Services\DocumentImport\Processors\HtmlProcessor;
use App\Services\DocumentImport\Processors\EpubProcessor;
use App\Services\DocumentImport\Processors\ZipProcessor;
use App\Services\DocumentImport\Processors\DocxProcessor;
use App\Services\DocumentImport\Processors\PdfProcessor;
use App\Services\BillingService;
use App\Jobs\ProcessDocumentImportJob;

/**
 * Document import entry point: upload → background ProcessDocumentImportJob → the Python
 * conversion pipeline → save nodes/footnotes/references to the DB.
 *
 * The conversion pipeline itself (PDF / EPUB / Word / Markdown / HTML → linked nodes) lives in
 * `app/Python/` (`process_document.py` + the `conversion/` package + the per-filetype
 * front-ends) and is modular, unit-tested, and self-diagnosing: each conversion emits an
 * `assessment.json` decision-trace next to `conversion_stats.json` / `audit.json`.
 * → Full docs + tests: tests/conversion/README.md
 *
 * On top of it sits "✨ Vibe convert" — an LLM that fixes the pipeline for a single
 * badly-converted document, validated in a throwaway sandbox (prod code untouched):
 *   - engine:     app/Python/vibe_convert.py
 *   - job:        app/Jobs/VibeConversionJob.php
 *   - controller: app/Http/Controllers/VibeConvertController.php
 *   - DB swap:    app/Services/ConversionArtifactSaver.php  (mirrors the save*ToDatabase
 *                 methods below; the nodes_versioning_trigger archives the prior version so
 *                 "Use this conversion" is revertible via the version-history UX)
 */
class ImportController extends Controller
{
    public function __construct(
        private ValidationService $validator,
        private FileHelpers $helpers,
        private MarkdownProcessor $markdownProcessor,
        private HtmlProcessor $htmlProcessor,
        private EpubProcessor $epubProcessor,
        private ZipProcessor $zipProcessor,
        private DocxProcessor $docxProcessor,
        private PdfProcessor $pdfProcessor,
        private BillingService $billing,
    ) {}

    public function createMainTextMarkdown(Request $request)
    {
        $bookId = $request->input('book');
        $title = $request->input('title');

        if (!$bookId || !$title) {
            return response()->json([
                'error' => 'citation_id and title are required.'
            ], 400);
        }

        $bookId = preg_replace('/[^a-zA-Z0-9_-]/', '', $bookId);

        if (empty($bookId)) {
            return response()->json(['error' => 'Invalid citation ID format.'], 400);
        }

        $path = resource_path("markdown/{$bookId}");

        if (!File::exists($path)) {
            File::makeDirectory($path, 0755, true);
        }

        $markdownContent = "# {$title}\n";
        File::put("{$path}/main-text.md", $markdownContent);

        Log::info('Basic markdown file created', [
            'book' => $bookId,
            'method' => 'createMainTextMarkdown'
        ]);

        return response()->json([
            'success' => true,
            'message' => "main-text.md created for citation_id {$bookId}",
            'path' => "{$path}/main-text.md"
        ]);
    }

    /**
     * POST /import-file. Wraps the import so a batch item can never be left
     * in `pending_upload` by a rejected upload: the success path flips it to
     * `queued`, so anything still pending once the request is over (a 422 from
     * validation, a refused file, a 402, an exception) is marked
     * `upload_failed` with the reason. Before this, every early return left the
     * corner widget on "Uploading…" forever — the single-form card never PATCHes.
     */
    public function store(Request $request)
    {
        try {
            $response = $this->storeImport($request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->failPendingBatchItem($request, collect($e->errors())->flatten()->first() ?: $e->getMessage());
            throw $e;
        } catch (\Throwable $e) {
            $this->failPendingBatchItem($request, 'The upload failed on the server.');
            throw $e;
        }

        $reason = null;
        if ($response instanceof \Illuminate\Http\JsonResponse && $response->getStatusCode() >= 400) {
            $data = $response->getData(true);
            $reason = is_array($data) ? ($data['error'] ?? $data['message'] ?? null) : null;
        } elseif ($response instanceof \Illuminate\Http\RedirectResponse) {
            $reason = session('error');
        }
        $this->failPendingBatchItem($request, $reason ?: 'The upload was refused.');

        return $response;
    }

    private function failPendingBatchItem(Request $request, string $reason): void
    {
        $batchId = $request->input('import_batch_id');
        $bookId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $request->input('book'));
        if (!$batchId || !is_string($batchId) || !Str::isUuid($batchId) || $bookId === '') {
            return;
        }

        try {
            // Default connection: RLS scopes the update to the caller's own batch.
            \App\Models\ImportItem::where('batch_id', $batchId)
                ->where('book', $bookId)
                ->where('status', 'pending_upload')
                ->update(['status' => 'upload_failed', 'error' => Str::limit($reason, 2000), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('Could not mark batch item upload_failed', ['book' => $bookId, 'batch' => $batchId, 'error' => $e->getMessage()]);
        }
    }

    private function storeImport(Request $request)
    {
        // Validation
        $request->validate([
            'book' => 'required|string|regex:/^[a-zA-Z0-9_-]+$/',
            'title' => 'required|string|max:255',
            // Full "; "-joined author lists are stored (column is text) — 255
            // would 422 a ~12-author paper. 5000 is a DoS guard, not a cap.
            'author' => 'nullable|string|max:5000',
            'year' => 'nullable|integer|min:1000|max:' . (date('Y') + 10),
            // Bibliographic pass-through fields (cite form + scrape-folder
            // manifests — docs/web-scrape-import.md). Written to `library`
            // below; light shape validation only.
            'url' => 'nullable|string|max:2048',
            'publisher' => 'nullable|string|max:255',
            'journal' => 'nullable|string|max:255',
            'booktitle' => 'nullable|string|max:255',
            'editor' => 'nullable|string|max:255',
            'school' => 'nullable|string|max:255',
            'type' => 'nullable|string|max:50',
            'language' => 'nullable|string|max:35',
            'volume' => 'nullable|string|max:100',
            'issue' => 'nullable|string|max:100',
            'pages' => 'nullable|string|max:100',
            'chapter' => 'nullable|string|max:100',
            'note' => 'nullable|string|max:5000',
            'bibtex' => 'nullable|string|max:20000',
            // Vault front matter / .bib (folder drops). `license` must name a
            // code in App\Support\Licenses or it is filed as Unknown below.
            'doi' => 'nullable|string|max:255',
            'license' => 'nullable|string|max:100',
            'license_url' => 'nullable|string|max:2048',
            // "Import my own version" of a book already in Hyperlit — that
            // book's id. Honoured only if the caller can read it (below).
            'version_of' => 'nullable|string|max:255|regex:/^[a-zA-Z0-9_-]+$/',
            // Scrape-folder provenance breadcrumbs — land in raw_json only.
            'imported_via' => 'nullable|string|max:50',
            'manifest_schema_version' => 'nullable|integer',
            'scrape_site' => 'nullable|string|max:255',
            'markdown_file' => 'nullable|array',
            'markdown_file.*' => [
                'nullable',
                function ($attribute, $value, $fail) {
                    if (!$value) {
                        return;
                    }

                    if (!($value instanceof \Illuminate\Http\UploadedFile)) {
                        $fail('The file must be a valid upload.');
                        return;
                    }

                    if (!$value->isValid()) {
                        $message = match ($value->getError()) {
                            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large. Maximum size is 250MB.',
                            UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded. Please try again.',
                            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Server error: unable to save the uploaded file.',
                            default => 'The file failed to upload (error ' . $value->getError() . '). Please try again.',
                        };
                        $fail($message);
                        return;
                    }

                    $extension = strtolower($value->getClientOriginalExtension());
                    $allowedExtensions = ['md', 'doc', 'docx', 'odt', 'rtf', 'epub', 'html', 'zip', 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

                    if (!in_array($extension, $allowedExtensions)) {
                        $fail('File must be .md, .doc, .docx, .odt, .rtf, .epub, .html, .zip, .pdf, or image file.');
                        return;
                    }

                    if ($value->getSize() > 250 * 1024 * 1024) {
                        $fail('File must be less than 250MB.');
                    }
                }
            ],
            // Client-side OCR result (macOS app on-device OCR, Mistral-shaped JSON).
            // Only honoured for PDF uploads; content-validated below. Max is in KB.
            'ocr_response' => 'nullable|file|max:102400',
            // Which client-side engine produced it (drives the provenance stamp).
            'ocr_source' => 'nullable|string|in:client_native,client_mistral',
            // A scrape manifest's `authors` list, JSON-encoded (docs/web-scrape-import.md).
            // Honoured for ADMIN imports only — see the ManifestAuthors call below.
            'authors_json' => 'nullable|json|max:5000',
        ]);

        $bookId = preg_replace('/[^a-zA-Z0-9_-]/', '', $request->input('book'));

        if (empty($bookId)) {
            return redirect()->back()->with('error', 'Invalid citation ID format.');
        }

        $path = resource_path("markdown/{$bookId}");

        if (!File::exists($path)) {
            File::makeDirectory($path, 0755, true);
        }

        // Clean stale output files from any previous import to this book ID.
        // ocr_response.json / ocr_charged.json are included so a re-import never
        // replays a previous PDF's cached OCR (or its billing marker) — any cache
        // must come from THIS request's ocr_response upload or the test header below.
        foreach (['footnotes.json', 'footnotes.jsonl', 'nodes.json', 'nodes.jsonl', 'audit.json', 'references.json', 'intermediate.html', 'progress.json', 'notify_email.json', 'ocr_response.json', 'ocr_charged.json', 'test_slow.json'] as $staleFile) {
            $staleFilePath = "{$path}/{$staleFile}";
            if (File::exists($staleFilePath)) {
                File::delete($staleFilePath);
            }
        }

        $extension = null;
        $isNoFileUpload = false;

        if ($request->hasFile('markdown_file')) {
            $files = $request->file('markdown_file');

            // Check if this is a folder upload (multiple files with .md + images)
            if (is_array($files) && count($files) > 1) {
                $mdCount = 0;
                foreach ($files as $f) {
                    if (strtolower($f->getClientOriginalExtension()) === 'md') {
                        $mdCount++;
                    }
                }

                // One import = ONE book. >1 markdown file would silently take the
                // first (processFolderFiles uses $markdownFiles[0]); >1 non-md docs
                // used to silently take $files[0] and DISCARD the rest — both are
                // now hard errors. The batch importer splits multi-doc/vault drops
                // client-side into one request per book before reaching here.
                if ($mdCount > 1) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'One markdown file per import. To import several markdown documents as separate books, drop the folder on the page to queue them individually.',
                    ], 422);
                }

                if ($mdCount === 1) {
                    $this->zipProcessor->processFolderFiles($files, $path, $bookId);
                    $extension = 'md'; // folder upload produces main-text.md
                    // No $file — processFolderFiles already handled the move/cleanup.
                } else {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Multiple documents must be imported one per book. Import them individually, or drop the folder on the page to queue them as separate books.',
                    ], 422);
                }
            } else {
                $file = is_array($files) ? $files[0] : $files;
                $extension = strtolower($file->getClientOriginalExtension());
            }

            // Process single file if not handled by folder upload
            if (isset($file)) {
                // SECURITY: Validate file content before processing
                if (!$this->validator->validateUploadedFile($file)) {
                    Log::warning('File validation failed', [
                        'book' => $bookId,
                        'extension' => $extension,
                        'original_name' => $file->getClientOriginalName()
                    ]);

                    if ($request->expectsJson()) {
                        return response()->json([
                            'success' => false,
                            'error' => 'File validation failed. The file may contain suspicious content or invalid structure.'
                        ], 422);
                    }

                    return redirect()->back()->with('error', 'File validation failed. Please check the file format and content.');
                }

                // Client-side OCR (macOS app on-device OCR): a Mistral-shaped
                // ocr_response.json uploaded with the PDF. Validated here; written
                // into the book dir after the PDF move below, where mistral_ocr.py
                // treats it as its cache and skips the API call entirely.
                $clientOcrData = null;
                if ($request->hasFile('ocr_response')) {
                    if ($extension !== 'pdf') {
                        Log::info('ocr_response ignored for non-PDF upload', ['book' => $bookId, 'extension' => $extension]);
                    } else {
                        $clientOcrData = $this->validator->parseOcrResponseFile(
                            $request->file('ocr_response')->getRealPath()
                        );
                        if ($clientOcrData === null) {
                            if ($request->expectsJson()) {
                                return response()->json([
                                    'success' => false,
                                    'error' => 'OCR response validation failed. The attached OCR data is malformed.',
                                ], 422);
                            }
                            return redirect()->back()->with('error', 'OCR response validation failed.');
                        }
                        // Never trust a client claim of a paid model — stamp provenance
                        // server-side. Both stamps carry the 'hyperlit-' prefix that
                        // BillingService::billOcrForBook's belt-and-braces check recognises
                        // as unbilled: client_mistral means the USER paid Mistral directly.
                        $clientOcrData['model'] = $request->input('ocr_source') === 'client_mistral'
                            ? 'hyperlit-client-mistral-ocr'
                            : 'hyperlit-native-ocr';
                    }
                }

                // Pay-as-you-go users need positive balance (reject before queuing).
                // Bypass the check entirely when the env-guarded X-Test-Fixture header
                // is set, so PDF regression tests don't need to fund a test user.
                // Client-OCR imports skip it too: no Mistral call happens, nothing is billed.
                $isTestFixtureRequest = app()->environment(['local', 'testing'])
                    && $request->header('X-Test-Fixture');
                if ($extension === 'pdf' && !$isTestFixtureRequest && $clientOcrData === null) {
                    Auth::user()?->refresh();
                    if (!$this->billing->canProceed(Auth::user())) {
                        if ($request->expectsJson()) {
                            return response()->json([
                                'success' => false,
                                'message' => 'Insufficient balance. Please top up your credits to continue.'
                            ], 402);
                        }
                        return redirect()->back()->with('error', 'Insufficient balance. Please top up your credits.');
                    }
                }

                $originalFilename = "original.{$extension}";
                $originalFilePath = "{$path}/{$originalFilename}";
                $file->move($path, $originalFilename);
                chmod($originalFilePath, 0644);

                if ($clientOcrData !== null) {
                    // Seed mistral_ocr.py's cache with the client-side OCR, and write
                    // the zero-amount billing marker BillingService::billOcrForBook keys
                    // off — the server did no OCR work, so there is nothing to charge.
                    File::put("{$path}/ocr_response.json", json_encode($clientOcrData));
                    File::put("{$path}/ocr_charged.json", json_encode([
                        'book' => $bookId,
                        'pages' => count($clientOcrData['pages']),
                        'amount' => 0,
                        'source' => $request->input('ocr_source') === 'client_mistral'
                            ? 'client_mistral_ocr'
                            : 'client_native_ocr',
                        'charged_at' => gmdate('c'),
                    ], JSON_PRETTY_PRINT));
                    Log::info('Client-side OCR accepted', [
                        'book' => $bookId,
                        'pages' => count($clientOcrData['pages']),
                        'model' => $clientOcrData['model'],
                    ]);
                }
            }
        } else {
            // No file upload — create basic markdown
            $this->helpers->createBasicMarkdown($request, $path);
            $isNoFileUpload = true;
        }

        // For no-file uploads, handle synchronously (just creates a blank book)
        if ($isNoFileUpload) {
            $creatorInfo = app(DbLibraryController::class)->getCreatorInfo($request);
            if (!$creatorInfo['valid']) {
                return response()->json(['success' => false, 'message' => 'Invalid session'], 401);
            }

            $createdRecord = PgLibrary::updateOrCreate(
                ['book' => $bookId],
                [
                    'title' => $request->input('title'),
                    'author' => $request->input('author'),
                    'type' => $request->input('type') ?? 'book',
                    'year' => $request->input('year'),
                    'url' => $request->input('url'),
                    'pages' => $request->input('pages'),
                    'journal' => $request->input('journal'),
                    'publisher' => $request->input('publisher'),
                    'school' => $request->input('school'),
                    'note' => $request->input('note'),
                    'bibtex' => $request->input('bibtex'),
                    'volume' => $request->input('volume'),
                    'issue' => $request->input('issue'),
                    'booktitle' => $request->input('booktitle'),
                    'chapter' => $request->input('chapter'),
                    'editor' => $request->input('editor'),
                    'timestamp' => round(microtime(true) * 1000),
                    'visibility' => 'private',
                    'creator' => $creatorInfo['creator'],
                    'creator_token' => $creatorInfo['creator_token'],
                    'raw_json' => json_encode($request->all())
                ]
            );

            // Put the new book's card on the owner's user page (this create
            // path bypasses bulkCreate, which is where the card insert
            // normally happens; without this the book only appeared in the
            // live-queried sorted views until the freshness guard tripped).
            if ($createdRecord->creator) {
                app(\App\Services\LibraryService::class)->syncHomepage($createdRecord->creator, $createdRecord);
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'bookId' => $bookId,
                    'library' => $createdRecord,
                ]);
            }
            return redirect("/{$bookId}")->with('success', 'Book created successfully!');
        }

        // --- Async path: dispatch background job ---

        $creatorInfo = app(DbLibraryController::class)->getCreatorInfo($request);
        if (!$creatorInfo['valid']) {
            return response()->json(['success' => false, 'message' => 'Invalid session'], 401);
        }

        // An uploaded FILE is often someone else's text (a PDF of a published book), so it is
        // never born under the uploader's own CC BY-SA No-AI licence: a licence the import form
        // sends is honoured, otherwise "Licence unknown" until the owner picks one. Only on
        // CREATE — re-running an import over an existing row must not reset a chosen licence.
        //
        // "My own version" (version_of): the upload is the user's copy of a book already in
        // Hyperlit, so it carries THAT work's citation details wherever the upload supplied
        // none, and that work's licence — never the uploader's own-writing default.
        $original = ($versionOf = $request->input('version_of'))
            ? app(\App\Services\DocumentImport\VaultBookResolver::class)->readableBook($versionOf)
            : null;
        $field = fn (string $key) => $request->filled($key) ? $request->input($key) : ($original->{$key} ?? null);

        $license = \App\Support\Licenses::canonicalCode($request->input('license'))
            ?? \App\Support\Licenses::canonicalCode($original->license ?? null)
            ?? \App\Support\Licenses::UNKNOWN;
        $licenseOnCreate = PgLibrary::where('book', $bookId)->exists()
            ? []
            : array_filter([
                'license' => $license,
                'license_url' => $request->filled('license_url') ? $request->input('license_url') : ($original->license_url ?? null),
                'custom_license_text' => $license === 'custom' ? ($original->custom_license_text ?? null) : null,
            ], fn ($v) => $v !== null && $v !== '');

        // A bare DOI (10.x/y) from the vault, else the original's.
        $doi = preg_replace('#^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)#i', '', trim((string) $request->input('doi')));
        $doi = preg_match('#^10\.\d{4,9}/\S+$#', (string) $doi) ? $doi : ($original->doi ?? null);

        // Create library record immediately so the book "exists" in the UI
        $createdRecord = PgLibrary::updateOrCreate(
            ['book' => $bookId],
            $licenseOnCreate + array_filter(['doi' => $doi]) + [
                'title' => $request->input('title'),
                'author' => $field('author'),
                'type' => $field('type') ?? 'book',
                'year' => $field('year'),
                'url' => $field('url'),
                'pages' => $field('pages'),
                'journal' => $field('journal'),
                'publisher' => $field('publisher'),
                'school' => $field('school'),
                'note' => $field('note'),
                'bibtex' => $field('bibtex'),
                'volume' => $field('volume'),
                'issue' => $field('issue'),
                'booktitle' => $field('booktitle'),
                'chapter' => $field('chapter'),
                'editor' => $field('editor'),
                'language' => $field('language'),
                'timestamp' => round(microtime(true) * 1000),
                'visibility' => 'private',
                'creator' => $creatorInfo['creator'],
                'creator_token' => $creatorInfo['creator_token'],
                'raw_json' => json_encode($request->all())
            ]
        );

        // Same WORK as the original: link the upload to its canonical source so it is listed
        // as another version of it (docs/canonical-sources.md). Link only — the citation
        // columns were settled above and the matcher must not rewrite them. An original with
        // no canonical record has nothing to link; the copied metadata is the whole relation.
        if ($original && !empty($original->canonical_source_id)) {
            try {
                $canonical = \App\Models\CanonicalSource::find($original->canonical_source_id);
                if ($canonical) {
                    app(\App\Services\CanonicalSourceMatcher::class)
                        ->linkToExistingCanonical($createdRecord, $canonical, 'vault_reimport');
                }
            } catch (\Throwable $e) {
                Log::warning('version_of canonical link failed — import continues unlinked', [
                    'book' => $bookId, 'version_of' => $original->book, 'error' => $e->getMessage(),
                ]);
            }
        }

        // A scrape manifest may name the book's authors by identity (Wikidata QID / author
        // slug), linking it at birth instead of string-matching later (docs/authors.md).
        // ADMIN ONLY: an entry can create an author and puts the book on a public /a/ page,
        // so for anyone else the field is ignored (it stays in raw_json). Never fatal.
        if ($request->filled('authors_json') && Auth::user()?->isAdmin() === true) {
            try {
                app(\App\Services\Authors\ManifestAuthors::class)->apply($bookId, $request->input('authors_json'));
            } catch (\Throwable $e) {
                Log::warning('Manifest authors failed — import continues unlinked', [
                    'book' => $bookId, 'error' => $e->getMessage(),
                ]);
            }
        }

        // Put the new book's card on the owner's user page — see the no-file
        // branch above for why (bulkCreate is bypassed here).
        if ($createdRecord->creator) {
            app(\App\Services\LibraryService::class)->syncHomepage($createdRecord->creator, $createdRecord);
        }

        // Write initial progress.json
        File::put("{$path}/progress.json", json_encode([
            'status' => 'queued',
            'percent' => 0,
            'stage' => 'queued',
            'detail' => 'Waiting to start...',
            'updated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));

        // Collect form data for the job
        $formData = $request->only([
            'title', 'author', 'type', 'year', 'url', 'pages',
            'journal', 'publisher', 'school', 'note', 'bibtex',
            'volume', 'issue', 'booktitle', 'chapter', 'editor', 'language',
        ]);
        // A version of a book the uploader can READ inherits that book's reference matches and
        // verifications (ResolutionSnapshotService::inheritFrom). Only the resolved original is
        // handed on — never the raw `version_of` input, which may name a book they cannot see.
        if ($original) {
            $formData['inherit_citations_from'] = $original->book;
        }

        // Test-only artificial processing window: the e2e "queue grows while
        // adding" spec needs the first import to stay in 'processing' long
        // enough to drop a second file into. Header is a silent no-op outside
        // local/testing. The job consumes + deletes the marker.
        if (app()->environment(['local', 'testing'])
            && ($slowSecs = (int) $request->header('X-Test-Slow-Import')) > 0
        ) {
            File::put("{$path}/test_slow.json", json_encode(['seconds' => min($slowSecs, 120)]));
            Log::info('Test slow-import marker written', ['book' => $bookId, 'seconds' => min($slowSecs, 120)]);
        }

        // Test-only OCR side-load: copy a fixture's cached ocr_response.json
        // into the book dir so mistral_ocr.py skips the API call. Header is a
        // silent no-op outside local/testing envs and for non-PDF uploads.
        if (app()->environment(['local', 'testing'])
            && $extension === 'pdf'
            && ($fixture = $request->header('X-Test-Fixture'))
        ) {
            // Fixtures live in nested per-pathway folders (fixtures/pdf/<case>/synthetic),
            // so the header carries a subpath — allow '/' but strip '..' so it can't
            // escape the fixtures dir. Whole block is env-gated to local/testing above.
            $sanitised = preg_replace('/[^a-zA-Z0-9_\/-]/', '', $fixture);
            $sanitised = str_replace('..', '', $sanitised);
            $cachePath = base_path("tests/conversion/fixtures/{$sanitised}/ocr_response.json");
            if ($sanitised !== '' && is_file($cachePath)) {
                copy($cachePath, "{$path}/ocr_response.json");
                Log::info('Test fixture OCR cache side-loaded', ['book' => $bookId, 'fixture' => $sanitised]);
            }
        }

        // Dispatch the background job — on the interactive lane, so a user's
        // upload jumps any mass backend backlog (reconvert-all etc) on `default`.
        ProcessDocumentImportJob::dispatch(
            $bookId,
            $extension,
            Auth::id(),
            $formData,
            $creatorInfo,
        )->onQueue(ProcessDocumentImportJob::QUEUE_INTERACTIVE);

        // Batch import (the queue widget): link this upload to its pre-created
        // import_items row. RLS proves ownership — the update matches zero rows
        // for a forged/foreign batch id, which we log and ignore (the import
        // itself proceeds standalone).
        //
        // `upload_failed` is linkable too: the uploader PATCHes it when its
        // fetch REJECTS, and a rejected fetch ("Failed to fetch" — a dropped
        // connection) says nothing about whether the server received the body.
        // That PATCH can land while this very request is still running, and
        // matching only `pending_upload` here then left a job that was
        // dispatched and completed filed as failed forever — onJobTerminal
        // skips terminal rows, so it also never reached the batch's shelf
        // (e2e import-batch-queue, 2026-11-29: notebeta_5326). The server
        // having the upload in hand is the authoritative fact; it wins.
        if ($batchId = $request->input('import_batch_id')) {
            $linked = \App\Models\ImportItem::where('batch_id', $batchId)
                ->where('book', $bookId)
                ->whereIn('status', ['pending_upload', 'upload_failed'])
                ->update(['status' => 'queued', 'error' => null, 'updated_at' => now()]);
            if ($linked === 0) {
                Log::warning('import_batch_id did not match a pending item', [
                    'book' => $bookId, 'batch' => $batchId,
                ]);
            }
        }

        Log::info('Import job dispatched', ['book' => $bookId, 'extension' => $extension]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'bookId' => $bookId,
                'status' => 'processing',
                'library' => $createdRecord,
            ]);
        }

        return redirect("/{$bookId}")->with('success', 'File is being processed!');
    }

    /**
     * Poll import progress for a book
     */
    public function importProgress(string $bookId)
    {
        $bookId = preg_replace('/[^a-zA-Z0-9_-]/', '', $bookId);
        $path = resource_path("markdown/{$bookId}/progress.json");

        if (!File::exists($path)) {
            return response()->json(['status' => 'not_found'], 404);
        }

        $progress = json_decode(File::get($path), true) ?: [];
        // "Paused for maintenance": a FRESH queued/processing marker means the
        // book's content is mid-rewrite (reconvert) — clients can keep their
        // cached copy and show a wait state instead of syncing into an empty book.
        $updatedAt = isset($progress['updated_at']) ? strtotime($progress['updated_at']) : 0;
        $progress['maintenance'] = in_array($progress['status'] ?? '', ['queued', 'processing'], true)
            && $updatedAt && (time() - $updatedAt) < 1800;

        // A queued import is behind the serial conversion worker — tell the
        // client its place in line so it can render "Waiting in queue — N ahead"
        // instead of an indefinite "Waiting to start...".
        if (($progress['status'] ?? '') === 'queued') {
            $ahead = \App\Services\DocumentImport\ImportQueuePosition::jobsAhead($bookId);
            if ($ahead !== null) {
                $progress['queue_position'] = $ahead;
            }
        }

        return response()->json($progress);
    }

    /**
     * Register opt-in email notification for an in-progress import
     */
    public function requestEmailNotification(string $bookId)
    {
        $bookId = preg_replace('/[^a-zA-Z0-9_-]/', '', $bookId);
        $path = resource_path("markdown/{$bookId}");

        if (!File::exists("{$path}/progress.json")) {
            return response()->json(['message' => 'Import not found'], 404);
        }

        $progress = json_decode(File::get("{$path}/progress.json"), true);
        if (in_array($progress['status'] ?? '', ['complete', 'failed'])) {
            return response()->json(['message' => 'Import already finished'], 422);
        }

        File::put("{$path}/notify_email.json", json_encode([
            'requested' => true,
            'requested_at' => now()->toIso8601String(),
        ]));

        return response()->json(['ok' => true]);
    }

    public function createNewMarkdown(Request $request)
    {
        $bookId = $request->input('book');
        $title = $request->input('title');

        if (!$bookId || !$title) {
            return response()->json([
                'error' => 'citation_id and title are required.'
            ], 400);
        }

        $bookId = preg_replace('/[^a-zA-Z0-9_-]/', '', $bookId);

        if (empty($bookId)) {
            return response()->json(['error' => 'Invalid citation ID format.'], 400);
        }

        $path = resource_path("markdown/{$bookId}");

        if (!File::exists($path)) {
            File::makeDirectory($path, 0755, true);
        }

        File::put("{$path}/main-text.md", "# {$title}\n");

        Log::info('New markdown file created', [
            'book' => $bookId,
            'method' => 'createNewMarkdown'
        ]);

        return response()->json([
            'success' => true,
            'message' => "main-text.md created for {$bookId}",
            'path' => "{$path}/main-text.md"
        ]);
    }

    /**
     * Process a file based on its extension
     *
     * @return bool Whether this triggers DOCX-style processing (waits for nodes.json)
     */
    private function processFile(string $filePath, string $outputPath, string $bookId, string $extension): bool
    {
        switch ($extension) {
            case 'md':
                $this->markdownProcessor->process($filePath, $outputPath, $bookId);
                return true;

            case 'html':
            case 'htm':
                $this->htmlProcessor->process($filePath, $outputPath, $bookId);
                return true;

            case 'epub':
                $this->epubProcessor->process($filePath, $outputPath, $bookId);
                return true;

            case 'zip':
                $this->zipProcessor->process($filePath, $outputPath, $bookId);
                return true;

            case 'pdf':
                $this->pdfProcessor->process($filePath, $outputPath, $bookId);
                return true;

            case 'doc':
            case 'docx':
            case 'odt':
            case 'rtf':
                $this->docxProcessor->process($filePath, $outputPath, $bookId);
                return true;

            default:
                Log::warning('Unsupported file extension', [
                    'book' => $bookId,
                    'extension' => $extension
                ]);
                return false;
        }
    }

    /**
     * Save node chunks from JSON file to database
     */
    private function saveNodesToDatabase(string $path, string $bookId): void
    {
        try {
            $nodesPath = "{$path}/nodes.json";

            if (!File::exists($nodesPath)) {
                Log::warning('nodes.json not found for database save', ['book' => $bookId]);
                return;
            }

            $nodesData = json_decode(File::get($nodesPath), true);

            // Delete existing chunks
            PgNode::where('book', $bookId)->delete();

            // Prepare data for bulk insert with proper numbering
            $insertData = [];
            $artifactRows = []; // full node shape for the nodes.json artifact (was nodes.raw_json)
            $now = now();
            $nodesPerChunk = 100;

            foreach ($nodesData as $index => $chunk) {
                $newStartLine = ($index + 1) * 100;
                $chunkIndex = floor($index / $nodesPerChunk);
                $newChunkId = $chunkIndex * 100;
                $nodeId = $this->helpers->generateNodeId($bookId);
                $content = $this->helpers->ensureNodeIdInContent($chunk['content'], $newStartLine, $nodeId);

                $artifactRow = $chunk;
                $artifactRow['startLine'] = $newStartLine;
                $artifactRow['chunk_id'] = $newChunkId;
                $artifactRow['node_id'] = $nodeId;
                $artifactRow['content'] = $content;
                $artifactRows[] = $artifactRow;

                $insertData[] = [
                    'book' => $bookId,
                    'startLine' => $newStartLine,
                    'chunk_id' => $newChunkId,
                    'node_id' => $nodeId,
                    'content' => $content,
                    'footnotes' => json_encode($chunk['footnotes'] ?? []),
                    // Derive when the converter omits/empties the key ('' = a hole FTS
                    // and embeddings can never see; plainTextFor also nulls for E2EE).
                    'plainText' => \App\Services\E2ee\EncryptedBookGuard::plainTextFor($bookId, $content, $chunk['plainText'] ?? null),
                    'type' => $chunk['type'] ?? 'p',
                    'created_at' => $now,
                    'updated_at' => $now
                ];
            }

            // Bulk insert in batches
            $batchSize = 500;
            $batches = array_chunk($insertData, $batchSize);
            $totalInserted = 0;

            foreach ($batches as $batch) {
                PgNode::insert($batch);
                $totalInserted += count($batch);
            }

            // Queue embedding generation for imported nodes
            \App\Jobs\QueueBookEmbeddings::dispatch($bookId);

            // Update JSON file with renumbered values
            File::put($nodesPath, json_encode($artifactRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        } catch (\Exception $e) {
            Log::error('Failed to save nodes to database', [
                'book' => $bookId,
                'error' => substr($e->getMessage(), 0, 500),
                'chunks_attempted' => count($insertData ?? [])
            ]);
        }
    }

    public function reconvertInfo(string $book)
    {
        $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);
        $path = resource_path("markdown/{$book}");

        $sourceType = null;
        if (File::exists("{$path}/original.pdf"))       $sourceType = 'pdf';
        elseif (File::exists("{$path}/original.md"))     $sourceType = 'md';
        elseif (File::exists("{$path}/original.html"))   $sourceType = 'html';
        elseif (File::exists("{$path}/original.docx"))   $sourceType = 'docx';
        elseif (File::exists("{$path}/original.epub"))   $sourceType = 'epub';
        elseif (File::exists("{$path}/original.doc"))    $sourceType = 'doc';
        elseif (File::exists("{$path}/original.odt"))    $sourceType = 'odt';
        elseif (File::exists("{$path}/original.rtf"))    $sourceType = 'rtf';
        elseif (File::exists("{$path}/main-text.md"))    $sourceType = 'md';

        // Mid-reconvert? (fresh queued/processing progress marker)
        $maintenance = false;
        if (File::exists("{$path}/progress.json")) {
            $progress = json_decode(File::get("{$path}/progress.json"), true) ?: [];
            $updatedAt = isset($progress['updated_at']) ? strtotime($progress['updated_at']) : 0;
            $maintenance = in_array($progress['status'] ?? '', ['queued', 'processing'], true)
                && $updatedAt && (time() - $updatedAt) < 1800;
        }

        return response()->json([
            'canReconvert' => $sourceType !== null,
            'hasOcrCache'  => File::exists("{$path}/ocr_response.json"),
            'sourceType'   => $sourceType,
            'maintenance'  => $maintenance,
            // Maintainer loop: admins may reconvert ANY book (the reconvert
            // endpoint enforces the same bypass server-side). isAdmin(), NOT
            // the raw attribute: the session user hydrates on the RLS-filtered
            // default connection where is_admin doesn't read reliably.
            'canAdminReconvert' => Auth::user()?->isAdmin() === true,
        ]);
    }

    public function reconvert(Request $request, string $book)
    {
        $book = preg_replace('/[^a-zA-Z0-9_-]/', '', $book);

        // 1. Verify book exists and user owns it
        $record = PgLibrary::where('book', $book)->first();
        if (!$record) {
            return response()->json(['success' => false, 'message' => 'Book not found'], 404);
        }

        $creatorInfo = app(DbLibraryController::class)->getCreatorInfo($request);
        if (!$creatorInfo['valid']) {
            return response()->json(['success' => false, 'message' => 'Invalid session'], 401);
        }

        $isOwner = ($creatorInfo['creator'] && $record->creator === $creatorInfo['creator'])
                || ($creatorInfo['creator_token'] && $record->creator_token === $creatorInfo['creator_token']);
        // Maintainer bypass: an admin may reconvert ANY book (the bad-conversion
        // queue's fix-and-reconvert loop — flagged auto-imports are system-owned).
        // isAdmin() (pgsql_admin-backed), NOT the raw attribute: the session
        // user hydrates on the RLS-filtered default connection where is_admin
        // doesn't read reliably — the attribute check 403'd real admins.
        $isAdmin = Auth::user()?->isAdmin() === true;
        if (!$isOwner && !$isAdmin) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }
        if (!$isOwner && $isAdmin) {
            Log::info('Admin reconvert (non-owner)', ['book' => $book, 'admin' => Auth::user()->name]);
        }

        // 2. Handle optional file upload (replace source file)
        $path = resource_path("markdown/{$book}");

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $ext = strtolower($file->getClientOriginalExtension());

            if (!in_array($ext, ['md', 'doc', 'docx', 'odt', 'rtf', 'epub', 'html', 'pdf'])) {
                return response()->json(['success' => false, 'message' => 'Unsupported file type. Allowed: md, doc, docx, odt, rtf, epub, html, pdf'], 422);
            }

            if ($ext === 'pdf') {
                Auth::user()?->refresh();
            }
            if ($ext === 'pdf' && !$this->billing->canProceed(Auth::user())) {
                return response()->json(['success' => false, 'message' => 'Insufficient balance. Please top up your credits to continue.'], 402);
            }

            if (!$this->validator->validateUploadedFile($file)) {
                return response()->json(['success' => false, 'message' => 'File validation failed. The file may contain suspicious content or invalid structure.'], 422);
            }

            // Delete all existing original.* files + stale OCR cache
            foreach (File::glob("{$path}/original.*") as $oldFile) {
                File::delete($oldFile);
            }
            if (File::exists("{$path}/ocr_response.json")) {
                File::delete("{$path}/ocr_response.json");
            }
            // The replaced source will be OCR'd fresh (real Mistral cost), so clear
            // the billing marker too — this is the one reconvert path that legitimately
            // re-bills. A reconvert that REUSES ocr_response.json (no new file) keeps
            // the marker, so it is never charged twice for the same OCR.
            if (File::exists("{$path}/ocr_charged.json")) {
                File::delete("{$path}/ocr_charged.json");
            }

            // Save new file
            $file->move($path, "original.{$ext}");
            chmod("{$path}/original.{$ext}", 0644);
        }

        // 3-6. Source detection, the concurrency lock, the annotation snapshot, the content clear
        // and the dispatch all live in BookReconverter — the consoles' bulk "reconvert all" button
        // has to repeat that sequence EXACTLY, and the snapshot and clear in particular are not
        // steps a second implementation could plausibly get right by accident.
        //
        // `requireCachedSource` is false here: one book at a time, an operator replacing or
        // re-OCR'ing a source is a deliberate act with visible feedback. The bulk callers pass
        // true, because the same surprise queued across a journal is a silent four-figure one.
        // interactive: an operator pressed ⟲ on ONE book and is watching the progress
        // bar — ride the `imports` lane past any bulk reconvert backlog on `default`.
        $result = app(\App\Services\Conversion\BookReconverter::class)
            ->queue($book, Auth::id(), $creatorInfo, requireCachedSource: false, interactive: true);

        if (! $result['queued']) {
            $noSource = str_starts_with((string) $result['reason'], 'no source file');

            return response()->json(
                ['success' => false, 'message' => ucfirst((string) $result['reason']) . '.'],
                $noSource ? 404 : 409,
            );
        }

        $sourceType = $result['source'];

        // 7. Return immediately. Deliberately NO library timestamp bump here:
        // the import job bumps it AFTER the new content (and reattached
        // annotations) land. Bumping at dispatch time invalidated other open
        // readers' caches against a book that was momentarily EMPTY — they
        // re-synced into nothing. The triggering client is driven by
        // progress polling + reconvertHandoff, not the timestamp.
        return response()->json([
            'success' => true,
            'bookId'  => $book,
            'status'  => 'processing',
        ]);
    }

    /**
     * Save footnotes from JSON file to database with preview_nodes,
     * sub-book library records, and initial sub-book nodes.
     */
    private function saveFootnotesToDatabase(string $path, string $bookId): void
    {
        try {
            $footnotesPath = "{$path}/footnotes.json";
            if (!File::exists($footnotesPath)) {
                Log::info('No footnotes.json found — skipping footnote import', ['book' => $bookId]);
                return;
            }

            $footnotesData = json_decode(File::get($footnotesPath), true);
            if (empty($footnotesData)) return;

            $library = PgLibrary::where('book', $bookId)->first();
            if (!$library) {
                Log::warning('Cannot save footnotes: parent library not found', ['book' => $bookId]);
                return;
            }

            $upsertedCount = 0;
            $enrichedForJson = [];
            foreach ($footnotesData as $footnote) {
                $footnoteId = $footnote['footnoteId'] ?? null;
                $content    = $footnote['content'] ?? '';
                if (!$footnoteId) continue;

                $subBookId = SubBookIdHelper::build($bookId, $footnoteId);
                // One node per block of the footnote (paragraph / quotation / list) — FootnoteBlocks.
                $blockNodes   = \App\Services\DocumentImport\FootnoteBlocks::nodes($content);
                $previewNodes = \App\Services\DocumentImport\FootnoteBlocks::previewNodes($subBookId, $blockNodes);

                // 1. Upsert footnote record with preview_nodes
                $existing = PgFootnote::where('book', $bookId)
                    ->where('footnoteId', $footnoteId)
                    ->first();

                if ($existing) {
                    PgFootnote::where('book', $bookId)
                        ->where('footnoteId', $footnoteId)
                        ->update([
                            'content'       => $content,
                            'sub_book_id'   => $subBookId,
                            'preview_nodes' => $previewNodes,
                        ]);
                } else {
                    PgFootnote::create([
                        'book'          => $bookId,
                        'footnoteId'    => $footnoteId,
                        'content'       => $content,
                        'sub_book_id'   => $subBookId,
                        'preview_nodes' => $previewNodes,
                    ]);
                }

                // 2. Upsert sub-book library record
                PgLibrary::updateOrInsert(
                    ['book' => $subBookId],
                    [
                        'creator'       => $library->creator,
                        'creator_token' => $library->creator_token,
                        'visibility'    => $library->visibility,
                        'listed'        => false,
                        'title'         => "Annotation: {$footnoteId}",
                        'type'          => 'sub_book',
                        'has_nodes'     => true,
                        'raw_json'      => json_encode([]),
                        'timestamp'     => round(microtime(true) * 1000),
                        'updated_at'    => now(),
                        'created_at'    => now(),
                    ]
                );

                // 3. Upsert the sub-book's nodes, by position — the key a re-run finds again
                foreach ($blockNodes as $blockNode) {
                    PgNode::updateOrCreate(
                        ['book' => $subBookId, 'startLine' => $blockNode['startLine']],
                        [
                            'chunk_id'  => 0,
                            'node_id'   => $blockNode['node_id'],
                            'content'   => $blockNode['content'],
                            'plainText' => $blockNode['plainText'],
                        ]
                    );
                }

                $upsertedCount++;

                $enrichedForJson[] = [
                    'footnoteId'    => $footnoteId,
                    'content'       => $content,
                    'preview_nodes' => $previewNodes,
                ];
            }

            // Write enriched footnotes back to JSON so frontend loadFromJSONFiles() includes preview_nodes
            File::put($footnotesPath, json_encode($enrichedForJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            Log::info("Saved {$upsertedCount} footnotes to database, wrote enriched footnotes.json", ['book' => $bookId]);

        } catch (\Exception $e) {
            Log::error('Failed to save footnotes to database', [
                'book'  => $bookId,
                'error' => substr($e->getMessage(), 0, 500),
            ]);
        }
    }

    /**
     * Save references from JSON file to database
     */
    private function saveReferencesToDatabase(string $path, string $bookId): void
    {
        try {
            $referencesPath = "{$path}/references.json";
            if (!File::exists($referencesPath)) {
                Log::info('No references.json found — skipping reference import', ['book' => $bookId]);
                return;
            }

            $referencesData = json_decode(File::get($referencesPath), true);
            if (empty($referencesData)) return;

            // Clear existing references for this book
            \DB::table('bibliography')->where('book', $bookId)->delete();

            $now = now();
            $insertData = [];
            foreach ($referencesData as $ref) {
                $referenceId = $ref['referenceId'] ?? null;
                if (!$referenceId) continue;

                $insertData[] = [
                    'book'        => $bookId,
                    'referenceId' => $referenceId,
                    'source_id'   => $ref['source_id'] ?? null,
                    'content'     => $ref['content'] ?? '',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ];
            }

            // Deduplicate by referenceId (last entry wins) in case of key conflicts
            $deduped = [];
            foreach ($insertData as $row) {
                $deduped[$row['referenceId']] = $row;
            }
            $insertData = array_values($deduped);

            // Bulk insert in batches
            foreach (array_chunk($insertData, 500) as $batch) {
                \DB::table('bibliography')->insert($batch);
            }

            Log::info("Saved " . count($insertData) . " references to database", ['book' => $bookId]);
        } catch (\Exception $e) {
            Log::error('Failed to save references to database', [
                'book'  => $bookId,
                'error' => substr($e->getMessage(), 0, 500),
            ]);
        }
    }
}
