#!/bin/bash

# Files compressed with zstd, lzip, lzma and compress. Requires zstd, lzip, xz-utils, ncompress and tar

DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
FILES_DIR="$( cd "$DIR/../files" && pwd )"
TREE_KEY="/1.txt|1.txt file\n/2.txt|2.txt file\n/3.txt|3.txt file\n/level2/4.txt|4.txt file\n/level2/level3/5.txt|5.txt file"

cd "$FILES_DIR/uncompressed"

tar -cf /tmp/distill.tar *

for FORMAT in "zst:zstd -q -c" "lz:lzip -c" "lzma:xz --format=lzma -c" "z:compress -f -c"; do
    EXTENSION="${FORMAT%%:*}"
    COMMAND="${FORMAT#*:}"

    # compressed file
    $COMMAND 1.txt > "$FILES_DIR/file_ok.$EXTENSION"
    printf "/file_ok|1.txt file" > "$FILES_DIR/file_ok.$EXTENSION.key"

    # compressed tar
    $COMMAND /tmp/distill.tar > "$FILES_DIR/file_ok.tar.$EXTENSION"
    printf "$TREE_KEY" > "$FILES_DIR/file_ok.tar.$EXTENSION.key"
done

rm /tmp/distill.tar
