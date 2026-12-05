<?php

namespace App\Support;

/**
 * What a library row may stand for, by type.
 *
 * A WebFetch page (`library.type = 'web_source'` / creator `WebFetch`) is evidence citation review
 * read. It can BE a work when the work is web-shaped: a news article, an online essay, a full text
 * posted as HTML (marx2mao's Stalin). It can never be a BOOK's text: linked to a book it is a page
 * ABOUT the book — a Wikipedia article, a publisher's or Goodreads page, a Google Books listing —
 * and citation review read it as the book while hypercite detection matched quotes against its
 * table of contents (tripleC, 2026-12-04; 16 such links on prod).
 *
 * The ONE rule for that, used at link time (CanonicalSourceMatcher::linkLibraryToCanonical), at
 * read time (BestVersionService::bestPublicContentVersion, CandidateDetector) and by the repair
 * (`library:unlink-web-impostors`). An untyped canonical is not presumed to be a book.
 */
final class WorkTypes
{
    /** Canonical / bibliography types whose text a web page cannot be. */
    private const BOOKISH = [
        'book', 'book-chapter', 'book-section', 'monograph', 'edited-book',
        'reference-book', 'book-part', 'book-set', 'book-series', 'thesis', 'dissertation',
    ];

    public static function isBook(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), self::BOOKISH, true);
    }

    public static function isWebEvidence(?string $libraryType, ?string $creator): bool
    {
        return $libraryType === 'web_source' || $creator === 'WebFetch';
    }

    /** May this library row be recorded / read as a version of a work of this type? */
    public static function mayBeVersionOf(?string $libraryType, ?string $creator, ?string $workType): bool
    {
        return ! (self::isWebEvidence($libraryType, $creator) && self::isBook($workType));
    }
}
