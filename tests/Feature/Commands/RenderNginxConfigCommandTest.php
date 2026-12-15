<?php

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
