double getRatio(def accessors, def doc) {
    for (accessor in accessors) {
        def priceKey = accessor['priceKey'];
        if (!doc.containsKey(priceKey) || doc[priceKey].empty) {
            continue;
        }

        def key = accessor['key'];

        return doc.containsKey(key) && !doc[key].empty ? 100 - (double) doc[key].value : 0;
    }

    return 0;
}

return getRatio(params['accessors'], doc);
