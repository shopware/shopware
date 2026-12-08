# Compares the requirement sections of the manifests $old and $new (passed with --rawfile) and prints one
# tab-separated item row per package whose constraint differs; a missing side reads "(none)".
def requirements: (if . == "" then {} else fromjson end) as $doc
    | [("require", "require-dev", "dependencies", "devDependencies", "peerDependencies") as $section
        | ($doc[$section] // {}) | to_entries[] | {key: ($section + ":" + .key), value: {name: .key, constraint: (.value | tostring)}}]
    | from_entries;
($old | requirements) as $o | ($new | requirements) as $n
| (($o + $n) | keys[]) as $key
| ($o[$key].constraint // "(none)") as $before | ($n[$key].constraint // "(none)") as $after
| select($before != $after)
| ["dependency:\($commit[:12]):\($path):\($key)", "dependency", $commit, $path,
   "\(($o[$key] // $n[$key]).name) \($before) -> \($after)", "0", $commits] | @tsv
