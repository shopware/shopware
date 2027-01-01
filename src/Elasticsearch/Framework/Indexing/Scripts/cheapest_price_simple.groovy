double getPrice(def doc, def params) {
    for (String key : params.fields) {
        if (!doc.containsKey(key)) {
            continue;
        }

        def values = doc[key];
        if (values.size() == 0) {
            continue;
        }

        double value = values.value;
        return Math.round(value * 100.0) / 100.0;
    }

    return 0.0;
}
return getPrice(doc, params);
