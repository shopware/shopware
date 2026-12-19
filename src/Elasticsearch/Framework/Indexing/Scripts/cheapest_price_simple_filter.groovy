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
