# shellcheck shell=bash
# Runs the awk and jq programs of scripts/ on their own, on the small inputs under tests/fixtures.
# Resolves the directories while setup() in scripts/run.sh loads this helper, before new_repo enters the repository.
# SC2154: BATS_TEST_DIRNAME and BATS_TEST_TMPDIR are set by bats.
# shellcheck disable=SC2154
PROGRAMS_DIR=$(cd "$BATS_TEST_DIRNAME" && pwd -P)
FIXTURES=$PROGRAMS_DIR/../tests/fixtures

# Prints its arguments joined by tabs, as one row.
row() {
    local IFS=$'\t'
    printf '%s\n' "$*"
}

# Compares the file $1 with the rows that follow, one argument per line; no rows means the file is empty.
file_is() {
    local file=$1
    shift
    if (($# == 0)); then
        [[ ! -s $file ]] || {
            printf 'expected %s to be empty, it holds:\n' "$file" >&2
            cat "$file" >&2
            return 1
        }
        return 0
    fi
    diff -u <(printf '%s\n' "$@") "$file" >&2
}

# classify.awk over tests/fixtures/classify; writes changes, items, targets and manifests to BATS_TEST_TMPDIR.
run_classify() {
    local in=$FIXTURES/classify
    awk -v classes_file="$in/path-classes.tsv" -v gates_file="$in/gates.tsv" \
        -v changes_out="$BATS_TEST_TMPDIR/changes" -v items_out="$BATS_TEST_TMPDIR/items" \
        -v targets_out="$BATS_TEST_TMPDIR/targets" -v manifests_out="$BATS_TEST_TMPDIR/manifests" \
        -f "$PROGRAMS_DIR/commits.awk" -f "$PROGRAMS_DIR/classify.awk" \
        "$in/path-classes.tsv" "$in/gates.tsv" "$in/name-status"
}

# patches.awk over tests/fixtures/patches; writes items and tokens to BATS_TEST_TMPDIR.
run_patches() {
    local in=$FIXTURES/patches
    awk -v targets_file="$in/targets" -v stop_file="$in/stop-tokens.txt" \
        -v items_out="$BATS_TEST_TMPDIR/items" -v tokens_out="$BATS_TEST_TMPDIR/tokens" \
        -f "$PROGRAMS_DIR/words.awk" -f "$PROGRAMS_DIR/patches.awk" \
        "$in/targets" "$in/stop-tokens.txt" "$in/stream"
}

# owned-lines.awk over tests/fixtures/owned-lines; writes candidates and symbol hits to BATS_TEST_TMPDIR.
run_owned_lines() {
    local in=$FIXTURES/owned-lines
    awk -v prefix=HEAD: -v tokens_file="$in/tokens" -v items_file="$in/items" -v commit_files_file="$in/commit-files" \
        -v candidates_out="$BATS_TEST_TMPDIR/candidates" -v symbol_hits_out="$BATS_TEST_TMPDIR/symbol-hits" \
        -f "$PROGRAMS_DIR/words.awk" -f "$PROGRAMS_DIR/owned-lines.awk" \
        "$in/tokens" "$in/items" "$in/commit-files" "$in/grep-lines"
}

# generated.awk over tests/fixtures/generated; writes items and owned outputs to BATS_TEST_TMPDIR.
run_generated() {
    local in=$FIXTURES/generated
    awk -v artifacts_file="$in/artifacts.tsv" -v owned_file="$in/owned" \
        -v items_out="$BATS_TEST_TMPDIR/items" -v outputs_out="$BATS_TEST_TMPDIR/outputs" \
        -f "$PROGRAMS_DIR/commits.awk" -f "$PROGRAMS_DIR/generated.awk" \
        "$in/artifacts.tsv" "$in/owned" "$in/changes"
}

# token-files.awk over tests/fixtures/token-files; prints the counts sorted by token.
run_token_files() {
    local in=$FIXTURES/token-files
    awk -v tokens_file="$in/tokens" -v prefix=T: -f "$PROGRAMS_DIR/words.awk" -f "$PROGRAMS_DIR/token-files.awk" \
        "$in/tokens" "$in/grep-lines" | sort
}

# dependencies.jq over tests/fixtures/dependencies/$1 and $2; writes the rows to BATS_TEST_TMPDIR/dependencies.
run_dependencies() {
    local in=$FIXTURES/dependencies
    jq -nr --rawfile old "$in/$1" --rawfile new "$in/$2" \
        --arg commit "$3" --arg path "$4" --arg commits "$5" \
        -f "$PROGRAMS_DIR/dependencies.jq" >"$BATS_TEST_TMPDIR/dependencies"
}

# assemble.jq over tests/fixtures/assemble with a pending scope; writes the JSON to BATS_TEST_TMPDIR/assembled.json.
run_assemble() {
    local in=$FIXTURES/assemble
    jq -n \
        --arg mode pending --arg head h --arg base b --arg merge '' --arg range_from f --arg range_to t \
        --arg commit_count 3 --arg trial_merge clean \
        --rawfile items "$in/items" --rawfile tokens "$in/tokens" --rawfile controls "$in/controls" \
        --rawfile candidates "$in/candidates" --rawfile generated "$in/generated" \
        --rawfile conflicts "$in/conflicts" --rawfile owned "$in/owned" --rawfile gates "$in/gates.tsv" \
        -f "$PROGRAMS_DIR/assemble.jq" >"$BATS_TEST_TMPDIR/assembled.json"
}
