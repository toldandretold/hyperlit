<?php

namespace App\Http\Controllers;

use App\Services\Books\SearchResultsBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/search-results/book — save the search dropdown's results as a
 * private book on the caller's "Search results" shelf (SearchResultsBook).
 */
class SearchResultsBookController extends Controller
{
    public function store(Request $request, SearchResultsBook $builder): JsonResponse
    {
        $validated = $request->validate([
            'query'            => 'required|string|min:1|max:500',
            'mode'             => 'required|string|in:library,fulltext,semantic',
            // WHAT was searched, by identity — the server resolves its name and
            // link (SearchResultsBook::resolveScope); a client label is never shown.
            'scope'            => 'nullable|array',
            'scope.kind'       => 'required_with:scope|string|in:all,shelf,user',
            'scope.id'         => 'nullable|uuid',
            'scope.name'       => 'nullable|string|max:64',
            'refs'             => 'required|array|min:1|max:100',
            // Sub-book ids (`book/Fn…`, `book/HL_…`) are full-text hits too.
            'refs.*.book'      => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+(\/[A-Za-z0-9_-]+)?$/'],
            'refs.*.node_id'   => 'nullable|string|max:255',
            'refs.*.startLine' => 'nullable|numeric',
            'refs.*.match'     => 'nullable|integer',
        ]);

        $user = Auth::user();

        try {
            $saved = $builder->create(
                $user,
                $request,
                trim($validated['query']),
                $validated['mode'],
                $validated['scope'] ?? null,
                $validated['refs']
            );
        } catch (\Throwable $e) {
            Log::error('SearchResultsBook: save failed', ['error' => $e->getMessage(), 'user' => $user?->name]);
            return response()->json(['success' => false, 'message' => 'Could not save these results.'], 500);
        }

        if ($saved === null) {
            return response()->json(['success' => false, 'message' => 'None of these results can be saved.'], 422);
        }

        return response()->json(['success' => true] + $saved);
    }
}
