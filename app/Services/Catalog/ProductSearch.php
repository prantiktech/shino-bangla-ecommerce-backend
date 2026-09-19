<?php

namespace App\Services\Catalog;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Narrows a product query to those matching what a shopper typed.
 *
 * Every word must match. On MySQL the words go through the full-text index
 * (ngram, so Bangla works); single characters, which the index does not hold,
 * and every word on other databases, fall back to a substring match on the
 * same normalised text.
 */
class ProductSearch
{
    /**
     * The ngram index holds two-character sequences; a shorter term has
     * nothing to match against.
     */
    protected const int NGRAM_SIZE = 2;

    /**
     * Apply the search. Returns the full-text expression when one was used,
     * so the caller can order by relevance with it; null otherwise.
     *
     * @param  Builder<Product>  $query
     */
    public function apply(Builder $query, string $input): ?string
    {
        $terms = $this->terms($input);

        if ($terms === []) {
            $query->whereRaw('1 = 0');

            return null;
        }

        $fullText = [];

        foreach ($terms as $term) {
            if ($this->usesFullText() && mb_strlen($term) >= self::NGRAM_SIZE) {
                $fullText[] = '+"'.$term.'"';
            } else {
                $query->where('search_text', 'like', '%'.addcslashes($term, '%_\\').'%');
            }
        }

        if ($fullText === []) {
            return null;
        }

        $expression = implode(' ', $fullText);
        $query->whereRaw('MATCH(search_text) AGAINST (? IN BOOLEAN MODE)', [$expression]);

        return $expression;
    }

    /**
     * The words searched for, normalised like the indexed text and stripped
     * of the characters full-text search treats as operators.
     *
     * @return list<string>
     */
    public function terms(string $input): array
    {
        $clean = (string) preg_replace('/[+\-<>()~*"@]+/u', ' ', SearchTextBuilder::normalize($input));

        return array_values(array_unique(array_filter(
            explode(' ', $clean),
            static fn (string $term): bool => $term !== '',
        )));
    }

    protected function usesFullText(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }
}
