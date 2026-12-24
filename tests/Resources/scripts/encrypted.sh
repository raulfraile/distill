#!/bin/bash

# Encrypted files. Requires 7zip and rar

DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
FILES_DIR="$( cd "$DIR/../files" && pwd )"
PASSWORD="it's a \"password\""

rm -f "$FILES_DIR"/file_encrypted*

cd "$FILES_DIR/uncompressed"

7z a -bd "-p$PASSWORD" "$FILES_DIR/file_encrypted.7z" .
7z a -bd "-p$PASSWORD" -mhe=on "$FILES_DIR/file_encrypted_names.7z" .
7z a -bd "-p$PASSWORD" -tzip -mem=AES256 "$FILES_DIR/file_encrypted_aes.zip" .
7z a -bd "-p$PASSWORD" -tzip -mem=ZipCrypto "$FILES_DIR/file_encrypted.zip" .
rar a -r -idq "-p$PASSWORD" "$FILES_DIR/file_encrypted.rar" .
rar a -r -idq "-hp$PASSWORD" "$FILES_DIR/file_encrypted_names.rar" .
