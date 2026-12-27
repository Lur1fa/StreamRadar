<?php

use App\Services\Relay\ImageRelay;
use App\Services\Relay\VideoRelay;

function nginxRenderDir(): string
{
    $dir = sys_get_temp_dir().'/nginx-render-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/site.template', "resolver __RESOLVER__ ipv6=off;\nsecure_link_md5 \"\$k __RELAY_SECRET__\";\nproxy_set_header User-Agent \"__USER_AGENT__\";\n");

    return $dir;
}

test('renders the template with secret, resolver and user agent, mode 0600', function () {
    $dir = nginxRenderDir();

    $this->artisan('relay:render-nginx', [
        'template' => $dir.'/site.template',
        'output' => $dir.'/out.conf',
        '--resolver' => '127.0.0.11',
    ])->assertSuccessful();

    $out = file_get_contents($dir.'/out.conf');
    expect($out)->not->toContain('__')
        ->and($out)->toContain(config('relay.secret'))
        ->and($out)->toContain('resolver 127.0.0.11')
        ->and($out)->toContain(config('relay.user_agent'))
        ->and(substr(sprintf('%o', fileperms($dir.'/out.conf')), -4))->toBe('0600');
});

test('escapes quotes and backslashes in the user agent', function () {
    $dir = nginxRenderDir();
    config(['relay.user_agent' => 'A"B\\C']);

    $this->artisan('relay:render-nginx', [
        'template' => $dir.'/site.template',
        'output' => $dir.'/out.conf',
        '--resolver' => '127.0.0.11',
    ])->assertSuccessful();

    expect(file_get_contents($dir.'/out.conf'))->toContain('"A\\"B\\\\C"');
});

test('takes the first nameserver from resolv.conf and brackets IPv6', function () {
    $dir = nginxRenderDir();
    file_put_contents($dir.'/resolv.conf', "# c\nsearch x\nnameserver fd00::1\nnameserver 1.1.1.1\n");

    $this->artisan('relay:render-nginx', [
        'template' => $dir.'/site.template',
        'output' => $dir.'/out.conf',
        '--resolv-conf' => $dir.'/resolv.conf',
    ])->assertSuccessful();

    expect(file_get_contents($dir.'/out.conf'))->toContain('resolver [fd00::1]');
});

test('DNS_RESOLVER wins over resolv.conf', function (string $value, string $expected) {
    $dir = nginxRenderDir();
    file_put_contents($dir.'/resolv.conf', "nameserver 1.1.1.1\n");
    $_ENV['DNS_RESOLVER'] = $value;
    config(['relay' => require config_path('relay.php')]);
    unset($_ENV['DNS_RESOLVER']);

    $this->artisan('relay:render-nginx', [
        'template' => $dir.'/site.template',
        'output' => $dir.'/out.conf',
        '--resolv-conf' => $dir.'/resolv.conf',
    ])->assertSuccessful();

    expect(file_get_contents($dir.'/out.conf'))->toContain("resolver {$expected} ipv6=off;");
})->with([
    'IPv4' => ['127.0.0.1', '127.0.0.1'],
    'IPv6' => ['fd00::1', '[fd00::1]'],
    'IPv6 in brackets' => ['[fd00::1]', '[fd00::1]'],
    'empty' => ['', '1.1.1.1'],
]);

test('refuses a DNS_RESOLVER that is not an IP address', function (string $value) {
    $dir = nginxRenderDir();
    config(['relay.dns_resolver' => $value]);

    $this->artisan('relay:render-nginx', ['template' => $dir.'/site.template', 'output' => $dir.'/out.conf'])
        ->expectsOutputToContain('DNS_RESOLVER')
        ->assertExitCode(1);

    expect(file_exists($dir.'/out.conf'))->toBeFalse();
})->with(['gluetun', '127.0.0.1; include /etc/passwd']);

test('fails without a resolver or nameserver', function () {
    $dir = nginxRenderDir();
    file_put_contents($dir.'/resolv.conf', "search x\n");

    $this->artisan('relay:render-nginx', [
        'template' => $dir.'/site.template',
        'output' => $dir.'/out.conf',
        '--resolv-conf' => $dir.'/resolv.conf',
    ])->assertExitCode(1);

    expect(file_exists($dir.'/out.conf'))->toBeFalse();
});

test('renders the real site template completely, with image and video relay locations', function () {
    $dir = sys_get_temp_dir().'/nginx-render-'.bin2hex(random_bytes(4));
    mkdir($dir);

    $this->artisan('relay:render-nginx', [
        'template' => base_path('docker/nginx.conf.template'),
        'output' => $dir.'/out.conf',
        '--resolver' => '127.0.0.11',
    ])->assertSuccessful();

    $out = file_get_contents($dir.'/out.conf');
    expect($out)->not->toContain('__')
        ->and($out)->toContain('location ~ "^/relay/img/')
        ->and($out)->toContain('location ~ "^/relay/v/')
        ->and($out)->toContain('secure_link_md5 "$rexp$rhost/$rpath$is_args$args $cookie_sr_relay '.config('relay.secret').'";');
});

test('the nginx video location accepts what VideoRelay signs', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));
    expect(preg_match('#location ~ "(\^/relay/v/[^"]+)" \{#', $template, $m))->toBe(1);
    $regex = '#'.str_replace('#', '\#', $m[1]).'#';

    $url = app(VideoRelay::class)->chunkUrl('https://ab-1.j.cloudfront.hls.ttvnw.net/v1/segment/Cn_A-9.ts?dna=Y', 't', 1797360000);
    $path = parse_url($url, PHP_URL_PATH);

    expect(preg_match($regex, $path, $g))->toBe(1)
        ->and($g['rexp'])->toBe('1797360000')
        ->and($g['rhost'])->toBe('ab-1.j.cloudfront.hls.ttvnw.net')
        ->and($g['rpath'])->toBe('v1/segment/Cn_A-9.ts')
        ->and(preg_match($regex, '/relay/v/AAAAAAAAAAAAAAAAAAAAAA/1797360000/evil.example/x'))->toBe(0);
});

test('every relay location turns an upstream redirect into a 502', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));

    // Each relay location block, from its opening line to the closing brace at four spaces.
    preg_match_all('#^    location ~ "\^/relay/[^\n]*\{\n(.*?)^    \}#ms', $template, $blocks);
    expect($blocks[1])->toHaveCount(3);

    foreach ($blocks[1] as $body) {
        expect($body)->toContain('proxy_intercept_errors on;')
            ->and($body)->toContain('error_page 301 302 303 307 308 =502 @relay_bad_gateway;')
            ->and($body)->not->toContain('error_page 4')
            ->and($body)->not->toContain('error_page 5');
    }

    expect($template)->toMatch('#location @relay_bad_gateway \{\s*return 502;\s*\}#');
});

test('every relay location verifies upstream certificates, with up to three intermediates', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));
    preg_match_all('#^    location ~ "\^/relay/[^\n]*\{\n(.*?)^    \}#ms', $template, $blocks);
    expect($blocks[1])->toHaveCount(3)->each->toContain('proxy_ssl_verify on;');

    // Set once for the server, at four spaces; the locations inherit it.
    expect($template)->toMatch('/^    proxy_ssl_verify_depth 3;$/m')
        ->and(substr_count($template, 'proxy_ssl_verify_depth'))->toBe(1);
});

test('nginx reaches PHP-FPM through a socket that only its user can open', function () {
    $pool = parse_ini_file(base_path('docker/php-fpm-pool.conf'), true, INI_SCANNER_RAW)['www'];

    expect($pool['listen'])->toStartWith('/run/')
        ->and($pool['listen.mode'])->toBe('0600')
        ->and(file_get_contents(base_path('docker/nginx.conf.template')))->toContain("fastcgi_pass unix:{$pool['listen']};");
});

test('proxies only the Reverb WebSocket path, never the publish API', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));

    expect($template)->toMatch('#location /app/ \{[^}]*proxy_pass http://127\.0\.0\.1:__REVERB_PORT__;[^}]*proxy_http_version 1\.1;[^}]*Upgrade \$http_upgrade;[^}]*"upgrade";[^}]*proxy_set_header Cookie "";[^}]*proxy_read_timeout 3600s;#s')
        ->and($template)->not->toContain('location /apps');
});

test('REVERB_SERVER_PORT moves the chat server, its publisher and nginx', function (string $value, string $port) {
    $out = nginxRenderDir().'/out.conf';
    $_ENV['REVERB_SERVER_PORT'] = $value;
    config(['reverb' => require config_path('reverb.php'), 'broadcasting' => require config_path('broadcasting.php')]);
    unset($_ENV['REVERB_SERVER_PORT']);

    $this->artisan('relay:render-nginx', ['template' => base_path('docker/nginx.conf.template'), 'output' => $out, '--resolver' => '127.0.0.11'])->assertSuccessful();

    expect(file_get_contents($out))->toContain("proxy_pass http://127.0.0.1:{$port};")
        ->and(config('reverb.servers.reverb.port'))->toBe($port)
        ->and(config('broadcasting.connections.reverb.options.port'))->toBe($port)
        // An option on the command line would win over the setting.
        ->and(file_get_contents(base_path('docker/supervisord.conf')))->toMatch('/reverb:start --host=127\.0\.0\.1$/m');
})->with([
    'another port' => ['8081', '8081'],
    'empty' => ['', '8080'],
]);

test('refuses a REVERB_SERVER_PORT that the chat server cannot use', function (string $port) {
    $dir = nginxRenderDir();
    config(['reverb.servers.reverb.port' => $port]);

    $this->artisan('relay:render-nginx', ['template' => $dir.'/site.template', 'output' => $dir.'/out.conf', '--resolver' => '127.0.0.11'])
        ->expectsOutputToContain('REVERB_SERVER_PORT')
        ->assertExitCode(1);

    expect(file_exists($dir.'/out.conf'))->toBeFalse();
})->with(['chat', '8081; evil', '+8081', '0', '70000', '80']);

test('the WebSocket only accepts pages of this site', function (string $origin, string $host, bool $refused) {
    config(['app.url' => 'https://radar.example.test:8443']);
    $out = nginxRenderDir().'/out.conf';
    $this->artisan('relay:render-nginx', ['template' => base_path('docker/nginx.conf.template'), 'output' => $out, '--resolver' => '127.0.0.11'])->assertSuccessful();
    $config = file_get_contents($out);

    expect($config)->toMatch('#location /app/ \{[^}]*if \(\$ws_foreign_origin\) \{ return 403; \}#');
    preg_match('#map "\$http_origin \$host" \$ws_foreign_origin \{\s*(.*?)^\}#ms', $config, $map);
    preg_match_all('#"~\*?([^"]+)" 0;#', $map[1], $allowed);
    $accepted = array_filter($allowed[1], fn (string $regex) => preg_match('#'.$regex.'#i', "{$origin} {$host}") === 1);

    expect($allowed[1])->toHaveCount(2)->and($accepted === [])->toBe($refused);
})->with([
    'same host' => ['http://192.168.1.5:8080', '192.168.1.5', false],
    'same IPv6 host' => ['http://[fd00::5]:8080', '[fd00::5]', false],
    'proxy that drops the host' => ['https://radar.example.test:8443', '127.0.0.1', false],
    'other site' => ['https://evil.example', '192.168.1.5', true],
    'name that starts the same' => ['https://radar.example.test.evil.example', 'radar.example.test', true],
    'name that ends the same' => ['https://evil-radar.example.test', 'radar.example.test', true],
    'no origin' => ['', '192.168.1.5', true],
]);

test('every relay location marks responses nosniff and sandboxed, keeping its own headers', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));
    preg_match_all('#^    location ~ "\^/relay/[^\n]*\{\n(.*?)^    \}#ms', $template, $blocks);
    expect($blocks[1])->toHaveCount(3);

    foreach ($blocks[1] as $body) {
        expect($body)->toContain('add_header X-Content-Type-Options nosniff always;')
            ->and($body)->toContain('add_header Content-Security-Policy "default-src \'none\'; sandbox" always;');
    }

    // add_header in a location replaces inherited ones, so each keeps its own.
    expect($blocks[1][0])->toContain('add_header X-Relay-Cache')
        ->and($blocks[1][1])->toContain('add_header X-Relay-Cache')
        ->and($blocks[1][2])->toContain('add_header Cache-Control "private, max-age=60";');
});

test('every other response is nosniff, keeps its referrer and hides server versions', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));

    // Directives of the server itself, at four spaces; locations without add_header inherit them.
    expect($template)->toMatch('/^    add_header X-Content-Type-Options nosniff always;$/m')
        ->toMatch('/^    add_header Referrer-Policy same-origin always;$/m')
        ->toMatch('/^    server_tokens off;$/m')
        ->toMatch('/^    fastcgi_hide_header X-Powered-By;$/m');
});

test('the nginx video location accepts CloudFront hosts and forwards Range', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));
    preg_match('#location ~ "(\^/relay/v/[^"]+)" \{\n(.*?)^    \}#ms', $template, $m);
    $regex = '#'.str_replace('#', '\#', $m[1]).'#';

    $url = app(VideoRelay::class)->chunkUrl('https://d2nvs31859zcd8.cloudfront.net/abc/chunked/0.mp4', 't', 1797360000);

    expect(preg_match($regex, parse_url($url, PHP_URL_PATH), $g))->toBe(1)
        ->and($g['rhost'])->toBe('d2nvs31859zcd8.cloudfront.net')
        ->and(preg_match($regex, '/relay/v/AAAAAAAAAAAAAAAAAAAAAA/1797360000/cloudfront.net.evil.example/x'))->toBe(0)
        ->and(preg_match($regex, '/relay/v/AAAAAAAAAAAAAAAAAAAAAA/1797360000/a.b.cloudfront.net/x'))->toBe(0)
        ->and($m[2])->toContain('proxy_set_header Range $http_range;')
        ->and($m[2])->toContain('proxy_set_header If-Range $http_if_range;');
});

test('nginx template allows panels.twitch.tv', function () {
    $template = file_get_contents(base_path('docker/nginx.conf.template'));
    preg_match_all('#location ~ "(\^/relay/img/[^"]+)" \{#', $template, $m);
    expect($m[1])->toHaveCount(2);
    // The second image location is the general one; the first serves live previews only.
    $regex = '#'.str_replace('#', '\#', $m[1][1]).'#';

    $path = app(ImageRelay::class)->url('https://panels.twitch.tv/panel-207813352-image-8eb3a80c-a98d-4ef4-8fa8-995811fccb6e');
    expect(preg_match($regex, $path, $g))->toBe(1)
        ->and($g['rhost'])->toBe('panels.twitch.tv')
        ->and($g['rpath'])->toBe('panel-207813352-image-8eb3a80c-a98d-4ef4-8fa8-995811fccb6e');

    // nginx and the PHP fallback accept the same hosts.
    foreach (config('relay.image_hosts') as $host) {
        expect(preg_match($regex, "/relay/img/AAAAAAAAAAAAAAAAAAAAAA/{$host}/x.png"))->toBe(1, $host);
    }
    expect(preg_match($regex, '/relay/img/AAAAAAAAAAAAAAAAAAAAAA/panels.twitch.tv.evil.example/x.png'))->toBe(0);
});
