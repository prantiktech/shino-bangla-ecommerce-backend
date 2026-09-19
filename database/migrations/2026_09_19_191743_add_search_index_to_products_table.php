<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Full-text search over `search_text`, MySQL only.
     *
     * The ngram parser is used rather than the default one. The default
     * parser splits words at anything it does not consider a letter, and
     * Bangla vowel signs and the hasanta (্) are exactly such characters, so
     * Bangla words would be cut into meaningless pieces. ngram indexes every
     * two-character sequence instead, which works the same for Bangla, English
     * and part numbers like "M10" alike.
     *
     * SQLite, used by the test suite, has no equivalent; search there falls
     * back to a substring match (see App\Services\Catalog\ProductSearch).
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE products ADD FULLTEXT INDEX products_search_text_fulltext (search_text) WITH PARSER ngram');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE products DROP INDEX products_search_text_fulltext');
    }
};
