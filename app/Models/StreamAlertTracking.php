<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property string|null $game_name */
class StreamAlertTracking extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $table = 'stream_alert_tracking';

    protected $fillable = [
        'alert_rule_id',
        'stream_twitch_id',
        'streamer_login',
        'game_name',
        'triggered_at',
        'silenced_at',
    ];

    protected function casts(): array
    {
        return [
            'triggered_at' => 'datetime',
            'silenced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AlertRule, $this> */
    public function alertRule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class);
    }
}
