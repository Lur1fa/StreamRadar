<?php

namespace App\Services\Notifications;

use RuntimeException;

/** An e-mail alert can't be sent: the installation has no mail server (Settings → Mail server). */
class NoMailServer extends RuntimeException {}
