#!/bin/bash
# Walks every blog post address in the WordPress URL inventory against a running copy of the site and
# checks the dated-address rules (ICONA ruling, 2026-11-30):
#   1. each /YYYY/MM/DD/slug/ answers 200 directly (no redirect hop) and its canonical tag is that path;
#   2. the blog index (all its pages) links every post at that path;
#   3. the sitemap lists every post at that path;
#   4. a wrong date, a wrong slug, and the blog's own /blog/slug/ form do not serve a post.
#
# Usage:  bash scripts/check-blog-urls.sh [inventory.csv] [base-url]
#   inventory.csv  default: ../lynx-url-inventory-2026-11-30.csv (beside the repo); rows typed "post" are used
#   base-url       default: http://lynxtriathlon.ddev.site
# Exit 0 = PASS, 1 = FAIL, 2 = could not run. Read-only: it only sends GET requests.
set -uo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd) || exit 2
CSV=${1:-"$ROOT/../lynx-url-inventory-2026-11-30.csv"}
BASE=${2:-http://lynxtriathlon.ddev.site}
BASE=${BASE%/}
[ -r "$CSV" ] || { echo "[STOP] cannot read $CSV"; exit 2; }
command -v curl >/dev/null || { echo "[STOP] curl not found"; exit 2; }
WORK=$(mktemp -d) || exit 2
trap 'rm -rf "$WORK"' EXIT

grep '^post,' "$CSV" | cut -d, -f2 > "$WORK/expected"
TOTAL=$(awk 'END { print NR }' "$WORK/expected")
[ "$TOTAL" -gt 0 ] || { echo "[STOP] no post rows in $CSV"; exit 2; }
curl -s -o /dev/null --max-time 10 "$BASE/" || { echo "[STOP] $BASE does not answer (ddev start?)"; exit 2; }
echo "Checking $TOTAL post addresses on $BASE"
FAIL=0
fail() { FAIL=$((FAIL + 1)); echo "FAIL: $*"; }

# Path part of an absolute or root-relative URL.
to_path() { sed -E 's#^https?://[^/]+##'; }
# Every dated post path linked from a page body.
dated_hrefs() { grep -oE 'href="[^"]*"' "$1" | sed -E 's/^href="//; s/"$//' | to_path | grep -E '^/[0-9]{4}/[0-9]{2}/[0-9]{2}/[^/]+/$'; }

# 1. Each address: 200, no redirect, canonical = the address.
N=0
while IFS= read -r p; do
  N=$((N + 1))
  code=$(curl -s --max-redirs 0 -o "$WORK/body" -w '%{http_code}' "$BASE$p")
  if [ "$code" != 200 ]; then fail "$p answered $code"; continue; fi
  canon=$(grep -oE '<link rel="canonical" href="[^"]*"' "$WORK/body" | head -1 | sed -E 's/.*href="//; s/"$//' | to_path)
  [ "$canon" = "$p" ] || fail "$p canonical is '$canon'"
done < "$WORK/expected"
echo "[1] $N addresses requested"

# 2. Blog index, every page.
: > "$WORK/index"
start=0
while [ "$start" -lt 5000 ]; do
  if [ "$start" -eq 0 ]; then url="$BASE/blog/"; else url="$BASE/blog/?start=$start"; fi
  code=$(curl -s --max-redirs 0 -o "$WORK/body" -w '%{http_code}' "$url")
  [ "$code" = 200 ] || { fail "blog index $url answered $code"; break; }
  # Only the list itself: the footer's "Recent Posts" links are on every page, including one past the end.
  sed -n '/<div id="content"/,/<footer id="colophon"/p' "$WORK/body" > "$WORK/main"
  [ -s "$WORK/main" ] || { fail "blog index $url has no #content block (template changed?)"; break; }
  dated_hrefs "$WORK/main" | sort -u > "$WORK/page"
  [ -s "$WORK/page" ] || break
  cat "$WORK/page" >> "$WORK/index"
  start=$((start + 10))
done
sort -u "$WORK/index" -o "$WORK/index"
missing=$(grep -vxF -f "$WORK/index" "$WORK/expected" | awk 'END { print NR }')
extra=$(grep -vxF -f "$WORK/expected" "$WORK/index" | awk 'END { print NR }')
[ "$missing" -eq 0 ] || { fail "blog index is missing $missing posts, e.g.:"; grep -vxF -f "$WORK/index" "$WORK/expected" | head -3 | sed 's/^/      /'; }
[ "$extra" -eq 0 ] || { fail "blog index links $extra dated paths not in the inventory, e.g.:"; grep -vxF -f "$WORK/expected" "$WORK/index" | head -3 | sed 's/^/      /'; }
echo "[2] blog index: $(awk 'END { print NR }' "$WORK/index") dated links over $((start / 10)) pages"

# 3. Sitemap: the index, then each child sitemap.
: > "$WORK/sitemap"
code=$(curl -s --max-redirs 0 -o "$WORK/smindex" -w '%{http_code}' "$BASE/sitemap.xml")
if [ "$code" != 200 ]; then
  fail "/sitemap.xml answered $code"
else
  grep -oE '<loc>[^<]+</loc>' "$WORK/smindex" | sed -E 's#</?loc>##g' > "$WORK/children"
  while IFS= read -r child; do
    code=$(curl -s --max-redirs 0 -o "$WORK/body" -w '%{http_code}' "$child")
    [ "$code" = 200 ] || { fail "child sitemap $child answered $code"; continue; }
    grep -oE '<loc>[^<]+</loc>' "$WORK/body" | sed -E 's#</?loc>##g' | to_path \
      | grep -E '^/[0-9]{4}/[0-9]{2}/[0-9]{2}/[^/]+/$' >> "$WORK/sitemap"
  done < "$WORK/children"
fi
sort -u "$WORK/sitemap" -o "$WORK/sitemap"
missing=$(grep -vxF -f "$WORK/sitemap" "$WORK/expected" | awk 'END { print NR }')
[ "$missing" -eq 0 ] || fail "sitemap is missing $missing posts"
echo "[3] sitemap: $(awk 'END { print NR }' "$WORK/sitemap") dated locations"

# 4. What must not serve a post.
first=$(head -1 "$WORK/expected")
slug=$(printf '%s' "$first" | cut -d/ -f5)
for probe in "/1999/01/01/$slug/" "$(printf '%s' "$first" | cut -d/ -f1-4)/no-such-post-$$/"; do
  code=$(curl -s --max-redirs 0 -o /dev/null -w '%{http_code}' "$BASE$probe")
  [ "$code" = 404 ] || fail "$probe answered $code, expected 404"
done
code=$(curl -s --max-redirs 0 -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/blog/$slug/")
case "$code" in
  "301 $BASE$first") ;;
  *) fail "/blog/$slug/ answered '$code', expected a 301 to $first" ;;
esac
code=$(curl -s --max-redirs 0 -o /dev/null -w '%{http_code}' "$BASE/admin/")
[ "$code" != 404 ] || fail "/admin/ answered 404"
echo "[4] negative probes done"

echo "----"
if [ "$FAIL" -gt 0 ]; then
  echo "RESULT: FAIL - $FAIL problems over $TOTAL post addresses"
  exit 1
fi
echo "RESULT: PASS - $TOTAL post addresses answer 200 with no redirect and a matching canonical; blog index and sitemap list them all"
exit 0
