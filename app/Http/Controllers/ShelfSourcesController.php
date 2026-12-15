<?php

namespace App\Http\Controllers;

use App\Services\Shelves\ShelfSources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The shelves a shelf includes (docs/shelf-sources.md). Owner-only (an admin also edits the
 * system-owned collection shelves, as ShelfController::addItem allows); the work is done by
 * App\Services\Shelves\ShelfSources.
 */
class ShelfSourcesController extends Controller
{
    public function index(string $id)
    {
        $shelf = ShelfSources::editableShelf($id, Auth::user());
        if (! $shelf) {
            return response()->json(['error' => 'Shelf not found'], 404);
        }

        return response()->json(['sources' => ShelfSources::listFor($id), 'can_include' => ShelfSources::canInclude($shelf)]);
    }

    public function store(Request $request, string $id)
    {
        $request->validate(['source' => 'required|string|max:500']);
        $shelf = ShelfSources::editableShelf($id, Auth::user());
        if (! $shelf) {
            return response()->json(['error' => 'Shelf not found'], 404);
        }
        $source = ShelfSources::resolve((string) $request->input('source'));
        if (! $source) {
            return response()->json(['error' => 'No shelf or archive page by that name. Paste its /a/… address.'], 422);
        }

        $result = ShelfSources::include($shelf, $source, Auth::user()?->name);
        if (! $result['ok']) {
            return response()->json(['error' => $result['error']], 422);
        }

        return response()->json(['success' => true, 'added' => $result['added'], 'sources' => ShelfSources::listFor($id)]);
    }

    public function destroy(string $id, string $source)
    {
        $shelf = ShelfSources::editableShelf($id, Auth::user());
        if (! $shelf) {
            return response()->json(['error' => 'Shelf not found'], 404);
        }
        $removed = ShelfSources::exclude($id, $source);

        return response()->json(['success' => true, 'removed' => $removed, 'sources' => ShelfSources::listFor($id)]);
    }
}
