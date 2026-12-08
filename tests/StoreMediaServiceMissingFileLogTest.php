<?php

namespace TwigEngine\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Thelia\Model\ConfigQuery;
use TwigEngine\Service\StoreMediaService;

/**
 * A configured store image that is missing from the disk or empty still falls back on the bundled
 * default, but it is now reported once as a warning instead of being replaced silently.
 */
class StoreMediaServiceMissingFileLogTest extends TestCase
{
    private string $localDir;

    private string $imagesLibraryPath;

    private AbstractLogger $logger;

    /** @var list<array{level: string, message: string}> */
    private array $records = [];

    protected function setUp(): void
    {
        if (!\defined('DS')) {
            \define('DS', DIRECTORY_SEPARATOR);
        }

        if (!\defined('THELIA_ROOT')) {
            \define('THELIA_ROOT', DS);
        }

        // The images directory is a throwaway one outside the project, reached through the
        // images_library_path setting (relative to THELIA_ROOT), so the real store images are
        // never touched whatever THELIA_ROOT is.
        $this->localDir = sys_get_temp_dir().DS.'twigengine-media-'.bin2hex(random_bytes(4));
        mkdir($this->localDir.DS.'store', 0777, true);
        $this->imagesLibraryPath = str_repeat('..'.DS, substr_count(rtrim(THELIA_ROOT, DS), DS)).ltrim($this->localDir, DS);
        file_put_contents($this->storeDir().DS.'favicon.png', 'default');
        file_put_contents($this->storeDir().DS.'thelia.svg', 'default');
        file_put_contents($this->storeDir().DS.'custom.png', 'custom');
        file_put_contents($this->storeDir().DS.'empty.png', '');

        $this->records = [];
        $records = &$this->records;
        $this->logger = new class($records) extends AbstractLogger {
            public function __construct(private array &$records)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        foreach (['favicon.png', 'thelia.svg', 'custom.png', 'empty.png'] as $file) {
            unlink($this->storeDir().DS.$file);
        }
        rmdir($this->storeDir());
        rmdir($this->localDir);
    }

    public function testAMissingConfiguredFileIsReportedOnceWithoutTheServerPath(): void
    {
        $service = $this->service(['favicon_file' => 'gone.png']);

        $service->url('favicon');
        $service->url('favicon', ['width' => 16]);
        $service->url('favicon');

        $this->assertCount(1, $this->records);
        $this->assertSame('warning', $this->records[0]['level']);
        $this->assertStringContainsString('favicon', $this->records[0]['message']);
        $this->assertStringContainsString('gone.png', $this->records[0]['message']);
        $this->assertStringNotContainsString($this->localDir, $this->records[0]['message']);
    }

    public function testAnEmptyConfiguredFileIsReported(): void
    {
        $this->service(['logo_file' => 'empty.png'])->url('logo');

        $this->assertCount(1, $this->records);
        $this->assertStringContainsString('empty.png', $this->records[0]['message']);
    }

    public function testEachTypeIsReportedOnce(): void
    {
        $service = $this->service(['favicon_file' => 'gone.png', 'logo_file' => 'gone.svg']);

        $service->url('favicon');
        $service->url('logo');
        $service->url('favicon');

        $this->assertCount(2, $this->records);
    }

    public function testNothingIsLoggedWhenNothingIsConfigured(): void
    {
        $this->service(['favicon_file' => null])->url('favicon');
        $this->service(['favicon_file' => ''])->url('favicon');

        $this->assertSame([], $this->records);
    }

    public function testNothingIsLoggedWhenTheFileExists(): void
    {
        $this->service(['favicon_file' => 'custom.png'])->url('favicon');

        $this->assertSame([], $this->records);
    }

    /**
     * @param array<string, string|null> $config
     */
    private function service(array $config): StoreMediaService
    {
        ConfigQuery::initCache($config + ['images_library_path' => $this->imagesLibraryPath]);

        return new StoreMediaService(new EventDispatcher(), $this->logger);
    }

    private function storeDir(): string
    {
        return $this->localDir.DS.'store';
    }
}
