<?php

namespace App\Models;

use App\Services\ChannelRefresh;
use Illuminate\Database\Eloquent\Model;

/**
 * The Twitch id of each channel in a "don't alert" list, of any account. The lists hold only logins, as they are
 * typed and exported; the id is what finds a channel again after a rename. Written only by {@see ChannelRefresh}.
 */
class ExcludedChannel extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'login';

    protected $keyType = 'string';

    protected $fillable = ['login', 'twitch_user_id'];
}
