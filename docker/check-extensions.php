<?php

// Fails when PHP lacks an extension that composer.json or a locked package requires. Composer
// accepts a polyfill for a missing extension (symfony/polyfill-mbstring), this check does not.
// CI pipes it into the built image; it reads composer.json and composer.lock of the working directory:
//
//   docker run --rm -i --entrypoint php <image> < docker/check-extensions.php

declare(strict_types=1);

$read = static fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);

$required = [];
foreach ([$read('composer.json'), ...$read('composer.lock')['packages']] as $package) {
    foreach (array_keys($package['require'] ?? []) as $name) {
        if (str_starts_with($name, 'ext-')) {
            $required[substr($name, 4)][] = $package['name'];
        }
    }
}
ksort($required);

$missing = array_filter($required, static fn (string $extension) => !extension_loaded($extension), \ARRAY_FILTER_USE_KEY);
foreach ($missing as $extension => $packages) {
    echo "Missing PHP extension $extension, required by ", implode(', ', $packages), "\n";
}
echo 'PHP ', \PHP_VERSION, ', required: ', implode(', ', array_keys($required)), "\n";

exit([] === $missing && [] !== $required ? 0 : 1);
