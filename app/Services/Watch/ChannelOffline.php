<?php

namespace App\Services\Watch;

/** The channel is not live (usher has no playlist for it). */
class ChannelOffline extends \RuntimeException {}
