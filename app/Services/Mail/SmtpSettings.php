<?php

namespace App\Services\Mail;

use App\Models\Setting;

/**
 * The installation's mail server (Settings → Mail server), applied to
 * Laravel's mailer. Without a host there is no mail server and e-mail is
 * unavailable; other unset values fall back to Setting::DEFAULTS.
 */
final class SmtpSettings
{
    public const KEYS = ['smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_encryption', 'mail_from_address', 'mail_from_name'];

    public static function configured(): bool
    {
        return filled(Setting::effective('smtp_host'));
    }

    public static function apply(): void
    {
        $host = Setting::effective('smtp_host');
        if (! $host) {
            return;
        }

        // Encrypted from the first byte, or by STARTTLS after connecting. Unset: STARTTLS when the server offers it.
        $encryption = Setting::get('smtp_encryption');
        $port = (int) Setting::effective('smtp_port');
        $startsEncrypted = $encryption === 'ssl' || $port === 465;

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.username' => Setting::get('smtp_username') ?: null,
            'mail.mailers.smtp.password' => Setting::get('smtp_password') ?: null,
            'mail.mailers.smtp.scheme' => $startsEncrypted ? 'smtps' : 'smtp',
            // Without it, the password and the mail go out readable when the server, or someone in between, offers no STARTTLS.
            'mail.mailers.smtp.require_tls' => filled($encryption),
            // Without a stored sender, keep the one from the environment (MAIL_FROM_ADDRESS).
            'mail.from.address' => Setting::get('mail_from_address') ?: config('mail.from.address'),
            'mail.from.name' => Setting::effective('mail_from_name'),
        ]);
    }
}
