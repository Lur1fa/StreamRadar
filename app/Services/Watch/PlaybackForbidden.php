<?php

namespace App\Services\Watch;

/** Twitch refuses playback (geoblock, private channel, …). The message is Twitch's reason. */
class PlaybackForbidden extends \RuntimeException {}
