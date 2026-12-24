<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use MxPackages\Http\Downloader;
use MxPackages\Log\Logger;
use MxPackages\Modx\ProviderClient;
use MxPackages\Registry\LockFile;
use MxPackages\Registry\Workspace;

/**
 * Временный сайт для теста: core/packages/, зеркало, реестр.
 */
final class Sandbox
{
    /** @var string */
    public $root;

    /** @var \modX */
    public $modx;

    /** @var FakeMirror */
    public $mirror;

    /** @var FakeInstaller */
    public $installer;

    /** @var LockFile */
    public $lock;

    public function __construct(array $versions = [])
    {
        $this->root = sys_get_temp_dir() . '/mxp-' . bin2hex(random_bytes(4));
        foreach (['core/packages', 'mirror', 'src'] as $dir) {
            mkdir($this->root . '/' . $dir, 0777, true);
        }
        $this->modx = new \modX(['core_path' => $this->root . '/core/']);
        $this->mirror = new FakeMirror($this->root . '/mirror');
        $this->installer = new FakeInstaller($this->modx, $versions);
        $this->lock = new LockFile($this->root . '/packages.lock.php');
    }

    public function workspace(?ProviderClient $providers = null): Workspace
    {
        return new Workspace(
            $this->modx,
            $this->lock,
            $this->installer,
            $this->mirror,
            $providers ?: new ProviderClient($this->modx, new Logger($this->modx), new Downloader(30, true))
        );
    }

    /**
     * Архив с содержимым-меткой в каталоге $where (mirror | core/packages | src).
     *
     * @return array{version: string, signature: string, origin: string, archive: string, sha256: string, size: int}
     */
    public function archive(string $signature, string $where = 'mirror', string $content = ''): array
    {
        $content = $content !== '' ? $content : 'архив ' . $signature;
        $archive = $signature . '.transport.zip';
        file_put_contents($this->root . '/' . $where . '/' . $archive, $content);

        return [
            'version' => FakeInstaller::versionFromSignature($signature),
            'signature' => $signature,
            'origin' => 'file',
            'archive' => $archive,
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
        ];
    }

    public function cleanup(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }
}
