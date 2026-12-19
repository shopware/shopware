double getPrice(def doc, def params) {
    for (def accessor : params.accessors) {
        String key = accessor.key;
        if (!doc.containsKey(key)) {
            continue;
        }

        def values = doc[key];
        if (values.size() == 0) {
            continue;
        }

        double factor = accessor.factor;
        double decimals = params.decimals;
        double value = values.value;
        value = Math.round(value * factor * decimals) / decimals;
        if (!params.round) {
            return value;
        }

        double multiplier = params.multiplier;
        return Math.round(value * multiplier) / multiplier;
    }

    return 0.0;
}
double price = getPrice(doc, params);

def match = true;
if (params.containsKey('eq')) {
    match = params['eq'] != null && price == params['eq'];
}
if (params.containsKey('gte')) {
    match = match && price >= params['gte'];
}
if (params.containsKey('gt')) {
    match = match && price > params['gt'];
}
if (params.containsKey('lte')) {
    match = match && price <= params['lte'];
}
if (params.containsKey('lt')) {
    match = match && price < params['lt'];
}

return match;
