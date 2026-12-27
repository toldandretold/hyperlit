<?php

namespace App\Services\Books;

use Illuminate\Support\Facades\DB;

/**
 * Id for a book the SERVER writes on a user's behalf (archivist answers,
 * saved search results), following the client convention for new books
 * (`book_<ms>`, see resources/js/SPA/createNewBook.ts). The bump loop handles
 * a same-millisecond collision.
 */
class ServerBookId
{
    public static function mint(): string
    {
        $ms = (int) round(microtime(true) * 1000);
        do {
            $id = 'book_' . $ms;
            $exists = DB::connection('pgsql_admin')->table('library')->where('book', $id)->exists();
            $ms++;
        } while ($exists);
        return $id;
    }
}
