#!/bin/bash

# Filesystem and disk images. Requires squashfs-tools, qemu-utils, dosfstools and mtools

DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
FILES_DIR="$( cd "$DIR/../files" && pwd )"
TREE_KEY="/1.txt|1.txt file\n/2.txt|2.txt file\n/3.txt|3.txt file\n/level2/4.txt|4.txt file\n/level2/level3/5.txt|5.txt file"

rm -f "$FILES_DIR"/file_ok.{squashfs,img,vhd,vmdk,qcow2}

mksquashfs "$FILES_DIR/uncompressed" "$FILES_DIR/file_ok.squashfs" -all-root -no-xattrs -nopad -quiet
printf "$TREE_KEY" > "$FILES_DIR/file_ok.squashfs.key"

# FAT image
truncate -s 256K "$FILES_DIR/file_ok.img"
mkfs.fat -F 12 "$FILES_DIR/file_ok.img"
mcopy -s -i "$FILES_DIR/file_ok.img" "$FILES_DIR"/uncompressed/* ::
printf "$TREE_KEY" > "$FILES_DIR/file_ok.img.key"

for FORMAT in vpc:vhd vmdk:vmdk qcow2:qcow2; do
    qemu-img convert -f raw -O "${FORMAT%%:*}" "$FILES_DIR/file_ok.img" "$FILES_DIR/file_ok.${FORMAT#*:}"
    printf "$TREE_KEY" > "$FILES_DIR/file_ok.${FORMAT#*:}.key"
done
