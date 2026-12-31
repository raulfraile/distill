# Changelog

See the [upgrade notes](UPGRADE.md) for the changes that may affect your code.

## 1.2.0 (unreleased)

- Added `read()` and `readStream()`, to read a single file without extracting the others
- `zip` files, and the formats based on them, can be extracted with plain PHP if there is no extension or command
- `xz` and `tar.xz` files can also be extracted with plain PHP
- The plain PHP method for `gz` files is between 10 and 80 times faster, and no longer keeps the whole file in memory
- `maxFiles` also counts, before extracting anything, the directories that are only part of the names of other files
- Files with hundreds of nested directories no longer make the deletion of the temporary files fail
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
