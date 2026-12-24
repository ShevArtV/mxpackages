<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use MxPackages\Log\Logger;
use MxPackages\Modx\Installer;

/**
 * Установщик-протокол: версии из массива, установка только записывается.
 */
final class FakeInstaller extends Installer
{
    /** @var array<string, string> имя (нижний регистр) => установленная версия */
    public $versions;

    /** @var array<int, string> */
    public $installed = [];

    /** @var array<int, string> */
    public $uninstalled = [];

    /** @var callable|null function (string $signature, FakeInstaller $self): ?string — текст ошибки */
    public $failWhen;

    public function __construct(\modX $modx, array $versions = [])
    {
        parent::__construct($modx, new Logger($modx));
        $this->versions = $versions;
    }

    /** @var array<string, string> signature => сумма, переданная в installArchive */
    public $sums = [];

    /** @var array<string, int> signature => provider id, переданный в installArchive */
    public $providers = [];

    /** @var array<string, string> имя (нижний регистр) => записанная сумма установленного архива */
    public $installedSums = [];

    public function installedSha256(string $packageName): ?string
    {
        return $this->installedSums[strtolower($packageName)] ?? null;
    }

    public function installedVersion(string $packageName): ?string
    {
        return $this->versions[strtolower($packageName)] ?? null;
    }

    public function installArchive(string $signature, string $archivePath, int $providerId = 0, string $sha256 = ''): array
    {
        $this->sums[$signature] = $sha256;
        $this->providers[$signature] = $providerId;
        if ($this->failWhen !== null && ($error = ($this->failWhen)($signature, $this)) !== null) {
            return ['success' => false, 'message' => $error];
        }
        $this->installed[] = $signature;
        $this->versions[strtolower(\MxPackages\Support\Signature::identifier($signature))] = self::versionFromSignature($signature);

        return ['success' => true, 'message' => "{$signature} установлен"];
    }

    public function uninstall(array $packages): array
    {
        $this->uninstalled = array_merge($this->uninstalled, $packages);

        return array_fill_keys($packages, 'снят');
    }
}
