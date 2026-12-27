<?php

namespace App\Services\Shelves;

use App\Services\ShelfCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A user's OWN named shelf that the server files books onto for them — the
 * "AI Archivist" shelf (answer books) and the "Search results" shelf (saved
 * searches). Find-or-create by (creator, name), then append the book.
 *
 * All writes on pgsql_admin, mirroring ShelfController's write paths; the
 * unique (creator, name) index guarantees at most one shelf to find. The
 * shelf is private and an ordinary user shelf (rename/delete/share like any
 * other) — NOT a derived system shelf with its own single writer.
 */
class OwnShelf
{
    /**
     * @return array{id: string, name: string}
     */
    public static function ensureAndAppend($user, string $name, string $slugBase, string $description, string $book): array
    {
        $admin = DB::connection('pgsql_admin');

        $shelf = $admin->table('shelves')
            ->where('creator', $user->name)
            ->where('name', $name)
            ->first(['id']);

        if ($shelf) {
            $shelfId = $shelf->id;
        } else {
            $slug = $slugBase;
            while ($admin->table('shelves')->where('creator', $user->name)->where('slug', $slug)->exists()) {
                $slug = $slugBase . '-' . strtolower(Str::random(4));
            }
            $shelfId = $admin->table('shelves')->insertGetId([
                'creator'       => $user->name,
                'creator_token' => null,
                'name'          => $name,
                'slug'          => $slug,
                'description'   => $description,
                'visibility'    => 'private',
                'default_sort'  => 'recent',
                'created_at'    => now(),
                'updated_at'    => now(),
            ], 'id');
            Log::info('OwnShelf: created shelf', ['user' => $user->name, 'name' => $name, 'shelf_id' => $shelfId]);
        }

        $admin->table('shelf_items')->updateOrInsert(
            ['shelf_id' => $shelfId, 'book' => $book],
            ['added_at' => now()]
        );
        $admin->table('shelves')->where('id', $shelfId)->update(['updated_at' => now()]);
        (new ShelfCacheInvalidator())->flush($shelfId);

        return ['id' => $shelfId, 'name' => $name];
    }
}
