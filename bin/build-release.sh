#!/usr/bin/env bash
# Builds dist/pricerules-for-woocommerce-<version>.zip from a commit (default HEAD).
#
# The zip has one top-level folder, pricerules-for-woocommerce/, holding runtime files only: files
# marked export-ignore in .gitattributes (tests, docs, assets/ except assets/js/, README.md, dev
# config, this script) are left out, and vendor/ is never committed. No images ship. Only committed files are packaged: uncommitted changes are not.
#
# Usage: bin/build-release.sh [commit]
# Tags nothing and publishes nothing.
set -euo pipefail

ref="${1:-HEAD}"
slug="pricerules-for-woocommerce"

root="$(git rev-parse --show-toplevel)"
cd "$root"

fail() {
	echo "build-release: $*" >&2
	exit 1
}

git rev-parse --verify --quiet "$ref^{commit}" >/dev/null || fail "unknown commit: $ref"

# The three places the version is written must agree.
header_version="$(git show "$ref:$slug.php" | sed -n 's/^ \* Version:[[:space:]]*//p' | tr -d '\r[:space:]')"
const_version="$(git show "$ref:$slug.php" | sed -n "s/^define( 'PRICERULES_WC_VERSION', '\([^']*\)' );.*/\1/p" | tr -d '\r')"
stable_tag="$(git show "$ref:readme.txt" | sed -n 's/^Stable tag:[[:space:]]*//p' | tr -d '\r[:space:]')"

[ -n "$header_version" ] || fail "no Version in the $slug.php header"
[ "$header_version" = "$const_version" ] || fail "header Version $header_version, PRICERULES_WC_VERSION $const_version"
[ "$header_version" = "$stable_tag" ] || fail "header Version $header_version, readme.txt Stable tag $stable_tag"
version="$header_version"

if [ "$ref" = "HEAD" ] && [ -n "$(git status --porcelain --untracked-files=no)" ]; then
	echo "build-release: warning: uncommitted changes are not included" >&2
fi

# Check what would ship before writing anything.
listing="$(git archive --format=tar --prefix="$slug/" "$ref" | tar -t)"

while IFS= read -r path; do
	case "$path" in
		"$slug"/*) ;;
		*) fail "outside the $slug/ folder: $path" ;;
	esac
	case "${path#"$slug"/}" in
		# The admin script: the only thing under assets/ that ships.
		assets/ | assets/js/ | assets/js/*.js) ;;
		tests/* | docs/* | assets/* | vendor/* | bin/* | .github/* | node_modules/* | \
			composer.json | composer.lock | phpunit.xml.dist | phpcs.xml.dist | \
			.gitignore | .gitattributes | README.md | *.zip | .env* | \
			*.gif | *.png | *.jpg | *.jpeg | *.webp | *.svg)
			fail "not a runtime file: $path" ;;
	esac
done <<<"$listing"

for required in "$slug.php" uninstall.php readme.txt LICENSE src/Plugin.php assets/js/admin.js; do
	grep -qxF "$slug/$required" <<<"$listing" || fail "missing: $required"
done

mkdir -p dist
out="dist/$slug-$version.zip"
rm -f "$out"
git archive --format=zip --prefix="$slug/" -o "$out" "$ref"

echo "Built $out from $(git rev-parse --short "$ref") ($(grep -vc '/$' <<<"$listing") files):"
grep -v '/$' <<<"$listing" | sed 's/^/  /'
