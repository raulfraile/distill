<p align="center">
  <img src="doc/images/logo.svg" width="128" height="128" alt="">
</p>

<h1 align="center">Distill</h1>

<div align="center">

[![Tests](https://github.com/raulfraile/distill/actions/workflows/tests.yml/badge.svg)](https://github.com/raulfraile/distill/actions/workflows/tests.yml)
[![Latest Stable Version](https://poser.pugx.org/raulfraile/distill/v/stable.png)](https://packagist.org/packages/raulfraile/distill)
[![Total Downloads](https://poser.pugx.org/raulfraile/distill/downloads.png)](https://packagist.org/packages/raulfraile/distill)

</div>

**Distill takes files out of archives**, in more than 40 formats, with the same few lines for all of them:

```php
use Distill\Distill;

$distill = new Distill();

$distill->extract('photos.rar', 'path/to/target');        // everything, or only some files
$distill->listEntries('backup.tar.zst');                  // names, sizes and dates
$distill->read('order.docx', 'word/document.xml');        // the contents of one file
```

Why Distill:

* **Many [formats](#formats)**: `zip`, `rar`, `7z`, `tar`, `tar.gz`, `tar.xz`, `tar.zst`, `iso`, `cab`, `deb`... It recognises them by
  their contents if the extension is wrong.
* **Made for [files from other people](#files-from-other-people)**: [limits](#limits) for the size and number of files, private temporary
  directories, and links that cannot write outside the target.
* **Uses what your system has**: PHP extensions, commands, or plain PHP for `zip`, `tar`, `gz`, `xz`, `tar.gz` and `tar.xz`. If one is missing, it tries the next.
* **No dependencies**: it does not conflict with the versions of your framework.
* **[Passwords](#passwords) and [checksums](#checksum)**.

Distill does not create or change archives. For that, you can use
[nelexa/zip](https://github.com/Ne-Lexa/php-zip), [ZipStream-PHP](https://github.com/maennchen/ZipStream-PHP) or
[php-archive](https://github.com/splitbrain/php-archive).

## Requirements

Distill requires PHP 8.2 or higher, and has no other dependencies. The formats that can be extracted depend on the PHP extensions
(`bz2`, `phar`, `rar`, `zip`, `zlib`) and command line tools available in the system.

`shar` files are shell scripts, and extracting them runs whatever they contain. They are not extracted unless you
call `$distill->enableMethod(\Distill\Method\Command\Unshar::getName())`: only do it with files that you trust.

### bsdtar

`bsdtar` is the `tar` command of macOS, Windows and the BSD systems, and can be installed on Linux. It extracts several
formats without anything else, but it is only used if there is no specific command, as it has some restrictions:

* It does not support passwords. Encrypted `rar` files may throw `FileCorruptedException`.
* It cannot use filters and limits at the same time, or limits with `listEntries()`.
* It only supports some of the `rar` files.

### Plain PHP

The methods in plain PHP need nothing else, but are slower, so they are only used if there is no other option. Except for
`tar`, they need a 64-bit version of PHP. They have some restrictions:

* `zip`: encrypted files are not supported, and neither are compression methods other than the usual one (deflate).
* `xz`: up to 64 MB of memory are needed for the files compressed with the highest level. Files that need more, because of
  special options, are not supported, and neither are the ones that use filters for programs, such as `--x86`.

### Windows

The only commands used on Windows are `7z`, from [7-Zip](https://www.7-zip.org/), `unrar`, from
[WinRAR](https://www.win-rar.com/), and the `tar` command that is part of Windows. The first two are found in their usual
directories inside `Program Files`, or in the `PATH`.
There are some differences with other systems:

* A single file may far exceed `maxSize` before the command is stopped, even reaching its full size, as there is no way
  to limit the size of the files that a command writes. It is deleted afterwards, and the target is not modified.
* `tar` is only used for the formats that PHP and `7z` cannot extract. Without `7z`, names with characters that are not in
  the language of the system throw `OperationNotSupportedException`, and only `7z`, `cab` and `rar` files can be listed or
  filtered.
* `modificationDate` is `null` for the entries listed by `7z` or `unrar`.
* Files that contain symbolic links may fail, as Windows restricts who can create them.
* Files whose names have characters that Windows does not allow, such as `?` or `*`, cannot be extracted or read.

## Installation

Install Distill through [Composer](https://getcomposer.org/):

```
$ composer require raulfraile/distill
```

If you are upgrading from a 0.9 version, read the [upgrade notes](UPGRADE.md).

## Example

```php
use Distill\Distill;

$distill = new Distill();
$distill->extract(__DIR__ . '/../tests/Resources/files/file_ok.zip', __DIR__ . '/extract');
```

## Files from other people

Extracting files that you do not trust is always a risk. To reduce it:

* Update Distill, and the commands and extensions that it uses.
* Set [limits](#limits), as a small file can fill the disk.
* Extract each file to a new and empty directory, outside the public directory of your web server.
* Disable the formats that you do not need with `disableFormat()`.
* Never enable `shar` files, and do not run PHP as root.

See the [security policy](https://github.com/raulfraile/distill/blob/main/SECURITY.md) to report a vulnerability.

## Limits

A small file can fill the disk when it is extracted. If the files come from someone else, set some limits:

```php
use Distill\Distill;
use Distill\ExtractOptions;
use Distill\Exception\IO\Input\LimitExceededException;

$distill = new Distill();

try {
    $distill->extract('path/to/file.zip', 'path/to/target', options: new ExtractOptions(
        maxSize: 100_000_000, // total size of the extracted files, in bytes
        maxFiles: 1000,       // files, directories and links
        maxRatio: 100         // total size, compared to the size of the compressed file
    ));
} catch (LimitExceededException $e) {
    // the target has not been modified
}
```

* All the limits are optional, and there are none by default.
* The limits are checked while the files are extracted, as the sizes that a file declares may be false. PHP extensions
  and plain PHP stop before exceeding them. Commands are checked every few milliseconds, so they may write some tens of
  megabytes more before they are stopped.
* Files compressed several times, such as `tar.xz`, may need a temporary file of up to twice `maxSize`, plus 1 MB.
* `OperationNotSupportedException` is thrown if there is no available method that supports limits. This is always the
  case for `shar` and `phar` files.

## Checksum

If you know the SHA-256 checksum of the file, Distill can check it before opening it:

```php
use Distill\Exception\IO\Input\ChecksumException;

try {
    $distill->extract('path/to/file.zip', 'path/to/target', options: new ExtractOptions(sha256: $checksum));
} catch (ChecksumException $e) {
    // the file is damaged or is not the expected one, and the target has not been modified
}
```

It works with all the formats, and also with `listEntries()`. Get the checksum from a source that you trust: if it comes
from the same place as the file, someone could have changed both.

## Extract some files

`include` and `exclude` accept names and patterns. `exclude` has priority over `include`:

```php
$distill->extract('path/to/file.zip', 'path/to/target', options: new ExtractOptions(
    include: ['docs', 'config/*.json'],
    exclude: ['**/*.md']
));
```

* `*` and `?` match any characters except `/`. `**` matches directories at any level.
* A pattern that matches a directory applies to everything inside.
* The limits only take into account the selected files.
* There must be a method that can list the format, so it is not possible with `phar` and `shar` files, and
  `ar` files need `bsdtar`.

## Read a single file

`read()` returns the contents of a file, and `readStream()` a stream, for files that may not fit in memory:

```php
$xml = $distill->read('order.docx', 'word/document.xml');

$stream = $distill->readStream('backup.tar.gz', 'database/dump.sql');
while (false !== $line = fgets($stream)) {
    // ...
}
fclose($stream);
```

* The name is the one that `listEntries()` returns. It is not a pattern, so `*` and `?` are normal characters.
* They accept the same [options](#limits) as `extract()`, except `maxFiles`, which is ignored. Only the requested file counts for
  `maxSize` and `maxRatio`.
* `EntryNotFoundException` is thrown if there is no such file, or if it is a directory or a link.
* The file is extracted to a private temporary directory, which is deleted before you get the contents. To read many files, it
  is faster to extract them with `include`, mainly if the format is `tar.gz` or similar: it has to be uncompressed each time.
* There must be a method that can list the format, so it is not possible with `phar` and `shar` files, and
  `ar` files need `bsdtar`.

## Passwords

`zip`, `7z` and `rar` files may be encrypted:

```php
use Distill\Exception\IO\Input\PasswordException;

try {
    $distill->extract('path/to/file.zip', 'path/to/target', options: new ExtractOptions(password: $password));
} catch (PasswordException $e) {
    $e->isMissing(); // true if there was no password, false if it was wrong
}
```

The password is never part of the commands that are executed, as other users of the system could see it. It is ignored
if the file is not encrypted. The `zip` extension or the `7z` command are needed for `zip` files, as `unzip` cannot
receive passwords safely and plain PHP does not support them.

## List the contents

```php
foreach ($distill->listEntries('path/to/file.zip') as $entry) {
    echo $entry->name, ' ', $entry->type, ' ', $entry->size, PHP_EOL;
}
```

Each `Entry` has `name`, `type` (`file`, `directory` or `link`), `size`, `compressedSize`, `modificationDate` and
`isEncrypted`. Sizes and dates are `null` when the format does not store them. The values are the ones that the file
declares, so they may be false: use the limits to protect your application.

Files such as `tar.xz` are uncompressed to a temporary directory to list them. `listEntries()` accepts the same options
to limit its size, filter the entries, or set the password or the checksum. `phar` and `shar` files cannot be listed, and
`ar` files need `bsdtar`.

## Formats

For each format, Distill looks for the fastest and safest option among the ones available:

- Options that detect damaged files and keep the links, permissions and dates go before faster ones that do not. The
  exception is the `zip` extension, which extracts links as normal files and does not restore the permissions. It is used
  if there is no `unzip` or `7z`, as it is much faster than plain PHP, and also with options such as the limits.
- Then, the fastest ones go first, based on measurements with small and big files. For example, `gz` and `bz2` files use
  the PHP extensions, as running a command takes longer.
- Plain PHP is usually the last option, as it is slower.

| Format | PHP extensions | Commands | Plain PHP |
|---|---|---|---|
| `zip`, `jar`, `epub`, `apk`, `war`, `ear`, `whl`, `xpi`, `docx`, `xlsx`, `pptx`, `odt`, `ods`, `odp` | `zip` | `unzip`, `7z` | Yes, [with restrictions](#plain-php) |
| `tar` | `phar` | `tar`, `bsdtar`, `7z` | Yes |
| `tar.gz` | `phar` | `tar`, `bsdtar` | Yes |
| `tar.bz2` | `phar` | `tar`, `bsdtar` | |
| `tar.xz` | | `tar`, `bsdtar` | Yes, [with restrictions](#plain-php) |
| `tar.zst`, `tar.lz`, `tar.lzma`, `tar.Z` | | `tar`, `bsdtar` | |
| `gz` | `zlib` | `gzip`, `7z` | Yes |
| `bz2` | `bz2` | `bzip2`, `7z` | |
| `xz` | | `xz`, `7z` | Yes, [with restrictions](#plain-php) |
| `lzma` | | `xz`, `7z` | |
| `zst` | | `zstd`, `7z` | |
| `lz` | | `lzip` | |
| `Z` | | `gzip`, `7z` | |
| `7z` | | `7z`, `bsdtar` | |
| `rar` | `rar` | `unrar`, `7z`, `bsdtar` | |
| `phar` | `phar` | | |
| `cab` | | `cabextract`, `gcab`, `7z`, `bsdtar` | |
| `ar`, `deb` | | `ar`, `7z` (only `deb`), `bsdtar` | |
| `cpio` | | `cpio`, `7z`, `bsdtar` | |
| `iso` | | `7z`, `bsdtar` | |
| `shar` | | `sh`, [disabled by default](#requirements) | |
| `arj`, `chm`, `dmg`, `exe`, `hfs`, `img`, `lzh`, `msi`, `rpm`, `wim`, `squashfs`, `snap`, `xar`, `pkg`, `vhd`, `vmdk`, `qcow2` | | `7z` | |

* Compressed `tar` files are extracted in two steps when there is no option for the whole format. For example, `tar.zst`
  files only need `zstd`.
* The format comes from the extension. If it is missing, unknown or contradicts the contents of the file, the format is
  detected from its first bytes. `shar` and `exe` files are never detected, and neither are formats without a clear
  signature, such as `lzma`, `dmg` or `img`.
* `7z` may also be installed as `7zz` or `7za`. It does not support every format in all its versions: Distill checks what
  the installed one can read.
* The files inside `exe` files are extracted if they are self-extracting archives or installers. For any other program,
  its internal sections are extracted.

## Command line tool

If you are looking for a command line tool to extract compressed files check out [distill-cli](https://github.com/raulfraile/distill-cli), which uses this library:

```
$ distill-cli extract archive.tar.gz path/
```

## Coming from Zippy

If you only use [Zippy](https://github.com/alchemy-fr/Zippy) to open archives, these are the equivalent calls:

| Zippy | Distill |
|---|---|
| `$zippy = Zippy::load()` | `$distill = new Distill()` |
| `$zippy->open($file)->extract($target)` | `$distill->extract($file, $target)` |
| `$zippy->open($file)->extractMembers('a.txt', $target)` | `$distill->extract($file, $target, options: new ExtractOptions(include: ['a.txt']))` |
| `foreach ($zippy->open($file) as $member)` | `foreach ($distill->listEntries($file) as $entry)` |
| `$member->getLocation()`, `getSize()`, `isDir()` | `$entry->name`, `$entry->size`, `'directory' === $entry->type` |

Distill creates the target directory if it does not exist. There is no equivalent for `create()`, `addMembers()` and
`removeMembers()`.

## Contributing

See [CONTRIBUTING](https://github.com/raulfraile/distill/blob/main/CONTRIBUTING.md) file.


## Running the Tests

Install the [Composer](https://getcomposer.org/) dependencies:

```
$ composer install
```

Then, run the test suite using [PHPUnit](https://phpunit.de/):

```
$ vendor/bin/phpunit
```

Tests for methods that are not available in the system are skipped.

## Credits

* Raul Fraile ([@raulfraile](https://twitter.com/raulfraile))
* [All contributors](https://github.com/raulfraile/distill/contributors)

## License

Distill is released under the MIT License. See the bundled [LICENSE](https://github.com/raulfraile/distill/blob/main/LICENSE) file for details.
