<?php

use App\Jobs\UpdateUserUuid;
use App\Models\NodeRoute;
use App\Models\User;
use App\Services\ClashService;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

beforeEach(function () {
    config(['subscription.content_store' => 'array', 'subscription.lock_store' => 'array']);
});

test('clash subscription keeps yaml route compatibility', function () {
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => (string) Str::uuid(),
    ]);
    NodeRoute::factory()->create([
        'name' => 'Tokyo',
        'server' => 'tokyo.example.com',
        'port' => 443,
        'rate' => 1,
        'enabled' => true,
    ]);
    app(SubscriptionService::class)->warmCache($user);

    $response = $this->get(route('subscription.clash', ['uuid' => $user->uuid]));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename=yap.yaml')
        ->assertHeader('Content-Type', 'application/x-yaml')
        ->assertHeader('Subscription-Userinfo', 'upload=0; download=0; total=70368744177664; expire=612894867');

    $content = $response->getContent();
    $config = Yaml::parse($content);
    $final_rule_index = array_search('MATCH,Proxy', $config['rules'], true);
    $direct_rules = [
        'DOMAIN-SUFFIX,servicewechat.com,DIRECT',
        'DOMAIN-SUFFIX,wechat.com,DIRECT',
        'DOMAIN-SUFFIX,local,DIRECT',
        'DOMAIN-SUFFIX,localhost,DIRECT',
        'DOMAIN-SUFFIX,localhost.localdomain,DIRECT',
        'DOMAIN-SUFFIX,localdomain,DIRECT',
        'DOMAIN-SUFFIX,home.arpa,DIRECT',
        'IP-CIDR,127.0.0.0/8,DIRECT,no-resolve',
        'IP-CIDR,10.0.0.0/8,DIRECT,no-resolve',
        'IP-CIDR,100.64.0.0/10,DIRECT,no-resolve',
        'IP-CIDR,169.254.0.0/16,DIRECT,no-resolve',
        'IP-CIDR,172.16.0.0/12,DIRECT,no-resolve',
        'IP-CIDR,192.168.0.0/16,DIRECT,no-resolve',
        'IP-CIDR6,::1/128,DIRECT,no-resolve',
        'IP-CIDR6,fc00::/7,DIRECT,no-resolve',
        'IP-CIDR6,fe80::/10,DIRECT,no-resolve',
        'GEOIP,PRIVATE,DIRECT',
    ];

    expect($content)
        ->toContain('proxies:')
        ->and($config['proxies'][0]['name'])->toBe('Tokyo[1x]')
        ->and($content)
        ->toContain('server: tokyo.example.com')
        ->toContain('uuid: '.$user->uuid)
        ->and($config['dns']['enable'])->toBeFalse()
        ->and($final_rule_index)->toBeInt()
        ->and($config['rules'])->toHaveCount(count(array_unique($config['rules'])));

    foreach ($direct_rules as $direct_rule) {
        $direct_rule_index = array_search($direct_rule, $config['rules'], true);

        expect($direct_rule_index)
            ->toBeInt()
            ->toBeLessThan($final_rule_index);
    }
});

test('public clash template excludes deployment-specific routes', function () {
    $template = Yaml::parseFile(resource_path('clash-conf-template.yaml'));
    $deployment_rules = [
        'DOMAIN-SUFFIX,router.asus.com,DIRECT',
        'DOMAIN-SUFFIX,synology.me,DIRECT',
        'DOMAIN-SUFFIX,internal,DIRECT',
        'DOMAIN-SUFFIX,microsoftvvare.net,DIRECT',
        'IP-CIDR,17.0.0.0/8,DIRECT,no-resolve',
    ];

    expect($template)->toBeArray();

    foreach ($deployment_rules as $deployment_rule) {
        expect($template['rules'])->not->toContain($deployment_rule);
    }
});

test('universal subscription returns base64 encoded vmess links', function () {
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => (string) Str::uuid(),
    ]);
    NodeRoute::factory()->create([
        'name' => 'Tokyo',
        'server' => 'tokyo.example.com',
        'port' => 443,
        'rate' => 1,
        'enabled' => true,
    ]);
    app(SubscriptionService::class)->warmCache($user);

    $response = $this->get(route('subscription.universal', ['uuid' => $user->uuid]));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename=yap.txt')
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

    $links = explode("\n", trim(base64_decode($response->getContent())));
    $payload = json_decode(base64_decode(Str::after($links[0], 'vmess://')), true);

    expect($links[0])->toStartWith('vmess://')
        ->and($payload)->toMatchArray([
            'v' => '2',
            'ps' => 'Tokyo[1x]',
            'add' => 'tokyo.example.com',
            'port' => '443',
            'id' => $user->uuid,
            'aid' => '0',
            'scy' => 'auto',
            'net' => 'tcp',
            'type' => 'none',
            'tls' => '',
        ]);
});

test('invalid users cannot access subscriptions', function () {
    $user = User::factory()->create([
        'balance' => 0,
        'uuid' => (string) Str::uuid(),
    ]);

    $this->get(route('subscription.clash', ['uuid' => $user->uuid]))->assertNotFound();
    $this->get(route('subscription.universal', ['uuid' => $user->uuid]))->assertNotFound();
});

test('valid users receive subscriptions on demand before cache is built', function () {
    Bus::fake();
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => (string) Str::uuid(),
    ]);

    $this->get(route('subscription.clash', ['uuid' => $user->uuid]))->assertOk();
    $this->get(route('subscription.universal', ['uuid' => $user->uuid]))->assertOk();

    Bus::assertNotDispatched('App\\Jobs\\GenerateClashProfileLink');
});

test('dashboard includes clash and universal subscription urls', function () {
    $this->withoutVite();
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => (string) Str::uuid(),
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Dashboard')
        ->where('clashUrl', route('subscription.clash', ['uuid' => $user->uuid]))
        ->where('universalSubscriptionUrl', route('subscription.universal', ['uuid' => $user->uuid]))
    );
});

test('gen sub link command overwrites fixed subscription cache keys', function () {
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => (string) Str::uuid(),
    ]);
    NodeRoute::factory()->create([
        'name' => 'Tokyo',
        'server' => 'tokyo.example.com',
        'port' => 443,
        'rate' => 1,
        'enabled' => true,
    ]);

    $service = app(SubscriptionService::class);
    $clash_key = $service->cacheKey($user, SubscriptionService::FORMAT_CLASH);
    $universal_key = $service->cacheKey($user, SubscriptionService::FORMAT_UNIVERSAL);
    Cache::forever($clash_key, 'stale clash');
    Cache::forever($universal_key, 'stale universal');

    $this->artisan('app:gen-sub-link-command')
        ->expectsOutput('Rebuilt subscription cache.')
        ->assertSuccessful();

    expect($service->cacheKey($user, SubscriptionService::FORMAT_CLASH))->toBe($clash_key)
        ->and($service->cacheKey($user, SubscriptionService::FORMAT_UNIVERSAL))->toBe($universal_key)
        ->and(Cache::get($clash_key)['content'])->toContain('uuid: '.$user->uuid)
        ->and(base64_decode(Cache::get($universal_key)['content']))->toContain('vmess://');
});

test('gen sub link command forgets invalid user subscription caches', function () {
    $user = User::factory()->create([
        'balance' => 0,
        'uuid' => (string) Str::uuid(),
    ]);
    NodeRoute::factory()->create([
        'name' => 'Tokyo',
        'server' => 'tokyo.example.com',
        'port' => 443,
        'rate' => 1,
        'enabled' => true,
    ]);

    $service = app(SubscriptionService::class);
    $clash_key = $service->cacheKey($user, SubscriptionService::FORMAT_CLASH);
    $universal_key = $service->cacheKey($user, SubscriptionService::FORMAT_UNIVERSAL);
    Cache::forever($clash_key, 'stale clash');
    Cache::forever($universal_key, 'stale universal');

    $this->artisan('app:gen-sub-link-command')
        ->expectsOutput('Rebuilt subscription cache.')
        ->assertSuccessful();

    expect(Cache::has($clash_key))->toBeFalse()
        ->and(Cache::has($universal_key))->toBeFalse();
});

test('clash generation fails when yaml customizer fails', function () {
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => (string) Str::uuid(),
    ]);
    $server = NodeRoute::factory()->create([
        'name' => 'Tokyo',
        'server' => 'tokyo.example.com',
        'port' => 443,
        'rate' => 1,
        'enabled' => true,
    ]);

    expect(fn () => (new ClashService(
        $user,
        base_path('tests/Fixtures/ClashYamlCustomizerThrows.php'),
    ))->genConf(collect([$server])))
        ->toThrow(RuntimeException::class, 'Customizer failed.');
});

test('uuid rotation clears fixed subscription caches before async rebuild', function () {
    Bus::fake();
    Notification::fake();

    $old_uuid = (string) Str::uuid();
    $new_uuid = (string) Str::uuid();
    $user = User::factory()->create([
        'balance' => 1,
        'uuid' => $old_uuid,
    ]);

    $service = app(SubscriptionService::class);
    $clash_key = $service->cacheKey($user, SubscriptionService::FORMAT_CLASH);
    $universal_key = $service->cacheKey($user, SubscriptionService::FORMAT_UNIVERSAL);
    Cache::forever($clash_key, 'old uuid '.$old_uuid);
    Cache::forever($universal_key, 'old uuid '.$old_uuid);

    (new UpdateUserUuid($user, null, $old_uuid, $new_uuid))->handle($service);

    $user->refresh();

    expect($user->uuid)->toBe($new_uuid)
        ->and(Cache::has($clash_key))->toBeFalse()
        ->and(Cache::has($universal_key))->toBeFalse();
});

test('both subscription formats advertise additional entries for eligible routes', function () {
    $user = User::factory()->create(['balance' => 1, 'uuid' => (string) Str::uuid()]);
    $route = NodeRoute::factory()->create(['enabled' => true, 'rate' => 1.8, 'for_low_priority' => false]);
    $path = tempnam(sys_get_temp_dir(), 'subscription-entries-');
    config(['subscription.route_entries_path' => $path]);

    try {
        file_put_contents($path, '{}');
        $service = app(SubscriptionService::class);
        $service->warmCache($user);
        file_put_contents($path, json_encode([$route->id => [
            ['name' => 'Singapore', 'server' => 'sg.example.test', 'port' => 12345],
        ]], JSON_THROW_ON_ERROR));

        $clash = Yaml::parse($service->content($user, SubscriptionService::FORMAT_CLASH));
        expect($clash['proxies'][1])->toMatchArray(['name' => 'Singapore[1.8x]', 'server' => 'sg.example.test', 'port' => 12345, 'uuid' => $user->uuid]);
        $links = explode("\n", trim(base64_decode($service->content($user, SubscriptionService::FORMAT_UNIVERSAL))));
        $alias = json_decode(base64_decode(Str::after($links[1], 'vmess://')), true);
        expect($alias)->toMatchArray(['ps' => 'Singapore[1.8x]', 'add' => 'sg.example.test', 'port' => '12345', 'id' => $user->uuid]);

        $route->update(['enabled' => false]);
        expect(Yaml::parse($service->content($user, SubscriptionService::FORMAT_CLASH))['proxies'])->toBeEmpty();
    } finally {
        unlink($path);
    }
});

test('both subscription formats fall back to the original entry when additional entries are invalid', function (string $invalid_entries) {
    $user = User::factory()->create(['balance' => 1]);
    $route = NodeRoute::factory()->create([
        'enabled' => true,
        'name' => 'Tokyo',
        'server' => 'tokyo.example.test',
        'port' => 443,
        'rate' => 1.8,
    ]);
    $path = tempnam(sys_get_temp_dir(), 'subscription-entries-');
    config(['subscription.route_entries_path' => $path]);

    try {
        file_put_contents($path, json_encode([$route->id => [
            ['name' => 'Singapore', 'server' => 'sg.example.test', 'port' => 12345],
        ]], JSON_THROW_ON_ERROR));
        $service = app(SubscriptionService::class);
        $service->warmCache($user);

        file_put_contents($path, str_replace('ROUTE_ID', (string) $route->id, $invalid_entries));

        $clash = Yaml::parse($service->content($user, SubscriptionService::FORMAT_CLASH));
        expect($clash['proxies'])->toHaveCount(1)
            ->and($clash['proxies'][0])->toMatchArray(['name' => 'Tokyo[1.8x]', 'server' => 'tokyo.example.test', 'port' => 443]);

        $links = explode("\n", trim(base64_decode($service->content($user, SubscriptionService::FORMAT_UNIVERSAL))));
        $proxy = json_decode(base64_decode(Str::after($links[0], 'vmess://')), true);
        expect($links)->toHaveCount(1)
            ->and($proxy)->toMatchArray(['ps' => 'Tokyo[1.8x]', 'add' => 'tokyo.example.test', 'port' => '443']);
    } finally {
        unlink($path);
    }
})->with([
    'invalid JSON' => '{"ROUTE_ID":',
    'invalid route structure' => '{"ROUTE_ID":{"name":"Singapore","server":"sg.example.test","port":12345}}',
    'missing server' => '{"ROUTE_ID":[{"name":"Singapore","port":12345}]}',
    'out-of-range port' => '{"ROUTE_ID":[{"name":"Singapore","server":"sg.example.test","port":65536}]}',
]);
