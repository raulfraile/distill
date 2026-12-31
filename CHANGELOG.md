# Changelog

See the [upgrade notes](UPGRADE.md) for the changes that may affect your code.

## 1.2.0 (2026-12-31)

This version can extract more formats with plain PHP, and chooses the fastest and safest method for each one. Updating is
recommended if you use `maxFiles` with files from other people.

- Added `read()` and `readStream()`, to read a single file without extracting the others
- `zip` files, and the formats based on them, can be extracted with plain PHP if there is no extension or command
- `xz` and `tar.xz` files can also be extracted with plain PHP
- The plain PHP method for `gz` files is between 10 and 80 times faster, and no longer keeps the whole file in memory
- The plain PHP method for `gz` files also checks the stored size
- `maxFiles` also counts, before extracting anything, the directories that are only part of the names of other files
- Files with hundreds of nested directories no longer make the deletion of the temporary files fail
- `gz` and `bz2` files are extracted with the PHP extensions if possible, which is faster with small files
- `tar`, `xz`, `lzma`, `zst` and `Z` files use their own commands before `7z`, which is slower
- The `zlib` and `bz2` extensions reject corrupt and truncated files, instead of extracting a part of them
- The `bz2` extension extracts all the streams of a file, instead of only the first one
- The `zlib` and `bz2` extensions accept files with empty contents
- The `zip` extension keeps the links and permissions, and rejects files with members outside the target directory
- If a method fails, the files that it left are removed before trying the next one
- `tar` files keep their links and dates when there are no commands, as the `phar` extension is now the last option
- Only the commands that a format needs are searched, and only once, so creating a `Distill` object is much faster
- Removed the chooser and the strategies, see the [upgrade notes](UPGRADE.md)

## 1.1.4 (2026-12-30)

This version fixes several security problems. Updating is recommended, mainly if you extract files from other people.

- Files are extracted to a private directory, and moved to the target when they are complete
- Links that already exist in the target are replaced, instead of writing in the place they point to
- Extracted files lose the setuid and setgid permissions, and devices, pipes and sockets are not extracted
- Filters recognise different names of the same file, such as `a//b` and `a/./b`
- `listEntries()` stops if there are more files than `maxFiles`
- Temporary directories have unpredictable names, and other users cannot access them
- Names with characters that are not valid in the language of the system are passed correctly to the commands

## Older versions

See the [releases](https://github.com/raulfraile/distill/releases) on GitHub.
