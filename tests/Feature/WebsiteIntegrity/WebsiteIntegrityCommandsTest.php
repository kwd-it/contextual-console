<?php

use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Core\Services\WebsiteIntegrity\WebsiteInspectionService;
use App\Domains\Housebuilder\WebsiteIntegrity\DevelopmentMonitorConfig;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Tests\Support\WebsiteIntegrity\Scenario;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:10:00', 'UTC'));
    Sleep::fake();
    $this->source = Scenario::source();
    $this->configFile = tempnam(sys_get_temp_dir(), 'wi').'.json';
    file_put_contents($this->configFile, json_encode(Scenario::config([Scenario::development('meadow-view', 'Meadow View')])));
});

afterEach(function () {
    Carbon::setTestNow();
    @unlink($this->configFile);
});

it('is switched off by default', function () {
    expect(config('website_integrity.enabled'))->toBeFalse();

    $this->artisan('contextual-console:website-integrity:inspect', ['--all' => true])
        ->expectsOutputToContain('switched off')
        ->assertExitCode(1);

    $this->artisan('contextual-console:website-integrity:inspect', ['--scheduled' => true])->assertExitCode(0);
    expect(WebsiteInspectionRun::count())->toBe(0);
});

it('does not schedule inspections unless the feature is switched on', function () {
    $events = collect(app(Schedule::class)->events());
    expect($events->contains(fn ($e) => str_contains((string) $e->command, 'website-integrity')))->toBeFalse();

    config()->set('website_integrity.enabled', true);
    require base_path('routes/console.php');

    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'website-integrity:inspect --scheduled'));
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('10 6 * * *')
        ->and($event->timezone)->toBe(config('app.schedule_timezone'))
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('stores a new configuration disabled and in observation mode', function () {
    $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--file' => $this->configFile])
        ->expectsOutputToContain('Configuration is valid (1 page(s))')
        ->assertExitCode(0);

    $monitor = WebsiteMonitor::first();
    expect($monitor->enabled)->toBeFalse()
        ->and($monitor->mode)->toBe(WebsiteMonitor::MODE_OBSERVE)
        ->and($monitor->config_hash)->toHaveLength(64);

    $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--enable' => true, '--mode' => 'report'])->assertExitCode(0);
    expect($monitor->fresh()->enabled)->toBeTrue()->and($monitor->fresh()->mode)->toBe('report');

    $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--disable' => true])->assertExitCode(0);
    expect($monitor->fresh()->enabled)->toBeFalse();
});

it('rejects an invalid configuration without storing it', function () {
    $config = Scenario::config([Scenario::development('meadow-view', 'Meadow View', ['url' => 'https://elsewhere.example.test/x/'])]);
    file_put_contents($this->configFile, json_encode($config));

    $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--file' => $this->configFile])
        ->expectsOutputToContain('must be an http(s) URL on one of site.allowed_hosts')
        ->assertExitCode(1);

    expect(WebsiteMonitor::count())->toBe(0);
});

it('validates configuration safely', function (array $mutate, string $error) {
    $config = array_replace_recursive(Scenario::config([
        Scenario::development('meadow-view', 'Meadow View'),
        Scenario::development('orchard-rise', 'Orchard Rise'),
    ]), $mutate);

    expect(implode(' ', DevelopmentMonitorConfig::validate($config)))->toContain($error);
})->with([
    'host with a scheme' => [['site' => ['allowed_hosts' => ['https://homes.example.test']]], 'site.allowed_hosts'],
    'credentials in a URL' => [['developments' => [1 => ['url' => 'https://user:pass@homes.example.test/x/']]], 'developments[1].url'],
    'duplicate keys' => [['developments' => [1 => ['key' => 'meadow-view']]], 'is duplicated'],
    'required script off the allowed hosts' => [['site' => ['required_scripts' => ['https://cdn.other.test/gtm.js']]], 'site.required_scripts'],
    'exception without a reason' => [['exceptions' => [['development' => 'meadow-view', 'rule' => 'postcode_structured_data']]], 'reason is required'],
    'exception for an unknown rule' => [['exceptions' => [['development' => 'meadow-view', 'rule' => 'anything', 'reason' => 'x']]], 'rule must be one of'],
    'bad postcode' => [['developments' => [0 => ['expected_postcode' => 'NOT A POSTCODE']]], 'expected_postcode'],
    'unknown selector' => [['selectors' => ['opening_hours' => '.hours']], 'not a known selector'],
]);

it('limits the number of pages per site', function () {
    $developments = array_map(fn ($i) => Scenario::development('d'.$i, 'Development '.$i), range(1, 61));

    expect(implode(' ', DevelopmentMonitorConfig::validate(Scenario::config($developments), 60)))->toContain('the limit is 60');
});

it('inspects enabled monitors and refuses disabled ones unless forced', function () {
    config()->set('website_integrity.enabled', true);
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $monitor = Scenario::monitor($this->source, Scenario::config([Scenario::development('meadow-view', 'Meadow View')]), enabled: false);
    $renderer = Scenario::renderer();
    $renderer->set('meadow-view', Scenario::page('meadow-view', [Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AA')], null, Scenario::visible('From £410,000', 'ZZ1 1AA')));

    $this->artisan('contextual-console:website-integrity:inspect', ['source' => 'example-homes'])
        ->expectsOutputToContain('disabled for that source')
        ->assertExitCode(1);

    $this->artisan('contextual-console:website-integrity:inspect', ['--all' => true])->expectsOutputToContain('No enabled website monitors')->assertExitCode(0);

    $this->artisan('contextual-console:website-integrity:inspect', ['source' => 'example-homes', '--force' => true])
        ->expectsOutputToContain('status=completed')
        ->assertExitCode(0);

    $monitor->update(['enabled' => true]);
    $this->artisan('contextual-console:website-integrity:inspect', ['--scheduled' => true])
        ->expectsOutputToContain('Evidence retention')
        ->assertExitCode(0);

    expect(WebsiteInspectionRun::pluck('trigger')->all())->toBe(['manual', 'scheduled']);
});

it('runs one inspection at a time', function () {
    config()->set('website_integrity.enabled', true);
    Scenario::monitor($this->source, Scenario::config([Scenario::development('meadow-view', 'Meadow View')]));
    Scenario::renderer();

    $lock = Cache::lock(WebsiteInspectionService::LOCK_KEY, 60);
    $lock->get();

    $this->artisan('contextual-console:website-integrity:inspect', ['--all' => true])
        ->expectsOutputToContain('Another website inspection is running')
        ->assertExitCode(1);

    $lock->release();
    expect(WebsiteInspectionRun::count())->toBe(0);
});

it('removes old evidence but keeps the latest capture of each finding', function () {
    config()->set('website_integrity.enabled', true);
    config()->set('website_integrity.evidence.retention_days', 30);
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $monitor = Scenario::monitor($this->source, Scenario::config([Scenario::development('meadow-view', 'Meadow View')]));
    $renderer = Scenario::renderer();
    $renderer->set('meadow-view', Scenario::page('meadow-view', [Scenario::entity('meadow-view', 'Meadow View', 355000, 'ZZ1 1AA')], null, Scenario::visible('From £410,000', 'ZZ1 1AA')));
    Scenario::inspect($monitor);

    Carbon::setTestNow(now()->addDays(45));
    $result = app(\App\Core\Services\WebsiteIntegrity\WebsiteEvidenceRetention::class)->prune(now());

    expect($result['captures'])->toBe(1)
        ->and(\App\Core\Models\WebsitePageCapture::count())->toBe(1)
        ->and(\App\Core\Models\WebsiteFinding::first()->lastCapture)->not->toBeNull();
});

it('keeps the documented example configuration valid', function () {
    $config = json_decode((string) file_get_contents(base_path('docs/examples/website-integrity.example.json')), true);

    expect(DevelopmentMonitorConfig::validate($config))->toBe([]);
});
