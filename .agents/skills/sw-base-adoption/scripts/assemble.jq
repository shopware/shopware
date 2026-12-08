# Assembles base-adoption-input.json from the tab-separated work files ($items, $tokens, $controls, $candidates,
# $generated, $conflicts, $owned, $gates, passed with --rawfile) and the scope (passed with --arg).
def rows: split("\n") | map(select(length > 0) | split("\t"));
def nullable: if . == "" then null else . end;
# An object with one entry per distinct key: the rows sharing that key, passed through value.
def group_into(key; value): group_by(key) | map({key: (.[0] | key), value: value}) | from_entries;

($controls | rows | map({key: (.[0] + "\t" + .[1]), value: {
    base_before_hits: (.[2] | tonumber),
    base_after_hits: (.[3] | tonumber),
    owned_hits: (.[4] | tonumber),
    owned_symbol_hits: (.[5] | tonumber)
}}) | from_entries) as $control
| ($tokens | rows
    | map({id: .[0], token: .[1], sites: (.[2] | tonumber)} + $control[.[0] + "\t" + .[1]])
    | group_into(.id; sort_by(-.sites, .token) | map(del(.id)))) as $token
| ($candidates | rows
    | map({id: .[0], token: .[1], path: .[2], line: (.[3] | tonumber), text: (.[4] // "")})
    | group_into(.id; sort_by(.token, .path, .line) | map(del(.id)))) as $candidate
| ($generated | rows | group_into(.[0]; map(.[1]) | sort)) as $generated_owned
| ($items | rows
    | map({id: .[0], class: .[1], commit: .[2], commits: (.[6] | split(",")), path: .[3], detail: .[4], rank: (.[5] | tonumber)})
    | map(. + {before_tokens: ($token[.id] // []), candidates: ($candidate[.id] // []), generated_owned: ($generated_owned[.id] // [])})
    | sort_by(.class, -.rank, .id)) as $item_list
| ($item_list | map(select(.class == "gate") | .detail) | unique) as $gate_ids
| {
    schema: 1,
    scope: {
        mode: $mode,
        head: $head,
        base: $base,
        merge: ($merge | nullable),
        range_from: ($range_from | nullable),
        range_to: ($range_to | nullable),
        commit_count: ($commit_count | tonumber),
        owned_count: ($owned | rows | length),
        trial_merge: $trial_merge
    },
    conflicts: ($conflicts | rows | map(.[0])),
    owned_files: ($owned | rows | map(.[0])),
    items: $item_list,
    gate_plan: ($gates | rows | .[1:]
        | map(select(.[1] as $id | $gate_ids | any(. == $id)))
        | group_by(.[1]) | map(.[0] | {gate_id: .[1], command: .[2], extensions: (.[3] | split(","))}))
}
