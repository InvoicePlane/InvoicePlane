#!/usr/bin/env bash
# Runs a command with ONE file replaced by its exact, byte-for-byte content at a git ref, then restores it.
#
#   .claude/skills/exact-evidence/run-against-ref.sh --ref v1.7.2 --file resources/assets/core/js/scripts.js \
#       [--ref-file assets/core/js/scripts.js] -- node --test tests/js/email-template-preview.test.js
#
# Use it for every "this fails without the fix / on the released version" claim. It never edits, trims or
# re-types the old code: the whole file comes from `git show REF:PATH`. The first output line is the evidence
# header to paste into the PR: ref, path, sha256 of what was swapped in, and whether the file really differs.
set -euo pipefail

ref=''; file=''; ref_file=''
while [ $# -gt 0 ]; do
  case "$1" in
    --ref) ref="$2"; shift 2 ;;
    --file) file="$2"; shift 2 ;;
    --ref-file) ref_file="$2"; shift 2 ;;
    --) shift; break ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
done
[ -n "$ref" ] && [ -n "$file" ] && [ $# -gt 0 ] || { echo "usage: $0 --ref REF --file PATH [--ref-file PATH] -- COMMAND..." >&2; exit 2; }
ref_file="${ref_file:-$file}"

root=$(git rev-parse --show-toplevel); cd "$root"
git rev-parse --verify --quiet "$ref^{commit}" >/dev/null || { echo "ref not found: $ref (git fetch it first)" >&2; exit 2; }
git cat-file -e "$ref:$ref_file" 2>/dev/null || { echo "$ref has no file $ref_file" >&2; exit 2; }
[ -f "$file" ] || { echo "no such file here: $file" >&2; exit 2; }
git diff --quiet -- "$file" && git diff --cached --quiet -- "$file" || { echo "refusing: $file has uncommitted changes that restoring would lose" >&2; exit 2; }

backup=$(mktemp); cp "$file" "$backup"
trap 'cp "$backup" "$file"; rm -f "$backup"' EXIT

git show "$ref:$ref_file" > "$file"
swapped=$(sha256sum "$file" | cut -d' ' -f1)
[ "$swapped" = "$(git show "$ref:$ref_file" | sha256sum | cut -d' ' -f1)" ] || { echo "swapped file is not identical to $ref:$ref_file" >&2; exit 3; }
same=$([ "$swapped" = "$(sha256sum "$backup" | cut -d' ' -f1)" ] && echo 'NO: identical to the current file, nothing was swapped' || echo 'yes')
echo "AGAINST: $ref:$ref_file ($(git rev-parse --short "$ref^{commit}")) sha256=$swapped; differs from the current file: $same"

set +e
"$@"; status=$?
set -e
cp "$backup" "$file"
echo "EXIT: $status (file restored: $(git diff --quiet -- "$file" && echo yes || echo NO))"
exit $status
