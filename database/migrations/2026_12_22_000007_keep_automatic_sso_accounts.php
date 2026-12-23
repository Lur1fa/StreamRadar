<?php

use App\Models\Setting;
use App\Services\Auth\OidcService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SSO no longer creates accounts by default. Where it is already in use, people still expect to get one on their first
 * sign-in, so there it stays on until an administrator or OIDC_AUTO_PROVISION says otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('oidc.enabled') && DB::table('users')->exists()) {
            Setting::set(OidcService::AUTO_PROVISION_BY_DEFAULT, '1');
        }
    }

    public function down(): void
    {
        Setting::forget(OidcService::AUTO_PROVISION_BY_DEFAULT);
    }
};
