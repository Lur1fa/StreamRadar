<?php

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
