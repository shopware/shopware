# shellcheck shell=bash
# Runs inside the throwaway repository that setup() in scripts/run.sh creates and teardown() deletes.
# Resolves tests/expected while setup() loads this helper, before new_repo enters the repository.
# SC2154: BATS_TEST_DIRNAME is set by bats.
# shellcheck disable=SC2154
SCRIPTS_DIR=$(cd "$BATS_TEST_DIRNAME" && pwd -P)
EXPECTED_DIR=$SCRIPTS_DIR/../tests/expected

# Compares the JSON that run_json wrote with tests/expected/$1 byte for byte.
# UPDATE_EXPECTED=1 writes the file instead; a missing expected file otherwise fails the test.
compare_expected() {
    local expected=$EXPECTED_DIR/$1
    if [[ ${UPDATE_EXPECTED:-} == 1 ]]; then
        mkdir -p "$EXPECTED_DIR"
        cp "$JSON" "$expected"
        return 0
    fi
    [[ -f $expected ]] || {
        printf 'missing expected output: %s\n' "$expected" >&2
        return 1
    }
    if ! cmp -s "$expected" "$JSON"; then
        diff -u "$expected" "$JSON" >&2 || true
        return 1
    fi
}
