<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Framework\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Cache\TwigHmrCacheSubscriber;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigHmrCacheSubscriber::class)]
class TwigHmrCacheSubscriberTest extends TestCase
{
    private string $twigCacheDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->twigCacheDir = sys_get_temp_dir() . '/twig-hmr-' . bin2hex(random_bytes(4)) . '/twig';
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove(\dirname($this->twigCacheDir));
    }

    public function testResetRequestRemovesOnlyTheCompiledTemplates(): void
    {
        $this->filesystem->dumpFile($this->twigCacheDir . '/ab/template.php', '<?php');
        // the temporary file of a parallel render that is about to be renamed to its cache key
        $this->filesystem->dumpFile($this->twigCacheDir . '/cd/other.phpAbC123', '<?php');

        $request = new Request();
        $request->headers->set('sw-twig-hmr-reset', '1');
        $event = new RequestEvent(static::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new TwigHmrCacheSubscriber(true, $this->twigCacheDir, $this->filesystem))->resetTwigCache($event);

        static::assertFileDoesNotExist($this->twigCacheDir . '/ab/template.php');
        // a parallel render can still finish its write
        static::assertDirectoryExists($this->twigCacheDir . '/ab');
        static::assertFileExists($this->twigCacheDir . '/cd/other.phpAbC123');
    }
}
