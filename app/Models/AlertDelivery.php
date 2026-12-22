<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An alert that one destination still has to receive. The row is deleted once
 * it has, and goes with its stream, so nobody hears about a stream that ended.
 *
 * @property int $id
 * @property int $attempts
 * @property AlertRule $rule
 * @property Stream $stream
 */
class AlertDelivery extends Model
{
    /** Tried once per sync. */
    public const MAX_ATTEMPTS = 5;

    public const UPDATED_AT = null;

    protected $guarded = [];

    /** @return BelongsTo<AlertRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'alert_rule_id');
    }

    /** @return BelongsTo<Stream, $this> */
    public function stream(): BelongsTo
    {
        return $this->belongsTo(Stream::class);
    }
}
