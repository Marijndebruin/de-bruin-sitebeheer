#!/usr/bin/env bash
# Bouwt dist/de-bruin-sitebeheer.zip met de map de-bruin-sitebeheer/ erin,
# klaar om te uploaden via Plugins > Nieuwe plugin > Plugin uploaden.
set -euo pipefail
cd "$(dirname "$0")/.."
root=$(pwd)
slug=de-bruin-sitebeheer
uit="$root/dist/$slug.zip"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/$slug" "$root/dist"
cp -r "$slug.php" includes "$tmp/$slug/"
rm -f "$uit"
cd "$tmp"
if command -v zip >/dev/null 2>&1; then
  zip -qr "$uit" "$slug"
elif [ -x /c/Windows/System32/tar.exe ]; then
  # Windows: de ingebouwde bsdtar kan zip schrijven, de GNU tar van Git Bash niet.
  /c/Windows/System32/tar.exe -a -cf "$(cygpath -w "$uit")" "$slug"
else
  # macOS: /usr/bin/tar is bsdtar.
  /usr/bin/tar -a -cf "$uit" "$slug"
fi
echo "$uit"
