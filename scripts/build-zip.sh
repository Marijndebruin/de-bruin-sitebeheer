#!/usr/bin/env bash
# Bouwt dist/my-mcp-abilities-<versie>.zip met de map my-mcp-abilities/ erin,
# klaar om te uploaden via Plugins > Nieuwe plugin > Plugin uploaden.
set -euo pipefail
cd "$(dirname "$0")/.."
root=$(pwd)
versie=$(grep -m1 -E '^\s*\*\s*Version:' my-mcp-abilities.php | awk '{print $NF}')
uit="$root/dist/my-mcp-abilities-$versie.zip"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/my-mcp-abilities" "$root/dist"
cp -r my-mcp-abilities.php includes "$tmp/my-mcp-abilities/"
rm -f "$uit"
cd "$tmp"
if command -v zip >/dev/null 2>&1; then
  zip -qr "$uit" my-mcp-abilities
elif [ -x /c/Windows/System32/tar.exe ]; then
  # Windows: de ingebouwde bsdtar kan zip schrijven, de GNU tar van Git Bash niet.
  /c/Windows/System32/tar.exe -a -cf "$(cygpath -w "$uit")" my-mcp-abilities
else
  # macOS: /usr/bin/tar is bsdtar.
  /usr/bin/tar -a -cf "$uit" my-mcp-abilities
fi
echo "$uit"
