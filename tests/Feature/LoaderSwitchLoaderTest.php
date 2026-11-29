<?php

use Illuminate\Support\Facades\Http;
use ServerSuite\Contracts\DaemonFileClient;
use ServerSuite\Contracts\PanelServerOps;
use ServerSuite\Models\ModManagerSetting;
use ServerSuite\Services\LoaderSwitchService;
use ServerSuite\Tests\Fakes\FakeWings;

/** #137: a loader switch records the new loader, and never keeps the old one. */

function lslEgg(string $name): Pterodactyl\Models\Egg
{
    $egg = Pterodactyl\Models\Egg::query()->create(['name' => $name, 'docker_images' => ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21']]);
    Pterodactyl\Models\EggVariable::query()->create(['egg_id' => $egg->id, 'env_variable' => 'MINECRAFT_VERSION', 'default_value' => 'latest']);

    return $egg;
}

beforeEach(function () {
    panelTables();
    Http::fake(['*' => Http::response([], 404)]);   // MCJars: no pin
    $this->server = Pterodactyl\Models\Server::query()->create(['uuid' => 'srv-lsl', 'name' => 'LSL']);
    ModManagerSetting::forServer('srv-lsl')->forceFill(['loader' => 'paper', 'install_path' => '/plugins', 'loader_locked' => true])->save();

    app()->instance(DaemonFileClient::class, new FakeWings());
    $ops = Mockery::mock(PanelServerOps::class)->shouldIgnoreMissing();
    $ops->shouldReceive('runtimeState')->andReturn(['power' => 'offline', 'install' => null]);
    app()->instance(PanelServerOps::class, $ops);
    app()->forgetInstance(LoaderSwitchService::class);
});

it('records Folia, Pufferfish and Forge hybrids', function (string $egg, string $loader, string $path) {
    app(LoaderSwitchService::class)->switchLoader($this->server, lslEgg($egg)->id, '1.21.4', false);

    $s = ModManagerSetting::forServer('srv-lsl')->fresh();
    expect([$s->loader, $s->install_path, (bool) $s->loader_locked])->toBe([$loader, $path, false]);
})->with([
    ['Folia', 'folia', '/plugins'],
    ['Pufferfish', 'pufferfish', '/plugins'],
    ['Mohist', 'forge', '/mods'],
    ['NeoForge', 'neoforge', '/mods'],
]);

it('clears the old loader when the new egg is not recognised', function () {
    app(LoaderSwitchService::class)->switchLoader($this->server, lslEgg('Mystery Server')->id, '1.21.4', false);

    $s = ModManagerSetting::forServer('srv-lsl')->fresh();
    expect([$s->loader, $s->install_path])->toBe([null, null]);
});

it('starts the server again after the reinstall when the switch had to stop it', function () {
    $ops = new ServerSuite\Tests\Fakes\FakePanelServerOps();
    $ops->states['srv-lsl'] = ['power' => 'running', 'install' => null];
    app()->instance(PanelServerOps::class, $ops);
    app()->forgetInstance(LoaderSwitchService::class);
    app()->forgetInstance(ServerSuite\Services\AutoStartService::class);
    $egg = lslEgg('Fabric');

    expect(app(LoaderSwitchService::class)->switchLoader($this->server, $egg->id, '1.21.4', false))->toBe(['status' => 'stopping']);

    // The tab calls again once it is offline; the reinstall then begins.
    $ops->states['srv-lsl'] = ['power' => 'offline', 'install' => null];
    app(LoaderSwitchService::class)->switchLoader($this->server, $egg->id, '1.21.4', false);
    $auto = app(ServerSuite\Services\AutoStartService::class);
    $auto->remember('srv-lsl');

    expect($auto->resume('srv-lsl', 'reinstall'))->toBeTrue()
        ->and(in_array(['power', 'srv-lsl', 'start'], $ops->log, true))->toBeTrue();
});

it('carries the chosen version into the Vanilla and Spigot eggs', function (string $name, string $var) {
    $egg = Pterodactyl\Models\Egg::query()->create(['name' => $name, 'docker_images' => ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21']]);
    Pterodactyl\Models\EggVariable::query()->create(['egg_id' => $egg->id, 'env_variable' => 'SERVER_JARFILE', 'default_value' => 'server.jar']);
    Pterodactyl\Models\EggVariable::query()->create(['egg_id' => $egg->id, 'env_variable' => $var, 'default_value' => 'latest']);

    $env = app(LoaderSwitchService::class)->buildEnvironment($egg->load('variables'), '1.21.8');

    expect($env[$var])->toBe('1.21.8');
})->with([
    ['Vanilla Minecraft', 'VANILLA_VERSION'],
    ['Spigot', 'DL_VERSION'],
]);
