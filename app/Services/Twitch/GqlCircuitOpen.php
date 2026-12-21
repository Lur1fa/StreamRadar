<?php

namespace App\Services\Twitch;

/**
 * The GraphQL circuit breaker is open: no request was sent. It says nothing
 * about the request itself (e.g. a player type), only that Twitch has been
 * failing app-wide.
 */
final class GqlCircuitOpen extends TwitchUnavailable {}
