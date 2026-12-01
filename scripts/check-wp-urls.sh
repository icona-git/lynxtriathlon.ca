#!/bin/bash
# Walks every address in the WordPress URL inventory, plus the other old WordPress addresses step 7 redirects,
# against a running copy of the site (checklist step 7: every old address keeps working):
#   1. every inventory row answers 200 directly (pages, posts) or with one 301 to a page that answers 200
#      (category and tag archives, to /blog/category/... and /blog/tag/...);
#   2. /home/, /feed/, /blog/page/2/ and the old page addresses in app/seed/redirects.yml: one 301 to a 200;
#   3. every month that has an inventory post: /YYYY/MM/ answers a 301 to /blog/archive/YYYY/MM/, and that archive
#      (all its pages) lists exactly that month's inventory posts, as WordPress's monthly archive did;
#   4. optional: every old file address in a list of paths under wp-content/uploads/ answers either a 301 to an
#      /assets/ file that answers 200, or 404 (a file that is not published, or not imported). Make the list from
#      the backup (README, "Old WordPress addresses").
#
# Usage:  bash scripts/check-wp-urls.sh [inventory.csv] [base-url] [uploads-list.txt]
#   inventory.csv     default: ../lynx-url-inventory-2026-11-30.csv (beside the repo)
#   base-url          default: http://lynxtriathlon.ddev.site
#   uploads-list.txt  optional: one path under wp-content/uploads/ per line (2019/07/swim-300x225.jpg)
# Exit 0 = PASS, 1 = FAIL, 2 = could not run. Read-only: it only sends GET requests.
set -uo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd) || exit 2
CSV=${1:-"$ROOT/../lynx-url-inventory-2026-11-30.csv"}
BASE=${2:-http://lynxtriathlon.ddev.site}
BASE=${BASE%/}
UPLOADS=${3:-}
[ -r "$CSV" ] || { echo "[STOP] cannot read $CSV"; exit 2; }
[ -z "$UPLOADS" ] || [ -r "$UPLOADS" ] || { echo "[STOP] cannot read $UPLOADS"; exit 2; }
command -v curl >/dev/null || { echo "[STOP] curl not found"; exit 2; }
command -v perl >/dev/null || { echo "[STOP] perl not found"; exit 2; }
WORK=$(mktemp -d) || exit 2
trap 'rm -rf "$WORK"' EXIT
curl -s -o /dev/null --max-time 10 "$BASE/" || { echo "[STOP] $BASE does not answer (ddev start?)"; exit 2; }
FAIL=0
fail() { FAIL=$((FAIL + 1)); echo "FAIL: $*"; }

# Path part of an absolute or root-relative URL.
to_path() { sed -E 's#^https?://[^/]+##'; }
# Percent-encodes every byte a path may not carry as it is (non-ASCII names, spaces), keeping / and safe characters.
encode_path() { perl -pe 's/([^A-Za-z0-9\/._~-])/sprintf("%%%02X", ord($1))/ge'; }
# "code redirect-path" for one request, no redirects followed.
probe() { curl -s --max-redirs 0 -o "$WORK/body" -w '%{http_code} %{redirect_url}' "$BASE$1" | to_path_status; }
to_path_status() { awk '{ code = $1; url = $2; sub(/^https?:\/\/[^\/]+/, "", url); print code, url }'; }
# Checks one address that must answer 301 to a path matching $2 (an extended regex), which must answer 200.
expect_redirect() {
  local from=$1 want=$2 got code to
  got=$(probe "$from"); code=${got%% *}; to=${got#* }
  if [ "$code" != 301 ]; then fail "$from answered $code, expected a 301"; return; fi
  if ! printf '%s' "$to" | grep -Eq "^($want)\$"; then fail "$from redirects to $to, expected $want"; return; fi
  code=$(curl -s --max-redirs 0 -o /dev/null -w '%{http_code}' "$BASE$to")
  [ "$code" = 200 ] || fail "$from redirects to $to, which answered $code"
}

# 1. The inventory.
N=0
tail -n +2 "$CSV" | cut -d, -f1,2 > "$WORK/rows"
while IFS=, read -r type p; do
  [ -n "$p" ] || continue
  N=$((N + 1))
  case "$type" in
    page|post)
      got=$(probe "$p"); [ "${got%% *}" = 200 ] || fail "$type $p answered $got" ;;
    category) expect_redirect "$p" '/blog/category/[^/]+/' ;;
    post_tag) expect_redirect "$p" '/blog/tag/[^/]+/' ;;
    *) fail "unknown row type '$type' for $p" ;;
  esac
done < "$WORK/rows"
echo "[1] $N inventory addresses"

# 2. Other single addresses.
expect_redirect /home/ '/'
expect_redirect /feed/ '/blog/rss/'
expect_redirect /blog/page/2/ '/blog/\?start=10'
SEED="$ROOT/app/seed/redirects.yml"
M=0
if [ -r "$SEED" ]; then
  paste -d' ' <(grep -E '^ *- from:' "$SEED" | sed -E 's/^ *- from: *//') <(grep -E '^ *to:' "$SEED" | sed -E 's/^ *to: *//') > "$WORK/seed"
  while read -r from to; do
    M=$((M + 1))
    expect_redirect "$from" "$to"
  done < "$WORK/seed"
fi
echo "[2] /home/, /feed/, /blog/page/2/ and $M old page addresses"

# 3. Monthly archives against the inventory's posts.
grep '^post,' "$CSV" | cut -d, -f2 | sort -u > "$WORK/posts"
cut -d/ -f2,3 "$WORK/posts" | sort -u > "$WORK/months"
MONTHS=0
while IFS= read -r ym; do
  MONTHS=$((MONTHS + 1))
  got=$(probe "/$ym/"); code=${got%% *}; to=${got#* }
  if [ "$code" != 301 ] || [ "$to" != "/blog/archive/$ym/" ]; then fail "/$ym/ answered '$got', expected a 301 to /blog/archive/$ym/"; continue; fi
  : > "$WORK/listed"
  start=0
  while [ "$start" -lt 1000 ]; do
    url="$BASE/blog/archive/$ym/"; [ "$start" -eq 0 ] || url="$url?start=$start"
    code=$(curl -s --max-redirs 0 -o "$WORK/body" -w '%{http_code}' "$url")
    [ "$code" = 200 ] || { fail "$url answered $code"; break; }
    # Only the list itself: the footer's Recent Posts are on every page.
    sed -n '/<div id="content"/,/<footer id="colophon"/p' "$WORK/body" | grep -oE 'href="[^"]*"' | sed -E 's/^href="//; s/"$//' \
      | to_path | grep -E '^/[0-9]{4}/[0-9]{2}/[0-9]{2}/[^/]+/$' | sort -u > "$WORK/page"
    [ -s "$WORK/page" ] || break
    cat "$WORK/page" >> "$WORK/listed"
    start=$((start + 10))
  done
  sort -u "$WORK/listed" -o "$WORK/listed"
  grep "^/$ym/" "$WORK/posts" > "$WORK/want"
  if ! cmp -s "$WORK/want" "$WORK/listed"; then
    fail "/blog/archive/$ym/ lists $(awk 'END { print NR }' "$WORK/listed") posts, the inventory has $(awk 'END { print NR }' "$WORK/want") for that month:"
    diff "$WORK/want" "$WORK/listed" | grep '^[<>]' | head -4 | sed 's/^/      /'
  fi
done < "$WORK/months"
echo "[3] $MONTHS monthly archives match the inventory's posts"

# 4. Old file addresses.
if [ -n "$UPLOADS" ]; then
  R=0; NF=0; U=0
  while IFS= read -r rel; do
    [ -n "$rel" ] || continue
    U=$((U + 1))
    enc=$(printf '%s' "$rel" | encode_path)
    got=$(probe "/wp-content/uploads/$enc"); code=${got%% *}; to=${got#* }
    case "$code" in
      404) NF=$((NF + 1)) ;;
      301)
        case "$to" in
          /assets/*)
            c2=$(curl -s --max-redirs 0 -o /dev/null -w '%{http_code}' "$BASE$to")
            if [ "$c2" = 200 ]; then R=$((R + 1)); else fail "/wp-content/uploads/$rel redirects to $to, which answered $c2"; fi ;;
          *) fail "/wp-content/uploads/$rel redirects to $to, not to a file under /assets/" ;;
        esac ;;
      *) fail "/wp-content/uploads/$rel answered $code" ;;
    esac
  done < "$UPLOADS"
  echo "[4] $U old file addresses: $R redirect to a file that answers 200, $NF answer 404 (not published, or not imported)"
fi

echo "----"
if [ "$FAIL" -gt 0 ]; then
  echo "RESULT: FAIL - $FAIL problems"
  exit 1
fi
echo "RESULT: PASS - $N inventory addresses answer 200 or redirect once to a page that answers 200; $MONTHS monthly archives match WordPress's"
exit 0
