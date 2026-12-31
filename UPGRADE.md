# Upgrade notes

## From 1.1 to 1.2

* The chooser and the strategies, which selected one file among several with different formats, have been removed:
  `Distill::getChooser()`, `Container::createChooser()`, `Chooser`, `File`, `FileInterface`, the `Distill\Strategy` namespace,
  `StrategyRequiredException` and `FormatGuesserRequiredException`. They were made for the old Symfony installer. To know
  whether a format can be extracted, use `$distill->isFormatSupported()`.
* Formats no longer have a compression ratio level: `getCompressionRatioLevel()` and the `RATIO_LEVEL_*` constants have been
  removed. Custom formats that use the constants must remove that method.
* The `zlib` and `bz2` extensions throw a `FileCorruptedException` if a file is corrupt or truncated. Before, a part of it
  was extracted without any error.
* The `zip` extension throws a `FileCorruptedException` if a file is damaged, or if it has members outside the target
  directory, such as `../a.txt`. Before, those members were extracted inside. It also restores links and permissions.
* `maxFiles` counts the directories that are part of the names before extracting, so a file may be rejected earlier.
* The methods are tried in a different order, which depends on the format: `getUncompressionSpeedLevel()` receives it. To
  avoid a method, use `disableMethod()`.
* The commands are searched once for each process. A long process does not notice the ones that are installed later.
* The plain PHP method for `gz` files needs a 64-bit version of PHP.

## From 1.1.3 to 1.1.4

This version fixes several security problems. Some changes may affect existing code:

* Files are always extracted to a private directory inside the target, and moved when they are complete. If the
  extraction fails, nothing is left in the target. If the target has a link with the same name as an extracted file or
  directory, the link is replaced, instead of writing in the place it points to.
* Extracted files belong to the user that runs PHP, also when it is root. They lose the setuid and setgid permissions,
  and devices, pipes and sockets are not extracted.
* Filters consider that names such as `a//b`, `a/./b` and `a/c/../b` are the same file.
* `listEntries()` throws a `LimitExceededException` if there are more files than `maxFiles`.
* Classes that extend `Unrar` or `X7Zip` and override `captureCommand()` to change how files are listed must override
  `captureToFile()`.

## From 1.1.2 to 1.1.3

* The `Bsdtar` method is used instead of `GnuTar` and `Cpio` if the installed commands are `bsdtar` and `bsdcpio`, as in
  macOS. If you disable those methods there, disable the new one too.

## From 1.1.0 to 1.1.1

* On Windows, the `7z` and `unrar` commands are now used if 7-Zip and WinRAR are installed.
* Classes that extend `AbstractCommandMethod` and override `executeCommand()` or `captureCommand()` must accept
  `string|array $command`. `executeGuardedCommand()` is now `executeProcess()`, and `createNamesFile()` returns the path
  of a file that must be deleted.

## From 1.0 to 1.1

* Files with an unknown or wrong extension are now extracted if their format can be detected from the contents. Before,
  they failed with `FileUnknownFormatException` or `FileCorruptedException`. To accept only some formats, pass the
  format to `extract()` or disable the others with `disableFormat()`.
* Encrypted files throw `PasswordException`, instead of `FileCorruptedException`. With the `zip` extension, `extract()`
  returned `true` without extracting anything. It returns `false` now if any other file cannot be written.
* `extract()` and `extractWithoutRootDirectory()` have a new optional parameter, `$options`. Classes that extend `Distill`
  and override them must add it.
* The `Ace`, `Arc` and `Bin` formats have been removed. There was no way to extract them.

## From 0.9 to 1.0

### Requirements

* PHP 8.2 or higher. HHVM is no longer supported.
* Distill has no dependencies. If your code uses Pimple or the Symfony components, require them in your own project.

### Code using Distill

Class names, method names and constants have not changed, so most code will keep working. However:

* Methods have native parameter and return types. Passing a value of the wrong type throws a `TypeError`.
* The native gzip extractor throws a `FileCorruptedException` for any corrupt or truncated file.
* Gzip files without a stored name are extracted using the archive name without its `.gz` extension.
* Paths in the name stored in gzip files are ignored: only the last component is used.
* **Shar files are not extracted by default.** They are shell scripts, and extracting them runs whatever they
  contain. To extract files that you trust:

  ```php
  $distill->enableMethod(\Distill\Method\Command\Unshar::getName());
  ```
* The native tar extractor rejects files with members outside the target directory, truncated files, and sparse or
  multi-volume files, which it cannot extract.
* The native tar extractor restores the permissions, limited by the umask, and the modification dates.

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
* `AbstractMethod::getFilesystem()` returns `Distill\Extractor\Util\Filesystem`, instead of the Symfony class.
* `Distill\Extractor\Util\ProcessExecutor` has been removed.
* `Distill\ContainerProvider` has been replaced by `Distill\Container`, and Distill's `$container` property is an
  object of that class instead of a Pimple container.
* The unused `$extractor`, `$strategy`, `$formatGuesser` and `$files` properties of `Distill` have been removed.
