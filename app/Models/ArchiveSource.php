<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A hypertext archive: a curated public shelf with a global /a/{slug} page,
 * hand-written about copy, and the certified-at human signal that lists it on
 * the homepage. The shelf carries the books; this row carries the identity.
 * See docs/web-scrape-import.md.
 */
class ArchiveSource extends Model
{
    protected $table = 'archive_sources';
    protected $primaryKey = 'id';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'shelf_id',
        'slug',
        'display_name',
        'about',
        'certified_at',
        // 'collection' (a curated shelf) or 'author' (AuthorShelf — a system-
        // maintained shelf of one person's books; author_id names the person).
        'kind',
        'author_id',
        // Homepage section when certified: 'archive' or 'course' (HOMEPAGE_GROUPS).
        'homepage_group',
        // Where the texts were taken from (https URL) — the panel's Librarian line links to it.
        'source_url',
    ];

    /** The homepage sections a certified archive can be listed under. */
    public const HOMEPAGE_GROUPS = ['archive', 'course'];

    protected function casts(): array
    {
        return [
            'certified_at' => 'datetime',
        ];
    }
}
