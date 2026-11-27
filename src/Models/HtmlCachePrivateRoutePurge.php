<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Models;

use Capell\Core\Concerns\HasCapellTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * An edge purge owed for a shared copy of a private application route. The row
 * is owed until the provider confirms the purge, so the schedule retries it,
 * is cancelled if its address has become public again, and is kept afterwards as a record.
 *
 * @property int $id
 * @property string $url
 * @property string $url_hash
 * @property list<string> $tags
 * @property int $attempts
 * @property int $generation
 * @property CarbonImmutable|null $origin_cleared_at
 * @property CarbonImmutable|null $last_attempted_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $cancelled_at
 */
final class HtmlCachePrivateRoutePurge extends Model
{
    use HasCapellTable;

    /** @var list<string> */
    protected $fillable = [
        'url',
        'url_hash',
        'tags',
        'attempts',
        'generation',
        'origin_cleared_at',
        'last_attempted_at',
        'purged_at',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'attempts' => 'integer',
            'generation' => 'integer',
            'origin_cleared_at' => 'immutable_datetime',
            'last_attempted_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
