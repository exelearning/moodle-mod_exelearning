#!/usr/bin/env bash
# Takes the packages of research/fixtures/corpus from a release of elpx-test-corpus.
# It replaces the files that are there: to add one, create it empty with its path in the corpus
# (for example valid/minimal.elpx) and run this script. Do not edit those files by hand.
set -euo pipefail

VERSION=0.6.0
SHA256=4dc5608ef70cedb268d5a7c1c5cbe988f9ef5123466bfb44f62164ba39db2db9

cd "$(dirname "$0")/../research/fixtures/corpus"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

curl -fsSL --retry 3 -o "$tmp/corpus.zip" \
	"https://github.com/ateeducacion/elpx-test-corpus/releases/download/v$VERSION/elpx-test-corpus-v$VERSION.zip"
echo "$SHA256  $tmp/corpus.zip" | shasum -a 256 -c - >/dev/null
unzip -q "$tmp/corpus.zip" 'corpus/*' -d "$tmp"

find . -type f | while read -r file; do
	cp "$tmp/corpus/$file" "$file"
done
echo "research/fixtures/corpus is elpx-test-corpus v$VERSION"
