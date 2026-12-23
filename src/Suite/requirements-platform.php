<?php

declare(strict_types=1);

/*
 * The running PHP as Composer's platform packages see it, for requirements-probe.php (and its tests):
 * `version` gives a version Composer's parser reads, stripping what a distribution appends
 * (8.2.7-1+deb12u1 is 8.2.7) as Composer's PlatformRepository does; `extension` gives the loaded
 * extension an ext-<name> stands for (zend-opcache is Zend OPcache), or null.
 */

return [
    'version' => static function (string $version): string {
        try {
            (new Composer\Semver\VersionParser())->normalize($version);

            return $version;
        } catch (UnexpectedValueException) {
            return (string) preg_replace('#^([^~+-]+).*$#', '$1', $version);
        }
    },
    'extension' => static function (string $name): ?string {
        foreach (get_loaded_extensions() as $loaded) {
            if (strtolower(str_replace(' ', '-', $loaded)) === strtolower($name)) {
                return $loaded;
            }
        }

        return null;
    },
];
