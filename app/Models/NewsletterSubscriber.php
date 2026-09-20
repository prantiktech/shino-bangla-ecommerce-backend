<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An address on the mailing list.
 *
 * `token` is what the unsubscribe link in every email carries, so leaving the
 * list needs no account and no password. Unsubscribing keeps the row and
 * stamps `unsubscribed_at`: the record that somebody asked not to be written
 * to is exactly what stops them being written to again.
 *
 * @property int $id
 * @property string $email
 * @property string $token
 * @property string $source
 * @property \Illuminate\Support\Carbon|null $subscribed_at
 * @property \Illuminate\Support\Carbon|null $unsubscribed_at
 */
#[Fillable(['email', 'source'])]
class NewsletterSubscriber extends Model
{
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subscribed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /**
     * Everyone a campaign should go to.
     *
     * @param  Builder<NewsletterSubscriber>  $query
     */
    public function scopeSubscribed(Builder $query): void
    {
        $query->whereNull('unsubscribed_at');
    }

    public function isSubscribed(): bool
    {
        return $this->unsubscribed_at === null;
    }
}
