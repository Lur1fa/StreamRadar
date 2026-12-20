<?php

namespace App\Services\Twitch;

/** Twitch answered, but refused the query because it now demands an integrity token. */
final class TwitchIntegrityRequired extends TwitchUnavailable {}
