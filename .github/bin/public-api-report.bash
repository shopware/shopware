#!/usr/bin/env bash
# Stores what .github/workflows/public-api-report.yml found and links it from the commit status "Public API".
#
#   public-api-report.bash building          # pointer "building", status pending
#   public-api-report.bash ready <report>    # stores the report, pointer "ready", status success with the counts
#   public-api-report.bash failed            # pointer "failed", status error linking the run
#
# Reads PAGE, BUCKET, PULL_REQUEST, BASE, HEAD and RUN_URL, and for R2 R2_ENDPOINT, AWS_ACCESS_KEY_ID and
# AWS_SECRET_ACCESS_KEY. The compare page reads the pointer at pulls/<pull request>.json and the report at
# reports/<base>..<head>.json.
set -euo pipefail

MAX_REPORT_BYTES=20000000

store() {
  aws s3api put-object --endpoint-url "$R2_ENDPOINT" --bucket "$BUCKET" --key "$1" \
    --body "$2" --content-type application/json >/dev/null
}

store_pointer() {
  local pointer="${RUNNER_TEMP:-/tmp}/public-api-pointer.json"

  jq -n --arg state "$1" --arg base "$BASE" --arg head "$HEAD" --arg runUrl "$RUN_URL" \
    '{state: $state, base: $base, head: $head, runUrl: $runUrl, updatedAt: (now | todate)}' >"$pointer"
  store "pulls/${PULL_REQUEST}.json" "$pointer"
}

set_status() {
  gh api "repos/${GITHUB_REPOSITORY}/statuses/${HEAD}" -f state="$1" -f context="Public API" \
    -f description="$2" -f target_url="$3" >/dev/null
}

counts_of() {
  jq -r '
    def count(group): [.findings[] | select(.group == group)] | length;
    def plural(n; word): "\(n) \(word)\(if n == 1 then "" else "s" end)";
    "\(plural(count("Break"); "unannounced break")), \(plural(count("Addition"); "addition"))"' "$1"
}

for commit in "$BASE" "$HEAD"; do
  if [[ ! "$commit" =~ ^[0-9a-f]{40}$ ]]; then
    echo "::error::Not a commit hash: ${commit}"
    exit 1
  fi
done

case "${1:-}" in
  building)
    store_pointer building
    set_status pending "Checking the public API" "${PAGE}/?pr=${PULL_REQUEST}"
    ;;
  ready)
    report="$2"
    if [ "$(stat -c %s "$report")" -gt "$MAX_REPORT_BYTES" ]; then
      echo "::error::The report is larger than ${MAX_REPORT_BYTES} bytes."
      exit 1
    fi
    link="${PAGE}/?pr=${PULL_REQUEST}&base=${BASE}&head=${HEAD}"
    counts=$(counts_of "$report")
    store "reports/${BASE}..${HEAD}.json" "$report"
    store_pointer ready
    set_status success "$counts" "$link"
    echo "${counts}: ${link}" >>"${GITHUB_STEP_SUMMARY:-/dev/null}"
    ;;
  failed)
    store_pointer failed || true
    set_status error "The check failed, see the run" "$RUN_URL"
    ;;
  *)
    echo "Usage: $0 building | ready <report> | failed" >&2
    exit 2
    ;;
esac
