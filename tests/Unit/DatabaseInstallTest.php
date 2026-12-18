<?php

declare(strict_types=1);

use NativePhp\Simulator\AndroidDriver;
use NativePhp\Simulator\AndroidSdk;
use NativePhp\Simulator\Configuration;
use NativePhp\Simulator\Device;
use NativePhp\Simulator\Exceptions\SimulatorException;
use NativePhp\Simulator\IosDriver;
use Tests\Support\RecordingCommand;

it('copies a sqlite file into the ios app container', function () {
    $container = sys_get_temp_dir().'/simulator-ios-'.uniqid('', true);
    $database = $container.'/Library/Application Support/database/database.sqlite';
    mkdir(dirname($database), 0777, true);
    file_put_contents($database, 'old');
    file_put_contents($database.'-wal', 'wal');
    file_put_contents($database.'-shm', 'shm');

    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    $bytes = random_bytes(32);
    file_put_contents($source, $bytes);

    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand($container);
    $driver = new IosDriver(new Device('ios', 'iPhone 17', true), Configuration::resolve(), $command);
    (new ReflectionProperty(IosDriver::class, 'udid'))->setValue($driver, 'UDID');

    try {
        $driver->installDatabase($source);
        $driver->installDatabase($source);

        expect(file_get_contents($database))->toBe($bytes)
            ->and(is_file($database.'-wal'))->toBeFalse()
            ->and(is_file($database.'-shm'))->toBeFalse()
            ->and($command->calls)->toBe([
                ['xcrun', ['simctl', 'terminate', 'UDID', 'com.example.app']],
                ['xcrun', ['simctl', 'get_app_container', 'UDID', 'com.example.app', 'data']],
                ['xcrun', ['simctl', 'terminate', 'UDID', 'com.example.app']],
            ]);
    } finally {
        unlink($source);
        removeTree($container);
    }
});

it('creates the ios database directory', function () {
    $container = sys_get_temp_dir().'/simulator-ios-'.uniqid('', true);
    mkdir($container);
    $database = $container.'/Library/Application Support/database/database.sqlite';
    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    $bytes = random_bytes(32);
    file_put_contents($source, $bytes);

    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand($container);
    $command->failures = ['terminate' => 'No such process'];
    $driver = new IosDriver(new Device('ios', 'iPhone 17', true), Configuration::resolve(), $command);
    (new ReflectionProperty(IosDriver::class, 'udid'))->setValue($driver, 'UDID');

    try {
        $driver->installDatabase($source);

        expect(file_get_contents($database))->toBe($bytes);
    } finally {
        unlink($source);
        removeTree($container);
    }
});

it('creates the ios database directory when simctl phrases it as nothing to terminate', function () {
    // The real-world message on newer Xcode/simctl, distinct from "No such process" above —
    // this is the one that shipped broken: every test failed on a first install until this
    // wording was recognised too.
    $container = sys_get_temp_dir().'/simulator-ios-'.uniqid('', true);
    mkdir($container);
    $database = $container.'/Library/Application Support/database/database.sqlite';
    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    $bytes = random_bytes(32);
    file_put_contents($source, $bytes);

    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand($container);
    $command->failures = ['terminate' => 'Simulator device failed to terminate com.example.app. found nothing to terminate'];
    $driver = new IosDriver(new Device('ios', 'iPhone 17', true), Configuration::resolve(), $command);
    (new ReflectionProperty(IosDriver::class, 'udid'))->setValue($driver, 'UDID');

    try {
        $driver->installDatabase($source);

        expect(file_get_contents($database))->toBe($bytes);
    } finally {
        unlink($source);
        removeTree($container);
    }
});

it('stops installing when the ios app cannot be quit', function () {
    $container = sys_get_temp_dir().'/simulator-ios-'.uniqid('', true);
    mkdir($container);
    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    file_put_contents($source, 'db');

    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand($container);
    $command->failures = ['terminate' => 'Unable to connect to the simulator'];
    $driver = new IosDriver(new Device('ios', 'iPhone 17', true), Configuration::resolve(), $command);
    (new ReflectionProperty(IosDriver::class, 'udid'))->setValue($driver, 'UDID');

    try {
        expect(fn () => $driver->installDatabase($source))->toThrow(SimulatorException::class);
        expect($command->calls)->toHaveCount(1)
            ->and(is_file($container.'/Library/Application Support/database/database.sqlite'))->toBeFalse();
    } finally {
        unlink($source);
        removeTree($container);
    }
});

it('pushes a sqlite file onto the android emulator', function () {
    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand;
    $driver = new AndroidDriver(new Device('android', 'Pixel 8', true), Configuration::resolve(), $command);
    (new ReflectionProperty(AndroidDriver::class, 'serial'))->setValue($driver, 'emulator-5554');

    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    file_put_contents($source, 'db');
    $adb = AndroidSdk::binary('platform-tools/adb', 'adb');
    $database = 'app_storage/persisted_data/database/database.sqlite';

    try {
        $driver->installDatabase($source);
        $first = remoteDatabase($command->calls);
        $command->calls = [];
        $driver->installDatabase($source);
        $second = remoteDatabase($command->calls);

        $shell = $command->calls[2][1][3] ?? '';

        expect($first)->not->toBe($second)
            ->and($first)->toStartWith('/data/local/tmp/pest-simulator-')
            ->and($command->calls)->toHaveCount(3)
            ->and($command->calls[0])->toBe([$adb, ['-s', 'emulator-5554', 'shell', 'am', 'force-stop', 'com.example.app', '&&', 'run-as', 'com.example.app', 'sh', '-c', "'[ -d app_storage/laravel/storage/framework ] || [ ! -d app_storage/laravel ] || rm -rf app_storage/laravel'"]])
            ->and($command->calls[1])->toBe([$adb, ['-s', 'emulator-5554', 'push', $source, $second]])
            ->and($shell)->toContain('chmod 644')
            ->and($shell)->toContain($second)
            ->and($shell)->toContain("mkdir -p 'app_storage/persisted_data/database'")
            ->and($shell)->toContain("cp '{$second}' '{$database}.pest-")
            ->and($shell)->toMatch("#mv -f '{$database}\\.pest-[0-9a-f]{8}' '{$database}'#")
            ->and($shell)->toContain('exit $status')
            // The old write-ahead log goes in the same shell as the copy.
            ->and($shell)->toContain("run-as 'com.example.app' rm -f '{$database}-wal' '{$database}-shm'");
    } finally {
        unlink($source);
    }
});

it('stops installing when the android app cannot be quit', function () {
    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand;
    $command->failures = ['force-stop' => 'device offline'];
    $driver = new AndroidDriver(new Device('android', 'Pixel 8', true), Configuration::resolve(), $command);
    (new ReflectionProperty(AndroidDriver::class, 'serial'))->setValue($driver, 'emulator-5554');
    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    file_put_contents($source, 'db');

    try {
        expect(fn () => $driver->installDatabase($source))->toThrow(SimulatorException::class);
        expect($command->calls)->toHaveCount(1);
    } finally {
        unlink($source);
    }
});

function remoteDatabase(array $calls): string
{
    foreach ($calls as $call) {
        if (($call[1][2] ?? null) === 'push') {
            return $call[1][4];
        }
    }

    throw new RuntimeException('The install did not push a database.');
}

function removeTree(string $path): void
{
    if (is_file($path)) {
        unlink($path);

        return;
    }

    if (! is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        removeTree($path.'/'.$entry);
    }

    rmdir($path);
}

it('stops the ios app launchd still runs when simctl finds nothing to terminate', function () {
    $container = sys_get_temp_dir().'/simulator-ios-'.uniqid('', true);
    mkdir($container);
    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    file_put_contents($source, 'db');

    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand($container);
    $command->failures = ['terminate' => 'Simulator device failed to terminate com.example.app. found nothing to terminate'];
    $lists = 0;
    $command->responder = function (string $binary, array $arguments) use (&$lists): ?string {
        if ($arguments !== ['simctl', 'spawn', 'UDID', 'launchctl', 'list']) {
            return null;
        }

        return ++$lists === 1
            ? "PID\tStatus\tLabel\n31654\t0\tUIKitApplication:com.example.app[7a20][rb-legacy]\n-\t0\tUIKitApplication:com.example.app[11c3][rb-legacy]\n4120\t0\tUIKitApplication:com.example.app.widget[0b2e][rb-legacy]\n"
            : "PID\tStatus\tLabel\n-\t0\tUIKitApplication:com.example.app[11c3][rb-legacy]\n";
    };
    $driver = new IosDriver(new Device('ios', 'iPhone 17', true), Configuration::resolve(), $command);
    (new ReflectionProperty(IosDriver::class, 'udid'))->setValue($driver, 'UDID');

    try {
        $driver->installDatabase($source);

        expect(array_slice($command->calls, 0, 4))->toBe([
            ['xcrun', ['simctl', 'terminate', 'UDID', 'com.example.app']],
            ['xcrun', ['simctl', 'spawn', 'UDID', 'launchctl', 'list']],
            ['xcrun', ['simctl', 'spawn', 'UDID', 'launchctl', 'stop', 'UIKitApplication:com.example.app[7a20][rb-legacy]']],
            ['xcrun', ['simctl', 'spawn', 'UDID', 'launchctl', 'list']],
        ])->and($lists)->toBe(2);
    } finally {
        unlink($source);
        removeTree($container);
    }
});

it('looks no further when simctl finds nothing to terminate and launchd runs no app', function () {
    $container = sys_get_temp_dir().'/simulator-ios-'.uniqid('', true);
    mkdir($container);
    $source = sys_get_temp_dir().'/simulator-source-'.uniqid('', true).'.sqlite';
    file_put_contents($source, 'db');

    Configuration::configure(['bundle_id' => 'com.example.app']);
    $command = new RecordingCommand($container);
    $command->failures = ['terminate' => 'No such process', 'launchctl' => 'spawn failed'];
    $driver = new IosDriver(new Device('ios', 'iPhone 17', true), Configuration::resolve(), $command);
    (new ReflectionProperty(IosDriver::class, 'udid'))->setValue($driver, 'UDID');

    try {
        $driver->installDatabase($source);

        expect(array_slice($command->calls, 0, 3))->toBe([
            ['xcrun', ['simctl', 'terminate', 'UDID', 'com.example.app']],
            ['xcrun', ['simctl', 'spawn', 'UDID', 'launchctl', 'list']],
            ['xcrun', ['simctl', 'get_app_container', 'UDID', 'com.example.app', 'data']],
        ]);
    } finally {
        unlink($source);
        removeTree($container);
    }
});
