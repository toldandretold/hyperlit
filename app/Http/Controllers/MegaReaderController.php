<?php

namespace App\Http\Controllers;

use App\Helpers\BookSlugHelper;
use App\Models\PgLibrary;
use App\Services\BookAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * /mega/{book?} — the wide-screen multi-column reader.
 *
 * A standalone host page: a library rail, then one same-origin iframe per open book, each
 * running the REAL reader in mega mode (it renders its own connections rail beside the text —
 * resources/js/megaReader/rail.ts). This controller only gates the starting book and hands
 * the page its id + title; every column's content is loaded by the framed reader itself,
 * through the reader's own access checks.
 */
class MegaReaderController extends Controller
{
    public function show(Request $request, ?string $book = null)
    {
        $start = null;

        if ($book !== null && $book !== '') {
            $resolved = BookSlugHelper::resolve($book);

            // RLS-blind, fail-closed gate — the same one every content route uses.
            if (! BookAccess::canAccessBookContent($resolved, $request)) {
                abort(404);
            }

            $library = PgLibrary::where('book', $resolved)->first(['book', 'title', 'slug']);
            if (! $library) {
                abort(404);
            }

            $start = [
                'book' => $library->book,
                'slug' => $library->slug ?: null,
                'title' => $library->title ?: $library->book,
            ];
        }

        $user = Auth::user();

        return view('mega-reader', [
            'start' => $start,
            'userName' => $user?->name,
        ]);
    }
}
