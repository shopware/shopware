double getRatio(def accessors, def doc) {
    for (accessor in accessors) {
        def key = accessor['key'];
        if (!doc.containsKey(key) || doc[key].empty) {
            continue;
        }

        return 100 - (double) doc[key].value;
    }

    for (accessor in accessors) {
        def key = accessor['key'].replace('_percentage', '');
        if (doc.containsKey(key) && !doc[key].empty) {
            // without a list price nothing is taken off, so the ratio is 100
            return 100;
        }
    }

    // a product without a cheapest price has no ratio and sorts lowest, as NULL does in SQL
    return 0;
}

return getRatio(params['accessors'], doc);
