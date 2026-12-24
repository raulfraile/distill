# Upgrade notes

## From 0.9 to the PHP 8 version

### Requirements

* PHP 8.2 or higher. HHVM is no longer supported.
* Symfony Filesystem and Process 6.4, 7.4 or 8.

### Code using Distill

Class names, method names and constants have not changed, so most code will keep working. However:

* Methods have native parameter and return types. Passing a value of the wrong type throws a `TypeError`.
* The native gzip extractor throws a `FileCorruptedException` for any corrupt or truncated file.
* Gzip files without a stored name are extracted using the archive name without its `.gz` extension.
* Paths in the name stored in gzip files are ignored: only the last component is used.

### Custom formats, methods and strategies

Classes that implement Distill's interfaces or extend its classes must declare the same types. For example,
in a class implementing `MethodInterface`:

```php
public function extract(string $file, string $path, FormatInterface $format): bool;
public function isSupported(): bool;
public static function getName(): string;
public static function getClass(): string;
public static function getUncompressionSpeedLevel(?FormatInterface $format = null): int;
public function isFormatSupported(FormatInterface $format): bool;
```

Other changes that can affect them:

* Overridden properties must declare the same type as the parent class.
* `FormatChainInterface::add()` must return the chain.
* `AbstractMethod::isHhvm()` has been removed.
* The unused `$extractor`, `$strategy`, `$formatGuesser` and `$files` properties of `Distill` have been removed.
