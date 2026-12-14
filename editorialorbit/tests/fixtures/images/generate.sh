#!/usr/bin/env sh
# Rebuilds the binary image fixtures that GD can't make at test time (images.md §11, M3-T60):
# a CMYK JPEG, an AVIF and a HEIC. The other fixtures (GPS and rotated JPEGs, PNGs, an
# animated GIF, WebP, the 40 MB JPEG) are made on the fly by ImageFixtures.php.
# Run it in an Alpine image with ImageMagick 7, libheif, aom and x265, for example:
#   docker run --rm -u root -v "$PWD":/out --entrypoint sh <wp-env tests-cli image> /out/generate.sh
set -eu
apk add --no-cache imagemagick imagemagick-jpeg imagemagick-heic libheif-tools >/dev/null
cd /tmp
magick -size 96x64 gradient:'#d04020-#2060c0' -colorspace CMYK -quality 90 /out/jpeg-cmyk.jpg
magick -size 96x64 gradient:'#d04020-#2060c0' -quality 60 /out/avif.avif
magick -size 96x64 gradient:'#d04020-#2060c0' in.png
heif-enc -q 60 in.png -o /out/heic.heic
