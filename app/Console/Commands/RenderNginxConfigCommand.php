<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class RenderNginxConfigCommand extends Command
{
    protected $signature = 'relay:render-nginx {template} {output} {--resolver=} {--resolv-conf=/etc/resolv.conf}';

    protected $description = 'Render the nginx site template with the relay secret, resolver, user agent, APP_URL host and chat port';

    /** nginx and PHP-FPM. On port 80, nginx would pass chat connections to itself, without end. */
    private const USED_PORTS = [80, 9000];

    public function handle(): int
    {
        $template = (string) $this->argument('template');
        $output = (string) $this->argument('output');

        if (! is_file($template)) {
            $this->error("Template not found: {$template}");

            return self::FAILURE;
        }

        $configured = (string) config('relay.dns_resolver');
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_IP) === false) {
            $this->error('DNS_RESOLVER must be an IP address.');

            return self::FAILURE;
        }

        $resolver = $this->resolver();
        if ($resolver === null) {
            $this->error('No resolver: set DNS_RESOLVER or provide a nameserver in the resolv.conf.');

            return self::FAILURE;
        }

        $reverbPort = (string) config('reverb.servers.reverb.port');
        $validPort = filter_var($reverbPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ((string) $validPort !== $reverbPort || in_array($validPort, self::USED_PORTS, true)) {
            $this->error('REVERB_SERVER_PORT must be a port number from 1 to 65535, but not 80 or 9000, which nginx and PHP use.');

            return self::FAILURE;
        }

        $userAgent = addcslashes((string) config('relay.user_agent'), '"\\');

        $rendered = strtr((string) file_get_contents($template), [
            '__RELAY_SECRET__' => (string) config('relay.secret'),
            '__RESOLVER__' => $resolver,
            '__USER_AGENT__' => $userAgent,
            '__REVERB_PORT__' => $reverbPort,
            '__APP_HOST__' => preg_quote((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost')),
        ]);

        // Create with restrictive permissions before the secret is written.
        $old = umask(0177);
        try {
            file_put_contents($output, '');
            chmod($output, 0600);
            file_put_contents($output, $rendered);
        } finally {
            umask($old);
        }

        return self::SUCCESS;
    }

    private function resolver(): ?string
    {
        $explicit = trim((string) $this->option('resolver'));
        if ($explicit !== '') {
            return $explicit;
        }

        $configured = (string) config('relay.dns_resolver');
        if ($configured !== '') {
            return $this->bracketed($configured);
        }

        $file = (string) $this->option('resolv-conf');
        if (! is_readable($file)) {
            return null;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*nameserver\s+(\S+)/', $line, $m)) {
                return $this->bracketed($m[1]);
            }
        }

        return null;
    }

    private function bracketed(string $ip): string
    {
        return str_contains($ip, ':') ? "[{$ip}]" : $ip;
    }
}
