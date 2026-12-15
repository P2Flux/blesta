#!/usr/bin/env bash
# Vendor the P2Flux PHP SDK into the gateway (Blesta extensions ship their libraries).
#
# The namespace is rewritten to P2FluxBlesta\Vendor\P2Flux, so another extension bundling its own copy
# of the SDK can never win silently. Files are read from the release TAG, never from a working tree.
#
# Usage: dev/vendor-sdk.sh ../p2flux_sdk_php v0.15.0
#        dev/vendor-sdk.sh ../p2flux_sdk_php --unreleased feat/tron   (development only)
#
# --unreleased copies an exact COMMIT that has no release tag yet, so a branch can be tested against an
# SDK branch. VENDORED.md then says UNRELEASED, and dev/package.sh refuses to build a release from it:
# re-vendor from the release tag before shipping.
set -euo pipefail

src="${1:-../p2flux_sdk_php}"
tag="${2:-}"
dest="$(cd "$(dirname "$0")/.." && pwd)/p2flux/vendor/p2flux"
unreleased=""

[ -d "$src/src" ] || { echo "not an SDK checkout: $src" >&2; exit 1; }
if [ "$tag" = "--unreleased" ]; then
  ref="${3:-}"
  [ -n "$ref" ] || { echo "give the ref to vendor after --unreleased" >&2; exit 1; }
  commit="$(git -C "$src" rev-parse --verify -q "$ref^{commit}")" || { echo "no commit $ref in $src" >&2; exit 1; }
  # Read from the commit itself, like a tag: the working tree is never copied.
  tag="$commit"
  unreleased="$ref"
else
  [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "give an exact release tag, e.g. v0.12.0 (got '$tag')" >&2; exit 1; }
  commit="$(git -C "$src" rev-parse --verify -q "refs/tags/$tag^{commit}")" || { echo "no tag $tag in $src" >&2; exit 1; }
fi

mkdir -p "$dest"
for file in P2FluxException.php ChargeResult.php CurlTransport.php P2FluxClient.php Keccak.php; do
  git -C "$src" show "$tag:src/$file" | sed 's/^namespace P2Flux;$/namespace P2FluxBlesta\\Vendor\\P2Flux;/' > "$dest/$file"
done
git -C "$src" show "$tag:LICENSE" > "$dest/LICENSE"
grep -q '^namespace P2FluxBlesta\\Vendor\\P2Flux;$' "$dest/P2FluxClient.php" || { echo "namespace rewrite failed" >&2; exit 1; }

if [ -n "$unreleased" ]; then
  source_line="Source: https://github.com/P2Flux/sdk-php UNRELEASED \`$unreleased\` (commit \`$commit\`), copied by
\`dev/vendor-sdk.sh --unreleased\` from the commit itself. NOT A RELEASE: re-vendor from the SDK release tag
before building a release (dev/package.sh refuses this copy)."
else
  source_line="Source: https://github.com/P2Flux/sdk-php at \`$tag\` (commit \`$commit\`), copied by \`dev/vendor-sdk.sh\`
from the tag itself."
fi

cat > "$dest/VENDORED.md" <<NOTE
# Vendored: p2flux/sdk-php

$source_line One mechanical edit: \`namespace P2Flux\` becomes \`namespace P2FluxBlesta\Vendor\P2Flux\`.
Do not edit these files. Fix the SDK upstream, tag it, and re-run the script.
NOTE
echo "vendored $tag ($commit) -> $dest"
