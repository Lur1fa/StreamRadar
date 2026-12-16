<?php

use App\Models\User;
use App\Support\Twitch;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('chat.{login}', fn (User $user, string $login) => preg_match(Twitch::LOGIN_PATTERN, $login) === 1);
