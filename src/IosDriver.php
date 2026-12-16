<?php

declare(strict_types=1);

namespace NativePhp\Simulator;

use Closure;
use NativePhp\Simulator\Exceptions\CompanionUnresponsive;
use NativePhp\Simulator\Exceptions\SimulatorException;
use NativePhp\Simulator\Grpc\Client;
use NativePhp\Simulator\Grpc\Protobuf;

/**
 * @phpstan-import-type OpenPrompt from Driver
 *
 * @internal
 */
final class IosDriver implements Driver
{
    use RemembersReadiness;
    use RestoresSettings;

    /** @var array<string, true> */
    private static array $built = [];

    /**
     * Whether this driver built and installed the app since freshlyInstalled() was last
     * asked.
     */
    private bool $freshlyInstalled = false;

    private static ?int $companionPid = null;

    private static ?string $companionSimulator = null;

    private static ?string $workerSimulator = null;

    private static bool $hardwareKeyboard = false;

    /** @var array<string, true> */
    private static array $correctionsOff = [];

    /** @var array<string, true> */
    private static array $wiped = [];

    private const CALL_TIMEOUT_FLOOR_SECONDS = 10.0;

    /** No app has this bundle id, so resetting its location changes nothing. */
    private const LOCATION_WARM_UP_BUNDLE = 'dev.nativephp.simulator.warmup';

    private ?string $udid = null;

    private ?string $dataContainer = null;

    private ?int $recordingPid = null;

    private ?int $locationWarmUpPid = null;

    private ?Client $client = null;

    /** @var array{0: float, 1: float} */
    private array $viewport = [390.0, 844.0];

    /**
     * Set when the plugin turned the Simulator but idb could not read how it was turned.
     * There idb also takes touches in the upright screen's points, while the accessibility
     * tree reports the turned app's own. See upright().
     */
    private bool $turnUnread = false;

    /** @var array<string, list<OpenPrompt>> keyed by Simulator */
    private array $openPrompts = [];

    /** @var array<string, int> keyed by Simulator */
    private array $promptLookupFailures = [];

    /**
     * Whether text() has typed since the last touch, swipe, Back, return key, or URL. Then
     * the field still has its focus and no keyboard covers it, and text() skips both waits:
     * for Screen::paced(), which types a key at a time, they cost every key after the first
     * three more reads.
     */
    private bool $typing = false;

    public function __construct(
        private readonly Device $device,
        private readonly Configuration $configuration,
        private readonly Command $command = new Command,
        private readonly Socket $socket = new Socket,
    ) {}

    public function ensureReady(): void
    {
        $parallel = Worker::parallel();

        if ($parallel) {
            $this->bootForWorker();
        } elseif (self::$ready !== $this) {
            // Booting shuts the other Simulators down. If anything after that fails, the
            // driver trusted until now would skip its boot path against one that is off.
            self::$ready = null;
            $this->bootShared();
        }

        $this->turnOffTextCorrections();
        $client = $this->client;
        $this->startCompanion();

        if ($this->client !== $client) {
            $this->connectKeyboard();
            $this->warmUpReader();
        }

        $this->buildOnce();

        if (! $parallel) {
            self::$ready = $this;
        }
    }

    /**
     * How long a new companion's first read may take to start idb's reader in the Simulator.
     */
    private const READER_WARM_UP_SECONDS = 90.0;

    /**
     * The first read a new companion makes starts idb's reader inside the Simulator. On CI's
     * macOS runner, right after the build, that took 45 seconds of the first test's 60: two
     * reads ran out of time and one could not reach the reader, while the "Open in" prompt
     * waited to be answered. Reading here, before the app is built, pays for it while no step
     * is waiting. It reads again only while the reader is still starting: a read that ran out
     * of time, or could not reach the reader. Any other answer, even an error, means it is up.
     */
    private function warmUpReader(): void
    {
        $deadline = microtime(true) + self::READER_WARM_UP_SECONDS;

        do {
            try {
                $this->accessibilityJson();

                return;
            } catch (SimulatorException $exception) {
                $message = $exception->getMessage();

                if (! str_contains($message, 'did not answer in time') && ! str_contains($message, 'guest reader failed')) {
                    return;
                }
            }

            // A reader that is still starting can fail at once, so the next read waits a little.
            usleep(250_000);
        } while (microtime(true) < $deadline);
    }

    /**
     * Asks simctl rather than the companion, which can outlive its Simulator. When simctl
     * itself cannot answer, the failure that led here is the one worth reporting.
     */
    private function alive(): bool
    {
        try {
            $json = $this->command->run('xcrun', ['simctl', 'list', 'devices', 'available', '-j']);
        } catch (SimulatorException) {
            return true;
        }

        return in_array($this->udid, array_column(SimulatorList::booted($json), 'udid'), true);
    }

    private function bootShared(): void
    {
        $restartForKeyboard = $this->connectHardwareKeyboard();
        $json = $this->command->run('xcrun', ['simctl', 'list', 'devices', 'available', '-j']);
        $booted = SimulatorList::booted($json);
        $bootedNames = array_column($booted, 'name');

        foreach (BootPlan::shutdowns($this->device->named, $this->device->name, $bootedNames) as $name) {
            $this->command->run('xcrun', ['simctl', 'shutdown', SimulatorList::udidFor($json, $name)]);
        }

        if (! $this->device->named && count($bootedNames) === 1) {
            $this->udid = $booted[0]['udid'];
            $wiped = $this->wipeSimulator($this->udid);

            if ($wiped || $restartForKeyboard) {
                if (! $wiped) {
                    $this->command->run('xcrun', ['simctl', 'shutdown', $this->udid]);
                }

                $this->command->run('xcrun', ['simctl', 'boot', $this->udid]);
                $this->command->run('xcrun', ['simctl', 'bootstatus', $this->udid, '-b']);
                $this->warmUpLocation();
            }
        } else {
            $this->udid = SimulatorList::udidFor($json, $this->device->name);
            $alreadyBooted = in_array($this->device->name, $bootedNames, true);
            $wiped = $this->wipeSimulator($this->udid);

            if ($wiped) {
                $alreadyBooted = false;
            }

            if ($wiped || BootPlan::shouldBoot($this->device->named, $this->device->name, $bootedNames) || ($restartForKeyboard && $alreadyBooted)) {
                if ($alreadyBooted) {
                    $this->command->run('xcrun', ['simctl', 'shutdown', $this->udid]);
                }

                $this->command->run('xcrun', ['simctl', 'boot', $this->udid]);
                $this->command->run('xcrun', ['simctl', 'bootstatus', $this->udid, '-b']);
                $udid = $this->udid;
                $command = $this->command;
                Shutdown::defer(function () use ($command, $udid): void {
                    try {
                        $command->run('xcrun', ['simctl', 'shutdown', $udid]);
                    } catch (SimulatorException) {
                    }
                });
                $this->warmUpLocation();
            }
        }
    }

    private function bootForWorker(): void
    {
        if ($this->udid !== null && self::$workerSimulator === $this->udid) {
            return;
        }

        $this->releaseWorkerSimulator();
        $restartForKeyboard = $this->connectHardwareKeyboard();
        $json = $this->command->run('xcrun', ['simctl', 'list', 'devices', 'available', '-j']);
        $name = $this->device->name.' '.Worker::nameSuffix();
        $source = SimulatorList::named($json, $this->device->name);

        if ($source === null) {
            throw new SimulatorException("No Simulator named [{$this->device->name}] is installed.");
        }

        $existing = SimulatorList::named($json, $name, $source['runtime']);

        if (Arguments::wantsWipe() && ! isset(self::$wiped[$name])) {
            if ($existing !== null) {
                DeviceWipe::deleteSimulator($this->command, $existing['udid']);
                $existing = null;
            }

            self::$wiped[$name] = true;
        }

        foreach (SimulatorList::devices($json) as $device) {
            if ($device['name'] !== $name || $device['runtime'] === $source['runtime']) {
                continue;
            }

            DeviceWipe::deleteSimulator($this->command, $device['udid']);
        }

        if ($existing === null) {
            $this->udid = trim($this->command->run('xcrun', ['simctl', 'clone', $source['udid'], $name]));
            $state = 'Shutdown';
        } else {
            $this->udid = $existing['udid'];
            $state = $existing['state'];
        }

        self::$workerSimulator = $this->udid;
        $booted = $state === 'Booted';

        if ($booted && $restartForKeyboard) {
            $this->command->run('xcrun', ['simctl', 'shutdown', $this->udid]);
            $booted = false;
        }

        if (! $booted) {
            $this->command->run('xcrun', ['simctl', 'boot', $this->udid]);
        }

        // A leftover whose state is already Booted can still be mid-boot.
        $this->command->run('xcrun', ['simctl', 'bootstatus', $this->udid, '-b']);

        $simulator = $this->udid;
        $command = $this->command;
        Shutdown::defer(function () use ($command, $simulator): void {
            self::shutdownSimulator($command, $simulator);
        });
        $this->warmUpLocation();
    }

    private function releaseWorkerSimulator(): void
    {
        if (self::$workerSimulator === null) {
            return;
        }

        $simulator = self::$workerSimulator;
        self::$workerSimulator = null;
        self::shutdownSimulator($this->command, $simulator);
    }

    private function wipeSimulator(string $udid): bool
    {
        if (! Arguments::wantsWipe() || isset(self::$wiped[$udid])) {
            return false;
        }

        DeviceWipe::eraseSimulator($this->command, $udid);
        self::$wiped[$udid] = true;

        return true;
    }

    private static function shutdownSimulator(Command $command, string $simulator): void
    {
        try {
            $command->run('xcrun', ['simctl', 'shutdown', $simulator]);
        } catch (SimulatorException) {
        }
    }

    /**
     * simctl openurl waits for the app to take the link, and gives up with ETIMEDOUT
     * (NSPOSIXErrorDomain code 60) when its launch is slow. On CI's macOS runner that
     * happened in three of nine runs, while the app went on launching. The steps after it
     * wait for the screen, and say what they saw if it never came.
     */
    public function open(string $url): void
    {
        $this->typing = false;

        try {
            $this->recovering(fn () => $this->command->run('xcrun', ['simctl', 'openurl', $this->udid(), $url]));
        } catch (SimulatorException $exception) {
            if (! str_contains($exception->getMessage(), 'NSPOSIXErrorDomain, code=60')) {
                throw $exception;
            }

            VerboseLog::note("openurl timed out while the app launched; the steps wait for {$url}");
        }
    }

    /**
     * Stopping the app takes down what it presented: an alert, a share sheet, the photo
     * picker. So when the database copy is about to stop it, there is nothing to do. When
     * the test keeps the app running, one of those left in front is closed the same way,
     * and the link that opens the screen starts the app again.
     */
    public function closeSystemUi(bool $stopping): void
    {
        if ($stopping) {
            return;
        }

        try {
            $presented = AccessibilityTree::systemUi($this->describe());
        } catch (SimulatorException) {
            return;
        }

        if ($presented !== null) {
            VerboseLog::note("{$presented} was left over the app; stopping the app");
            $this->terminate();
        }
    }

    public function installDatabase(string $sqlitePath): void
    {
        $this->recovering(fn () => $this->copyDatabase($sqlitePath));
    }

    private function copyDatabase(string $sqlitePath): void
    {
        $this->terminate();
        $this->writeAppFile($sqlitePath, 'database/database.sqlite');
        $this->deleteAppFile('database/database.sqlite-wal');
        $this->deleteAppFile('database/database.sqlite-shm');
    }

    public function pushAppFile(string $local, string $relative): void
    {
        $this->recovering(fn () => $this->writeAppFile($local, $relative));
    }

    public function pullAppFile(string $relative, string $local): bool
    {
        self::refuseEscape($relative);

        // No container: the app is not installed, so it has no files.
        try {
            $source = $this->appFile($relative);
        } catch (SimulatorException) {
            return false;
        }

        clearstatcache(true, $source);

        if (! is_file($source)) {
            return false;
        }

        if (! @copy($source, $local)) {
            throw new SimulatorException("Could not copy [{$relative}] out of the app's storage into [{$local}].");
        }

        return true;
    }

    public function appFilesDigest(array $files): ?string
    {
        $hash = hash_init('md5');

        try {
            foreach ($files as $relative => $bytes) {
                $path = $this->appFile($relative);
                clearstatcache(true, $path);

                if (! is_file($path)) {
                    hash_update($hash, "-\n");

                    continue;
                }

                hash_update($hash, filesize($path)."\n".(string) file_get_contents($path, length: max(0, $bytes)));
            }
        } catch (SimulatorException) {
            return null;
        }

        return hash_final($hash);
    }

    public function removeAppFile(string ...$relatives): void
    {
        $this->recovering(function () use ($relatives): void {
            foreach ($relatives as $relative) {
                $this->deleteAppFile($relative);
            }
        });
    }

    public function tailAppFiles(array $reads): array
    {
        return array_map(fn (array $read): ?array => $this->tailAppFile($read['pattern'], $read['offset'], $read['from']), $reads);
    }

    public function tailAppFile(string $pattern, ?int $offset, ?string $from = null): ?array
    {
        try {
            $root = $this->appFile('');
        } catch (SimulatorException) {
            return null;
        }

        clearstatcache();
        $newest = null;

        foreach (glob($root.ltrim($pattern, '/')) ?: [] as $path) {
            if (is_file($path) && ($newest === null || filemtime($path) > filemtime($newest))) {
                $newest = $path;
            }
        }

        if ($newest === null) {
            return null;
        }

        $path = substr($newest, strlen($root));
        $file = @fopen($newest, 'rb');

        if ($file === false) {
            throw new SimulatorException("Could not read [{$path}] in the app's storage.");
        }

        try {
            $stat = fstat($file);
            $size = $stat === false ? 0 : $stat['size'];
            $bytes = '';

            if ($offset !== null) {
                fseek($file, $path === $from && $offset <= $size ? $offset : 0);
                $bytes = stream_get_contents($file);
            }
        } finally {
            fclose($file);
        }

        return ['path' => $path, 'size' => $size, 'bytes' => is_string($bytes) ? $bytes : ''];
    }

    /**
     * The Simulator's data container is a directory on this Mac, so a file goes in with a
     * plain copy. It is copied beside its name and renamed over it, which is atomic, so an
     * app that reads the file while it runs never reads half of it.
     */
    private function writeAppFile(string $local, string $relative): void
    {
        $destination = $this->appFile($relative);
        $directory = dirname($destination);

        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new SimulatorException("Could not create [{$directory}].");
        }

        $temporary = $destination.'.pest-'.bin2hex(random_bytes(4));

        // A copy that fails partway leaves what it wrote, so it is removed either way.
        if (! @copy($local, $temporary)) {
            @unlink($temporary);

            throw new SimulatorException("Could not copy [{$local}] into [{$destination}].");
        }

        if (! @rename($temporary, $destination)) {
            @unlink($temporary);

            throw new SimulatorException("Could not copy [{$local}] into [{$destination}].");
        }
    }

    private function deleteAppFile(string $relative): void
    {
        $path = $this->appFile($relative);

        if (is_file($path) && ! unlink($path)) {
            throw new SimulatorException("Could not remove [{$path}].");
        }
    }

    /**
     * A `..` would leave the container, onto this Mac's own disk.
     */
    private static function refuseEscape(string $relative): void
    {
        if (in_array('..', explode('/', $relative), true)) {
            throw new SimulatorException("[{$relative}] leaves the app's storage.");
        }
    }

    /**
     * Where a file under the app's `Library/Application Support/` is on this Mac.
     */
    private function appFile(string $relative): string
    {
        self::refuseEscape($relative);

        return $this->dataContainer().'/Library/Application Support/'.ltrim($relative, '/');
    }

    private function terminate(): void
    {
        try {
            $this->command->run('xcrun', ['simctl', 'terminate', $this->udid(), $this->configuration->bundleId()]);
        } catch (SimulatorException $exception) {
            // The app was never running, which is the ordinary case on a first install — not
            // a failure to install over it. simctl's wording for that isn't stable across
            // versions: older Xcodes say "No such process", newer ones say "found nothing to
            // terminate". Without both, a run on whichever version says the one this wasn't
            // written for throws on every single test.
            $message = strtolower($exception->getMessage());

            if (! str_contains($message, 'no such process') && ! str_contains($message, 'nothing to terminate')) {
                throw $exception;
            }

            $this->stopLeftover();
        }
    }

    /**
     * simctl can say there is nothing to terminate while the app is still on screen. On
     * GitHub's macOS runner it did that for the first app a link started after the one
     * native:run launched, in two runs of two. The test then copied its database under
     * the running app, and the link went to that app, which stayed on the last test's
     * screen. launchd inside the Simulator still lists the app, and stops it. Each launch
     * is its own job: UIKitApplication:<bundle id>[<tag>][rb-legacy], with a pid while it
     * runs.
     */
    private function stopLeftover(): void
    {
        $deadline = microtime(true) + self::LEFTOVER_SECONDS;

        while (true) {
            try {
                $jobs = $this->command->run('xcrun', ['simctl', 'spawn', $this->udid(), 'launchctl', 'list']);
            } catch (SimulatorException) {
                return;
            }

            $labels = self::runningJobs($jobs, $this->configuration->bundleId());

            if ($labels === [] || microtime(true) >= $deadline) {
                return;
            }

            VerboseLog::note('simctl found nothing to terminate, and launchd still runs '.implode(', ', $labels).'; stopping it');

            foreach ($labels as $label) {
                try {
                    $this->command->run('xcrun', ['simctl', 'spawn', $this->udid(), 'launchctl', 'stop', $label]);
                } catch (SimulatorException) {
                }
            }

            usleep(250_000);
        }
    }

    private const LEFTOVER_SECONDS = 5.0;

    /**
     * The app's jobs that have a process, from `launchctl list`: a pid, a status, and a
     * label, split by tabs.
     *
     * @return list<string>
     */
    private static function runningJobs(string $jobs, string $bundle): array
    {
        $labels = [];

        foreach (explode("\n", $jobs) as $line) {
            $columns = preg_split('/\s+/', trim($line), 3);

            if ($columns === false || count($columns) < 3 || ! ctype_digit($columns[0])) {
                continue;
            }

            if (str_starts_with($columns[2], "UIKitApplication:{$bundle}[")) {
                $labels[] = $columns[2];
            }
        }

        return $labels;
    }

    public function describe(?string $treePath = null): array
    {
        $json = $this->accessibilityJson($treePath);

        [$width, $height] = AccessibilityTree::viewport($json);

        if ($width > 0 && $height > 0) {
            $this->viewport = [$width, $height];
        }

        return AccessibilityTree::summarize($json);
    }

    private function accessibilityJson(?string $treePath = null): string
    {
        $payload = $this->client()->unary('accessibility_info', Hid::accessibilityInfo());
        $json = Protobuf::stringField($payload, 1);

        if ($treePath !== null) {
            file_put_contents($treePath, $json);
        }

        return $json;
    }

    /**
     * A real finger holds a touch down for a beat before lifting it; a bare down+up with no
     * gap between them is how long a purely synthetic tap takes instead, and for some
     * controls that gap is load-bearing.
     *
     * First tried as two separate `stream()` calls (each its own HTTP/2 connection) with a
     * `usleep()` between them. That fixed a plain `<native:toggle>` — not inside any
     * scroll-view or sheet — at 150ms (80ms did not), which never flipped under an
     * instantaneous tap. It did NOT fix a `<native:chip>` inside a horizontal
     * `<native:scroll-view>`, tried up to 300ms: plausibly because two separate connections
     * never read as one continuous touch session to begin with, so no amount of delay
     * between them could matter.
     *
     * `streamPaced()` (see Client.php) fixes that: one connection, written to incrementally
     * with a real gap mid-body, so whatever continuity a scroll view's gesture arbitration
     * needs survives. At 400ms this fixed the chip AND, as a bonus nobody was chasing,
     * fixed two previously-unrelated mysteries in the same investigation: a plain "Cancel"
     * button and a multiline field, both inside a `<native:bottom-sheet>`, which a 500ms
     * hold under the OLD two-connection method never touched. A plain `<native:toggle>`
     * (LightingSchedule's "Run this schedule" switch), also previously fixed by the OLD
     * method at 150ms, keeps working under this one too.
     *
     * Important caveat, found AFTER first declaring the above "fixed": all three — chip,
     * sheet, switch — are reliable on an otherwise-idle machine but measurably flaky under
     * heavy host contention (tested at a sustained load average of 60-100 on a 10-core Mac,
     * driven by an unrelated video call + remote-desktop session). 200ms was tried as a
     * possible fix (on the theory a shorter hold avoids iOS's long-press/haptic-touch
     * gesture arbitration window) and made things WORSE, not better, so this isn't a
     * duration problem — it's host scheduling jitter affecting the real wall-clock gap
     * `streamPaced()` depends on. No in-plugin fix for that is known; treat it as the same
     * class of risk as the existing TimezonePicker keyboard flake, not a regression.
     *
     * One case is NOT explained by load: a generic pressable (`SegmentEditor`'s rename
     * disclosure) on a screen with its own complex custom-drawn gesture surface (the dynamic
     * shelf board — lights, dividers, drag-to-place) failed 150ms through 1.5s under both
     * methods, and failed 3/3 again under streamPaced at 400ms in the SAME heavily-loaded
     * conditions where chip/sheet/switch were each passing some fraction of their runs —
     * i.e. this one is deterministic, not just another casualty of the host contention
     * above. Current best guess is that surface's own gesture recognizer is claiming the
     * touch before the disclosure's tap gesture ever sees it. Genuinely unresolved; no
     * write test exists for it in SegmentEditorTest.
     *
     * Correction, found when Client.php moved from the curl binary to ext-curl: the
     * named-pipe version of `streamPaced()` never paused mid-body. curl reads a
     * `--data-binary @file` source to the end before it even connects, so every tap above
     * went out as an instantaneous down+up, only 400ms late, and everything recorded above
     * was measured under that. With the hold now real on the wire (the companion logs the
     * two touches ~400ms apart), re-checked on an iPhone 17 Pro Simulator under a load
     * average of 10-45: LightingSchedule's "Run this schedule" switch failed 3/3 under the
     * old send and passed 4/4 under this one, and the "Wed" chip inside a horizontal
     * `<native:scroll-view>` passed under both.
     */
    private const TAP_HOLD_MICROSECONDS = 400_000;

    public function tap(float $x, float $y): void
    {
        $this->touch(Hid::tap(...$this->upright($x, $y)), self::TAP_HOLD_MICROSECONDS);
    }

    public function press(float $x, float $y, float $seconds = 0.8): void
    {
        $this->touch(Hid::tap(...$this->upright($x, $y)), (int) round($seconds * 1_000_000));
    }

    /**
     * A point in the turned app, as idb takes it. Where idb can read how the Simulator is
     * turned, it takes the app's own points: an iPhone 17 Pro on iOS 26.5 tapped the
     * landscape tree's points as they were. Where it cannot, as on GitHub's macOS runner
     * (iOS 26.4, "CoreDevice capability not supported") and a local iOS 27.2 Simulator, a
     * tap at the landscape tree's "Controls" (95,154) landed three rows down, on "Items":
     * idb had taken it as a point on the upright screen. The plugin turns landscape
     * counter-clockwise, so the app's top edge lies along the upright screen's right edge.
     *
     * @return array{0: float, 1: float}
     */
    private function upright(float $x, float $y): array
    {
        [$width, $height] = $this->viewport;

        if (! $this->turnUnread || $width <= $height) {
            return [$x, $y];
        }

        return [$height - $y, $x];
    }

    /**
     * @param  list<string>  $touch  a touch's down and up
     */
    private function touch(array $touch, int $holdMicroseconds): void
    {
        $this->typing = false;
        $this->releasing([$touch], fn () => $this->client()->streamPaced('hid', $touch, $holdMicroseconds));
    }

    /**
     * A paced call sends its downs and ups apart, so one that fails part-way (a dropped
     * connection, an error status) can leave a down without its up: a finger still on the
     * glass, or a key auto-repeating or Shift held, for whatever runs next. Let go of
     * everything the strokes press before letting the failure through. Not when the
     * companion has stopped answering, though: the release would only wait out the same
     * silence, doubling how long the failure takes to arrive.
     *
     * @param  list<list<string>>  $strokes
     * @param  Closure(): mixed  $send
     */
    private function releasing(array $strokes, Closure $send): void
    {
        try {
            $send();
        } catch (CompanionUnresponsive $exception) {
            throw $exception;
        } catch (SimulatorException $exception) {
            try {
                $this->client()->stream('hid', Hid::releases($strokes));
            } catch (SimulatorException) {
            }

            throw $exception;
        }
    }

    public function swipe(float $x1, float $y1, float $x2, float $y2, float $seconds = 0.3): void
    {
        $this->typing = false;
        [$x1, $y1] = $this->upright($x1, $y1);
        [$x2, $y2] = $this->upright($x2, $y2);
        $this->client()->stream('hid', Hid::swipe($x1, $y1, $x2, $y2, $seconds), $seconds);
    }

    public function back(): void
    {
        $this->typing = false;
        [$width, $height] = $this->viewport();
        [$x1, $y1, $x2, $y2] = Gesture::back($width, $height);
        [$x1, $y1] = $this->upright($x1, $y1);
        [$x2, $y2] = $this->upright($x2, $y2);
        // A flick from the bezel is read as a scroll. Back needs a slow drag.
        $this->client()->stream('hid', Hid::swipe($x1, $y1, $x2, $y2, 0.6), 0.6);
    }

    public function clear(int $characters = 40): void
    {
        $this->client()->stream('hid', Hid::selectAll());
        $this->client()->stream('hid', Hid::backspace());
    }

    public function enter(): void
    {
        $this->typing = false;
        $this->client()->stream('hid', Hid::enter());
    }

    /**
     * `Hid::text()` turns a multi-character piece into many key down/up events (more per
     * character once Shift is involved), and `stream()` writes all of them onto the wire
     * back-to-back with no gap at all — curl hands the whole body to one write(). That is
     * faster than the Simulator's own keyboard can keep up with: confirmed on real
     * hardware that typing "Talk Talk" into a plain `<native:text-field>` silently landed
     * as "Talk", "Spirit Of Eden" as "Spirit", and "Tokyo" (no space at all, so not a
     * word-boundary thing) as "To" — always a clean prefix, never reordered or corrupted,
     * which is the signature of an input queue dropping whatever arrives once it's full
     * rather than any character-level corruption. Reproduced identically under heavy host
     * load, under an idle host, and on a freshly `--wipe`d Simulator, so it isn't the
     * contention class of flake documented on `tap()` above — the burst itself is too fast
     * regardless of the host.
     *
     * `streamPaced()` already exists for exactly this shape of problem (see Client.php) and
     * takes an arbitrary message list, not just a tap's down+up pair — so the same named-pipe
     * mechanism that gives a tap's two events real wall-clock continuity also works here,
     * putting a real gap between every key event `Hid::text()` produces. 20ms is far below
     * `TAP_HOLD_MICROSECONDS` (that one is about iOS gesture arbitration, a different
     * mechanism) — just enough for the keyboard's own event queue to keep up without making
     * a sentence take seconds to type.
     *
     * This fully fixed a single-field case end to end (a plain `native:model` search field,
     * one `type()` call, nothing typed before or after it) — confirmed going from reliably
     * failing to reliably passing on real hardware. It only partially helped a harder case:
     * two `native:model` fields typed back to back with no settle between them (a
     * `type('Artist', 'Talk Talk')` immediately followed by `type('Title', 'Spirit Of
     * Eden')`), where both fields still truncate, just less. Tried 60ms on that same case
     * expecting it to help further and it did the opposite — WORSE truncation ("Ta", "Spiri"
     * — short of even 20ms's result), which rules out "not enough gap yet" as the whole
     * story: a longer per-key gap makes each `type()` call take proportionally longer in
     * wall-clock time, and something tied to elapsed time (not event count) seems to start
     * working against it past a point. Only one run was tried at each value, so treat the
     * 60ms result as a signal to stop turning this dial blindly, not as a proven curve.
     *
     * Current best guess for the back-to-back case: it's a second, different bug layered on
     * top of the one this fixes — `native:model` round-trips the field's value to the server
     * on every change and re-applies whatever comes back, and the project's own memory
     * already documents this exact mechanism losing fast typing when a round trip lands
     * late (originally found with `#[Poll]`, but a plain per-keystroke `native:model`
     * round-trip is the same race without needing a poll at all). Consistent with what's
     * typed into the FIRST field (no poll, no prior round trip in flight) still truncating
     * at a fixed point regardless of this gap. Not chased further here — would need either
     * reproducing it against a field with no `native:model` round-trip at all, or adding a
     * settle between `type()` calls, to tell apart from a residual pacing issue.
     *
     * Correction (see the one on `TAP_HOLD_MICROSECONDS`): the named-pipe version never
     * paced these keys either. It waited out every gap, then sent the same back-to-back
     * burst, so the 20ms and 60ms results above were really delays before that burst.
     * With the gap now real, AddRecordTest's back-to-back case ("Talk Talk" then "Spirit
     * Of Eden") settled on the second `type()` attempt for the first field and the first
     * attempt for the second, in each of two runs. The old send used all three attempts
     * on both fields without ever settling, in each of two runs.
     */
    private const TEXT_KEY_GAP_MICROSECONDS = 20_000;

    public function text(string $text): void
    {
        if ($text === '') {
            return;
        }

        $typing = $this->typing;

        if (! $typing) {
            $this->awaitFocus();
        }

        foreach (IosText::pieces($text) as $piece) {
            if (IosText::paste($piece)) {
                $this->insertSymbol($piece);

                // The key after a symbol gets the same gap as the keys inside a piece. Sent
                // 4ms after Shift-2, the "e" of "ada@example.com" was lost on CI's runner, in
                // each of three tries.
                usleep(self::TEXT_KEY_GAP_MICROSECONDS);

                continue;
            }

            $keys = Hid::keystrokes($piece);
            $this->releasing($keys, fn () => $this->client()->streamStrokes('hid', $keys, self::TEXT_KEY_GAP_MICROSECONDS));
        }

        if (! $typing) {
            $this->closeKeyboard();
        }

        $this->typing = true;
    }

    public function resendsLateAnswers(): bool
    {
        return true;
    }

    /**
     * A field that was just tapped spends about half a second taking focus, and the app
     * answers nothing until it has: on an iPhone 17 Pro Simulator the first accessibility
     * read after the tap took ~0.55s where later ones took ~0.1s. Keys sent in that window
     * were lost mid-word. CollectShine's "Garage shelf" landed as "Gage shelf" in about
     * half of fresh runs, and `type()`'s settle check then waited out its whole window
     * before retrying. Typing after two matching reads lost nothing in 8 of 8 runs.
     *
     * So the first key waits until two reads in a row return the same tree, for up to 2
     * seconds. A read that fails ends the wait rather than the typing.
     */
    private function awaitFocus(): void
    {
        $deadline = microtime(true) + 2.0;
        $previous = null;

        while (microtime(true) < $deadline) {
            try {
                $current = $this->describe();
            } catch (SimulatorException) {
                return;
            }

            if ($current === $previous) {
                return;
            }

            $previous = $current;
            usleep(100_000);
        }
    }

    /**
     * The software keyboard does not turn Shift-2 into @, whichever field
     * is focused, and a tap on a key reported below the display hits the
     * home indicator and dismisses it. A key that is actually on the glass
     * is tapped. Otherwise the hardware keyboard, connected before boot,
     * types the character.
     */
    private function insertSymbol(string $character): void
    {
        $json = $this->accessibilityJson();
        [$width, $height] = AccessibilityTree::viewport($json);

        if ($width > 0 && $height > 0) {
            $this->viewport = [$width, $height];
        }

        $point = AccessibilityTree::keyPoint($json, $character, $this->viewport[0], $this->viewport[1]);

        if ($point !== null) {
            $this->tap($point[0], $point[1]);

            return;
        }

        try {
            $this->client()->stream('hid', Hid::text($character));

            return;
        } catch (SimulatorException) {
        }

        $this->command->input('xcrun', ['simctl', 'pbcopy', $this->udid()], $character);
        usleep(100_000);
        $this->client()->stream('hid', Hid::paste());
    }

    /**
     * The software keyboard ignores Shift-2. The preference is read when
     * the simulator launches, so a simulator that is already up has to
     * boot again. A simulator booted after the preference was turned on
     * does not.
     */
    private function connectHardwareKeyboard(): bool
    {
        if (self::$hardwareKeyboard) {
            return false;
        }

        try {
            $current = trim($this->command->run('defaults', ['read', 'com.apple.iphonesimulator', 'ConnectHardwareKeyboard']));
        } catch (SimulatorException) {
            $current = '';
        }

        if (in_array($current, ['1', 'YES', 'true'], true)) {
            self::$hardwareKeyboard = true;

            return false;
        }

        try {
            $this->command->run('defaults', ['write', 'com.apple.iphonesimulator', 'ConnectHardwareKeyboard', '-bool', 'YES']);
        } catch (SimulatorException) {
            return false;
        }

        self::$hardwareKeyboard = true;

        return true;
    }

    private const KEYBOARD_PREFERENCES = 'com.apple.keyboard.preferences';

    /**
     * Settings > General > Keyboard, and its Hardware Keyboard page, as iOS 26's TextInput
     * reads them. Keys typed through the companion count as a hardware keyboard's, and with
     * these on, an iPhone 17 Pro Simulator (iOS 26.5) typed "teh quick brown fox. its done"
     * into a field as "The quick brown fox. It’sdone", and quotes and dashes came out curly
     * and long. The software keyboard's own switches are off too, for while it is on screen.
     */
    private const TEXT_CORRECTIONS = [
        'KeyboardAutocorrection',
        'KeyboardAutocapitalization',
        'KeyboardCheckSpelling',
        'KeyboardPrediction',
        'KeyboardInlineCompletion',
        'KeyboardPeriodShortcut',
        'HWKeyboardAutocorrection',
        'HWKeyboardAutocapitalization',
        'HWKeyboardPeriodShortcut',
        'SmartQuotesEnabled',
        'SmartDashesEnabled',
    ];

    /**
     * Turns off whatever changes typed text, once per Simulator per run. The keyboard reads
     * these when the app starts, so the next launch types exactly what it is sent, without
     * restarting the Simulator. Only the switches not already off are written.
     */
    private function turnOffTextCorrections(): void
    {
        $simulator = $this->udid();

        if (isset(self::$correctionsOff[$simulator])) {
            return;
        }

        try {
            $current = $this->command->run('xcrun', ['simctl', 'spawn', $simulator, 'defaults', 'export', self::KEYBOARD_PREFERENCES, '-']);
        } catch (SimulatorException) {
            $current = '';
        }

        foreach (self::TEXT_CORRECTIONS as $key) {
            if (preg_match('/<key>'.preg_quote($key, '/').'<\/key>\s*<false\/>/', $current) === 1) {
                continue;
            }

            try {
                $this->command->run('xcrun', ['simctl', 'spawn', $simulator, 'defaults', 'write', self::KEYBOARD_PREFERENCES, $key, '-bool', 'NO']);
            } catch (SimulatorException) {
            }
        }

        self::$correctionsOff[$simulator] = true;
    }

    /**
     * Without Simulator.app, nothing connects the hardware keyboard that its preference
     * above asks for, and iOS shows the software keyboard over the lower part of the screen
     * whenever a field has focus. Turning it on through the companion parks the software
     * keyboard below the display at once, with no restart. False when the companion could
     * not do it.
     */
    private function connectKeyboard(): bool
    {
        try {
            $this->client()->unary('setting', Hid::hardwareKeyboard());
        } catch (SimulatorException) {
            return false;
        }

        return true;
    }

    /**
     * A software keyboard still on the glass after typing covers what the next tap is for:
     * the sample app's Save button sat under it, and a tap there typed a letter instead.
     * Connecting the hardware keyboard parks it below the display, as Android's closes. The
     * field keeps its focus and its text.
     */
    private function closeKeyboard(): void
    {
        if (! $this->keyboardShown() || ! $this->connectKeyboard()) {
            return;
        }

        $deadline = microtime(true) + 2.0;

        while (microtime(true) < $deadline && $this->keyboardShown()) {
            usleep(100_000);
        }
    }

    /**
     * Whether a key of the software keyboard is on the display. A parked keyboard is still
     * in the tree, with its keys below the bottom edge.
     *
     * @phpstan-impure
     */
    private function keyboardShown(): bool
    {
        try {
            $elements = $this->describe();
        } catch (SimulatorException) {
            return false;
        }

        foreach ($elements as $element) {
            if (($element['role'] ?? null) === 'Key' && is_array($element['center'] ?? null) && (float) $element['center'][1] < $this->viewport[1]) {
                return true;
            }
        }

        return false;
    }

    private function dataContainer(): string
    {
        if ($this->dataContainer !== null) {
            return $this->dataContainer;
        }

        $bundle = $this->configuration->bundleId();
        $container = rtrim(trim($this->command->run('xcrun', [
            'simctl', 'get_app_container', $this->udid(), $bundle, 'data',
        ])), '/');

        if ($container === '') {
            throw new SimulatorException("No data container for [{$bundle}].");
        }

        return $this->dataContainer = $container;
    }

    public function viewport(): array
    {
        return $this->viewport;
    }

    /**
     * The bottom 34 points of an iPhone with no home button belong to the home indicator. A
     * scroll view draws under it, and a tap there does not reach the app: on an iPhone 17
     * Pro Simulator, CollectShine's "Use this record" button (centre 863.5 of 874) did
     * nothing 2 times out of 2, and the same tap landed once the row was scrolled up.
     *
     * Those iPhones are the ones more than twice as tall as they are wide (402x874), and
     * an iPhone with a home button is not (375x667). iPads and landscape keep the whole
     * viewport: nothing has been measured there.
     */
    public function homeIndicator(): float
    {
        [$width, $height] = $this->viewport;

        return $height > $width * 2 ? 34.0 : 0.0;
    }

    public function screenshot(string $path): void
    {
        $this->command->run('xcrun', ['simctl', 'io', $this->udid(), 'screenshot', $path]);
    }

    public function startRecording(string $path): void
    {
        // record() comes before screen(), and simctl started against a Simulator that has
        // gone writes nothing without failing here.
        $this->revive();
        $this->recordingPid = $this->command->start('xcrun', [
            'simctl', 'io', $this->udid(), 'recordVideo', '--codec=h264', '--force', $path,
        ], $this->recordingLog());
    }

    public function stopRecording(): void
    {
        if ($this->recordingPid === null) {
            return;
        }

        $pid = $this->recordingPid;
        $this->recordingPid = null;
        // simctl writes the movie when this process receives SIGINT.
        $this->command->interrupt($pid);
    }

    public function grant(array $services): void
    {
        $this->recovering(fn () => $this->privacy('grant', $services));
    }

    public function revoke(array $services): void
    {
        $this->recovering(fn () => $this->privacy('revoke', $services));
    }

    /**
     * @param  list<string>  $services
     */
    private function privacy(string $action, array $services): void
    {
        $bundle = $this->configuration->bundleId();

        foreach (Permissions::targets('ios', $services) as $service) {
            if ($service === 'location') {
                $this->awaitLocationWarmUp();
            }

            Permissions::attempt(fn () => $this->command->run('xcrun', [
                'simctl', 'privacy', $this->udid(), $action, $service, $bundle,
            ]));
        }
    }

    /**
     * The first location call after a boot waits for the Simulator's location service:
     * 57 to 168 seconds on an iPhone 17 Pro, and 79 on an idle machine. The calls after
     * it take 0.2. This pays that wait in the background while the app builds, instead of
     * in the first test's grant.
     */
    private function warmUpLocation(): void
    {
        try {
            $this->locationWarmUpPid = $this->command->start('xcrun', [
                'simctl', 'privacy', $this->udid(), 'reset', 'location', self::LOCATION_WARM_UP_BUNDLE,
            ], '/dev/null');
        } catch (SimulatorException) {
            $this->locationWarmUpPid = null;
        }
    }

    private function awaitLocationWarmUp(): void
    {
        if ($this->locationWarmUpPid === null) {
            return;
        }

        $pid = $this->locationWarmUpPid;
        $this->locationWarmUpPid = null;
        $started = microtime(true);
        $finished = $this->command->wait($pid, Command::DEVICE_TIMEOUT);
        VerboseLog::write(microtime(true) - $started, $finished ? 'done' : 'running', 'location warm-up pid '.$pid);
    }

    public function captureLogs(string $directory): array
    {
        try {
            return $this->pullAppFile('storage/logs/laravel.log', $directory.'/laravel.log') ? [$directory.'/laravel.log'] : [];
        } catch (SimulatorException) {
            return [];
        }
    }

    public function appearance(?string $mode): void
    {
        $mode = $mode === null ? null : DeviceState::appearance($mode);
        $this->recovering(fn () => $this->ui('appearance', $mode, 'light'));
    }

    public function textSize(?string $size): void
    {
        $category = $size === null ? null : DeviceState::textSize('ios', $size);
        $this->recovering(fn () => $this->ui('content_size', $category, 'large'));
    }

    /**
     * idb reads an orientation back counting from UNKNOWN (1 is portrait), and sets one
     * counting from PORTRAIT (0). What is held is the number set_orientation takes.
     */
    public function orientation(?string $orientation): void
    {
        $turn = match ($orientation === null ? null : DeviceState::orientation($orientation)) {
            null => null,
            'portrait' => '0',
            'landscape' => '2',
        };

        $this->recovering(fn () => $this->setting(
            'orientation',
            $turn,
            function (): string {
                // Some Simulators cannot say how they are turned. On GitHub's macos-26 runner
                // get_orientation fails with "CoreDevice capability not supported", and on an
                // iOS 27.2 Simulator that has just booted it timed out waiting for CoreDevice.
                // set_orientation worked on both. A phone Simulator boots in portrait, so that
                // is what is put back.
                try {
                    $current = Protobuf::intField($this->client()->unary('get_orientation', ''), 1);
                } catch (CompanionUnresponsive $unresponsive) {
                    throw $unresponsive;
                } catch (SimulatorException) {
                    $this->turnUnread = true;

                    return '0';
                }

                return (string) ($current >= 1 && $current <= 4 ? $current - 1 : 0);
            },
            function (string $turn): void {
                $this->client()->unary('set_orientation', Protobuf::varintField(1, (int) $turn));
            },
        ));
    }

    /**
     * One `simctl ui` option. Read back, it can say `unknown` or `unsupported`, which
     * cannot be written back, so the platform default stands in for those.
     */
    private function ui(string $option, ?string $value, string $default): void
    {
        $this->setting(
            $option,
            $value,
            function () use ($option, $default): string {
                $current = trim($this->command->run('xcrun', ['simctl', 'ui', $this->udid(), $option]));

                return preg_match('/^[a-z-]+$/', $current) === 1 && ! in_array($current, ['unknown', 'unsupported'], true)
                    ? $current
                    : $default;
            },
            function (string $value) use ($option): void {
                $this->command->run('xcrun', ['simctl', 'ui', $this->udid(), $option, $value]);
            },
        );
    }

    /**
     * simctl cannot read a location back, so letting one go clears it, as the Simulator's
     * Features > Location > None does.
     */
    public function location(?array $coordinates): void
    {
        $this->recovering(fn () => $this->command->run('xcrun', $coordinates === null
            ? ['simctl', 'location', $this->udid(), 'clear']
            : ['simctl', 'location', $this->udid(), 'set', DeviceState::number($coordinates[0]).','.DeviceState::number($coordinates[1])]));
    }

    public function statusBar(bool $fixed): void
    {
        $this->recovering(fn () => $this->command->run('xcrun', $fixed
            ? [
                'simctl', 'status_bar', $this->udid(), 'override',
                '--time', '9:41',
                '--dataNetwork', 'wifi',
                '--wifiMode', 'active',
                '--wifiBars', '3',
                '--cellularMode', 'active',
                '--cellularBars', '4',
                '--operatorName', '',
                '--batteryState', 'charged',
                '--batteryLevel', '100',
            ]
            : ['simctl', 'status_bar', $this->udid(), 'clear']));
    }

    /**
     * simctl has no Home button, so the companion presses it. `simctl launch` brings the
     * app that is still running back as it was.
     */
    public function background(float $seconds): void
    {
        $this->client()->stream('hid', Hid::home());
        usleep((int) round(max(0.0, $seconds) * 1_000_000));
        $this->command->run('xcrun', ['simctl', 'launch', $this->udid(), $this->configuration->bundleId()]);
    }

    public function relaunch(): void
    {
        $this->typing = false;
        $this->command->run('xcrun', [
            'simctl', 'launch', '--terminate-running-process', $this->udid(), $this->configuration->bundleId(),
        ]);
    }

    public function addMedia(string $path): void
    {
        $this->recovering(fn () => $this->command->run('xcrun', ['simctl', 'addmedia', $this->udid(), $path]));
    }

    /**
     * The Simulator answers biometric prompts through Darwin notifications, posted inside
     * the device with notifyutil. A match or a failure is posted for both a finger (Touch
     * ID) and a face (Face ID): the device only listens for its own sensor, so the other
     * one is ignored. Enrolling first is safe to repeat, and an app that finds nothing
     * enrolled never shows the prompt at all.
     */
    private const BIOMETRIC_ENROLLMENT = 'com.apple.BiometricKit.enrollmentChanged';

    private const BIOMETRIC_SENSORS = ['com.apple.BiometricKit_Sim.fingerTouch', 'com.apple.BiometricKit_Sim.pearl'];

    public function biometric(string $action): void
    {
        $this->recovering(function () use ($action): void {
            $this->notify(['-s', self::BIOMETRIC_ENROLLMENT, '1']);
            $this->notify(['-p', self::BIOMETRIC_ENROLLMENT]);

            if ($action === 'enroll') {
                return;
            }

            foreach (self::BIOMETRIC_SENSORS as $sensor) {
                $this->notify(['-p', $sensor.($action === 'match' ? '.match' : '.nomatch')]);
            }
        });
    }

    /**
     * @param  list<string>  $arguments
     */
    private function notify(array $arguments): void
    {
        $this->command->run('xcrun', ['simctl', 'spawn', $this->udid(), 'notifyutil', ...$arguments]);
    }

    public function push(array $payload): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pest-simulator-push-');

        if ($file === false) {
            throw new SimulatorException('Could not write the push notification.');
        }

        try {
            file_put_contents($file, json_encode($payload, JSON_THROW_ON_ERROR));
            $this->recovering(fn () => $this->command->run('xcrun', ['simctl', 'push', $this->udid(), $this->configuration->bundleId(), $file]));
        } finally {
            @unlink($file);
        }
    }

    /**
     * The prompt's text is read inside a read, while a step waits on it: simctl getenv took
     * 0.2–0.8 seconds and plutil 0.02 on iOS 26.5, so anything near this is stuck.
     */
    private const PROMPT_TEXT_TIMEOUT = 10.0;

    /**
     * Failed lookups before the English text is all there is for the rest of the run.
     */
    private const PROMPT_TEXT_ATTEMPTS = 3;

    /**
     * Read from the runtime the Simulator boots, once per Simulator: one simctl call and one
     * plutil call. A lookup that fails is tried again at the next alert, since one slow
     * simctl call says nothing about the next.
     */
    public function openPrompts(): array
    {
        $simulator = $this->udid();

        if (isset($this->openPrompts[$simulator])) {
            return $this->openPrompts[$simulator];
        }

        try {
            $root = trim($this->command->run('xcrun', ['simctl', 'getenv', $simulator, 'SIMULATOR_ROOT'], null, self::PROMPT_TEXT_TIMEOUT));
        } catch (SimulatorException) {
            $root = '';
        }

        if ($root === '') {
            $this->promptLookupFailures[$simulator] = ($this->promptLookupFailures[$simulator] ?? 0) + 1;

            if ($this->promptLookupFailures[$simulator] >= self::PROMPT_TEXT_ATTEMPTS) {
                $this->openPrompts[$simulator] = [];
            }

            return [];
        }

        return $this->openPrompts[$simulator] = SchemeApproval::read($this->command, $root, self::PROMPT_TEXT_TIMEOUT);
    }

    private function buildOnce(): void
    {
        $key = $this->device->key();

        if (isset(self::$built[$key])) {
            return;
        }

        $bundle = $this->configuration->appId();

        if ($bundle !== null && ! Arguments::wantsRebuild() && $this->debugInstalled($bundle)) {
            self::$built[$key] = true;

            return;
        }

        $this->forgetUnpackedApp();
        $this->command->run('php', [
            'artisan', 'native:run', 'ios', $this->udid(), '--build=debug', '--no-tty',
        ], $this->configuration->appDirectory());

        self::$built[$key] = true;
        $this->freshlyInstalled = true;
    }

    public function freshlyInstalled(): bool
    {
        $fresh = $this->freshlyInstalled;
        $this->freshlyInstalled = false;

        return $fresh;
    }

    /**
     * NativePHP's iOS app unpacks its Laravel bundle on launch only when the bundle's version
     * and build number differ from the ones it unpacked last, or the version is DEBUG. It
     * notes what it unpacked in Documents/app/installed.version. So a rebuild at the same
     * version installs new PHP that the app never unpacks, as on Android. Removing that note
     * before a build makes the launch native:run ends with unpack the new bundle. After the
     * build would be too late on CI's macOS runner: a first unpack there took over a minute,
     * and the first test's launch would make it again. The database and storage are in
     * Application Support, and stay. A new install has no data container, and nothing to do.
     */
    private function forgetUnpackedApp(): void
    {
        try {
            $container = rtrim(trim($this->command->run('xcrun', [
                'simctl', 'get_app_container', $this->udid(), $this->configuration->bundleId(), 'data',
            ])), '/');
        } catch (SimulatorException) {
            return;
        }

        $installed = $container.'/Documents/app/installed.version';

        if ($container !== '' && is_file($installed)) {
            @unlink($installed);
        }
    }

    /**
     * Whether the app is installed as a Simulator build. That is what NativePHP's
     * NativePHP-simulator scheme makes, and it always builds the Debug configuration:
     * `--build=release` only reaches a real device. A Simulator build carries no
     * get-task-allow to look for. Its code signature has no entitlements, and Xcode puts
     * only an application-identifier in its __TEXT,__entitlements section, so a check for
     * that key never passed, and every run compiled the app again.
     */
    private function debugInstalled(string $bundle): bool
    {
        try {
            $container = rtrim(trim($this->command->run('xcrun', [
                'simctl', 'get_app_container', $this->udid(), $bundle, 'app',
            ])), '/');
        } catch (SimulatorException) {
            return false;
        }

        if ($container === '' || ! str_ends_with($container, '.app')) {
            return false;
        }

        try {
            $platform = $this->command->run('plutil', ['-extract', 'DTPlatformName', 'raw', '-o', '-', $container.'/Info.plist']);
        } catch (SimulatorException) {
            return false;
        }

        return trim($platform) === 'iphonesimulator';
    }

    private function startCompanion(): void
    {
        // A suite naming two devices alternates them test by test, and the other driver
        // stops this one's companion to start its own. A Client kept from before that
        // talks to a port where nothing, or the other device's companion, now listens.
        if ($this->client !== null && self::$companionSimulator === $this->udid) {
            return;
        }

        $this->client = null;
        $simulator = $this->udid();
        $port = $this->companionPort($simulator);

        if (self::$companionSimulator === $simulator && $this->socket->reachable($port)) {
            $this->client = $this->connect($port);

            return;
        }

        if (self::$companionPid !== null) {
            $this->command->stop(self::$companionPid);
            self::$companionPid = null;
            self::$companionSimulator = null;
        }

        if (! Worker::parallel() && $this->socket->reachable($port) && $this->listenerMatches($port, $simulator)) {
            $this->client = $this->connect($port);
            self::$companionSimulator = $simulator;

            return;
        }

        $suffix = Worker::parallel() ? '-'.Worker::index() : '';
        $log = $this->configuration->appDirectory().'/companion'.$suffix.'.log';
        $pid = $this->command->start(Companion::binary(), ['--udid', $simulator, '--grpc-port', (string) $port, '--log-level', 'info'], $log);
        self::$companionPid = $pid;
        self::$companionSimulator = $simulator;
        $command = $this->command;
        Shutdown::defer(function () use ($command, $pid): void {
            $command->stop($pid);
        });

        // A cold companion on CI re-execs while it loads MobileDevice, so the
        // pid from start() is gone before the port opens. The port itself
        // took 104s. Wait that out instead of treating the old pid as a crash.
        $deadline = microtime(true) + 180;

        while (microtime(true) < $deadline) {
            if ($this->socket->reachable($port)) {
                $this->client = $this->connect($port);

                return;
            }

            usleep(200_000);
        }

        throw new SimulatorException("idb_companion did not open port {$port}. See {$log}.".$this->logTail($log));
    }

    private function companionPort(string $simulator): int
    {
        $preferred = Worker::grpcPort();

        if (Worker::parallel() || $this->listenerMatches($preferred, $simulator)) {
            return $preferred;
        }

        for ($port = $preferred + 1; $port < $preferred + 20; $port++) {
            if ($this->listenerMatches($port, $simulator)) {
                return $port;
            }
        }

        throw new SimulatorException('idb_companion is already listening for another simulator, and no free port was found.');
    }

    private function listenerMatches(int $port, string $simulator): bool
    {
        if (! $this->socket->reachable($port)) {
            return true;
        }

        $attached = $this->listenerUdid($port);

        return $attached === null || $attached === $simulator;
    }

    private function listenerUdid(int $port): ?string
    {
        try {
            $listing = $this->command->run('lsof', ['-nP', '-iTCP:'.$port, '-sTCP:LISTEN', '-t']);
        } catch (SimulatorException) {
            return null;
        }

        $pid = trim(strtok($listing, "\n") ?: '');

        if ($pid === '' || ! ctype_digit($pid)) {
            return null;
        }

        try {
            $args = $this->command->run('ps', ['-o', 'args=', '-p', $pid]);
        } catch (SimulatorException) {
            return null;
        }

        if (preg_match('/--udid\s+(\S+)/', $args, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * One call may take as long as a Screen step (the configured timeout), so a wedged
     * companion fails that step near its own deadline rather than 30 seconds on; but never
     * less than a healthy read can take on a heavily loaded host.
     */
    private function connect(int $port): Client
    {
        $timeout = max(self::CALL_TIMEOUT_FLOOR_SECONDS, min(Client::TIMEOUT_SECONDS, $this->configuration->timeout()));

        return new Client('http://127.0.0.1:'.$port, $timeout);
    }

    private function client(): Client
    {
        return $this->client ?? throw new SimulatorException('The iOS companion is not connected.');
    }

    private function udid(): string
    {
        return $this->udid ?? throw new SimulatorException('No iOS Simulator is selected.');
    }

    private function recordingLog(): string
    {
        return sys_get_temp_dir().'/pest-simulator-record-'.Worker::index().'.log';
    }

    private function logTail(string $log): string
    {
        if (! is_file($log)) {
            return '';
        }

        $lines = file($log, FILE_IGNORE_NEW_LINES);

        if (! is_array($lines) || $lines === []) {
            return '';
        }

        return "\n".implode("\n", array_slice($lines, -15));
    }
}
