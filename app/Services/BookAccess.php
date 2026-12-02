<?php

namespace App\Services;

use App\Support\AnonToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BookAccess
{
    /**
     * Whether the current requester may read this book's content.
     * True if the book is public OR the requester owns it. FAILS CLOSED.
     *
     * SECURITY: the library row is read on `pgsql_admin` (RLS-blind). Under RLS
     * a stranger cannot SELECT a private book's row, so an RLS-subject lookup
     * finds nothing — and this method used to treat "no row" as "legacy/public
     * content, allow". Privacy itself was therefore the condition that granted
     * access: every private book's main-text.md / nodes.json was served whole to
     * any anonymous visitor (found 2026-12-02). A book with no library row at all
     * is now refused; an orphaned markdown dir is not public.
     *
     * A sub-book id (`{book}/Fn…`, `{book}/HL_…`) with no row of its own is
     * governed by its parent's row.
     *
     * Lives here (not inline in routes/web.php) so the route table stays
     * `route:cache`-safe: cached routes never execute the routes file, so a
     * function defined there vanishes and every caller 500s (2026-08-03 outage).
     *
     * Guardrail: tests/Feature/Books/PrivateBookFileRoutesTest.php.
     */
    public static function canAccessBookContent(string $book, Request $request): bool
    {
        $library = self::libraryRow($book);
        if (! $library && str_contains($book, '/')) {
            $library = self::libraryRow(strstr($book, '/', true));
        }

        if (! $library) {
            return false;
        }

        if ($library->visibility === 'public') {
            return true;
        }

        $user = Auth::user();
        if ($user && $library->creator && $library->creator === $user->name) {
            return true;
        }

        $anon = AnonToken::fromRequest($request);

        return $anon && $library->creator_token
            && hash_equals((string) $library->creator_token, (string) $anon);
    }

    private static function libraryRow(string $book): ?object
    {
        return DB::connection('pgsql_admin')->table('library')
            ->where('book', $book)
            ->first(['visibility', 'creator', 'creator_token']);
    }
}
