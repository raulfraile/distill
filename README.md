# Distill: Smart compressed files extractor for PHP

[![Tests](https://github.com/raulfraile/distill/actions/workflows/tests.yml/badge.svg)](https://github.com/raulfraile/distill/actions/workflows/tests.yml)
[![Latest Stable Version](https://poser.pugx.org/raulfraile/distill/v/stable.png)](https://packagist.org/packages/raulfraile/distill)
[![Total Downloads](https://poser.pugx.org/raulfraile/distill/downloads.png)](https://packagist.org/packages/raulfraile/distill)
[![Latest Unstable Version](https://poser.pugx.org/raulfraile/distill/v/unstable.png)](https://packagist.org/packages/raulfraile/distill)

Distill extracts files from compressed archives.

Features:

* Extract files from more than 40 [formats](#formats): `zip`, `rar`, `7z`, `tar`, `tar.gz`, `tar.xz`, `tar.zst`, `iso`...
* Different decompression methods under the hood: PHP extensions, command line binaries, third-party libraries and even fallback methods in plain PHP.
* Strategy to choose the right file in case there are more than one available format. Strategies can be
based on minimizing bandwidth or optimizing decompression speed.

## Requirements

Distill requires PHP 8.2 or higher, and has no other dependencies. The formats that can be extracted depend on the PHP extensions
(`bz2`, `phar`, `rar`, `zip`, `zlib`) and command line tools available in the system.

`shar` files are shell scripts, and extracting them runs whatever they contain. They are not extracted unless you
call `$distill->enableMethod(\Distill\Method\Command\Unshar::getName())`: only do it with files that you trust.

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

## Formats

Distill uses the first available option for each format, starting with the fastest.

| Format | PHP extensions | Commands | Plain PHP |
|---|---|---|---|
| `zip`, `jar`, `epub`, `apk`, `war`, `ear`, `whl`, `xpi`, `docx`, `xlsx`, `pptx`, `odt`, `ods`, `odp` | `zip` | `unzip`, `7z` | |
| `tar` | `phar` | `tar`, `7z` | Yes |
| `tar.gz`, `tar.bz2` | `phar` | `tar` | |
| `tar.xz`, `tar.zst`, `tar.lz`, `tar.lzma`, `tar.Z` | | `tar` | |
| `gz` | `zlib` | `gzip`, `7z` | Yes |
| `bz2` | `bz2` | `bzip2`, `7z` | |
| `xz`, `lzma` | | `xz`, `7z` | |
| `zst` | | `zstd`, `7z` | |
| `lz` | | `lzip` | |
| `Z` | | `gzip`, `7z` | |
| `7z` | | `7z` | |
| `rar` | `rar` | `unrar`, `7z` | |
| `phar` | `phar` | | |
| `cab` | | `cabextract`, `gcab`, `7z` | |
| `ar`, `deb` | | `ar`, `7z` (only `deb`) | |
| `cpio` | | `cpio`, `7z` | |
| `shar` | | `sh`, [disabled by default](#requirements) | |
| `arj`, `chm`, `dmg`, `exe`, `hfs`, `img`, `iso`, `lzh`, `msi`, `rpm`, `wim`, `squashfs`, `snap`, `xar`, `pkg`, `vhd`, `vmdk`, `qcow2` | | `7z` | |

* Compressed `tar` files are extracted in two steps when there is no option for the whole format. For example, `tar.zst`
  files only need `zstd`.
* The format comes from the extension. If it is missing, unknown or contradicts the contents of the file, the format is
  detected from its first bytes. `shar` and `exe` files are never detected, and neither are formats without a clear
  signature, such as `lzma`, `dmg` or `img`.
* `7z` does not support every format in all its versions: Distill checks what the installed one can read.
* The files inside `exe` files are extracted if they are self-extracting archives or installers. For any other program,
  its internal sections are extracted.

## Strategies

Distill allows to choose one format in case there are many available. For example, it can be
useful for installers that want to reduce the bandwidth usage trying to choose compression formats
with higher compression ratio and available in the client machine.

The library provides three strategies (more can be added):

* Minimum size (default): Choose files with higher compression ratio.
* Uncompression speed: Choose files which are faster to uncompress.
* Random: Gets a random file which can be uncompressed by the system.

```php
use Distill\Distill;

$distill = new Distill();

$preferredFile = $distill
    ->getChooser()
    ->setStrategy(new \Distill\Strategy\MinimumSize())
    ->addFile('http://get.symfony.com/Symfony_Standard_Vendors_2.5.3.zip')
    ->addFile('http://get.symfony.com/Symfony_Standard_Vendors_2.5.3.tgz')
    ->getPreferredFile();

echo $preferredFile; // http://get.symfony.com/Symfony_Standard_Vendors_2.5.3.tgz
```

```php
use Distill\Distill;

$distill = new Distill();

$preferredFile = $distill
    ->getChooser()
    ->setStrategy(new \Distill\Strategy\UncompressionSpeed())
    ->addFile('test.phar')
    ->addFile('test.zip')
    ->getPreferredFile();

echo $preferredFile; // test.zip
``` 

## Command line tool

If you are looking for a command line tool to extract compressed files check out [distill-cli](https://github.com/raulfraile/distill-cli), which uses this library:

```
$ distill-cli extract archive.tar.gz path/
```

## Contributing

See [CONTRIBUTING](https://github.com/raulfraile/distill/blob/master/CONTRIBUTING.md) file.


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

Distill is released under the MIT License. See the bundled [LICENSE](https://github.com/raulfraile/distill/blob/master/LICENSE) file for details.
