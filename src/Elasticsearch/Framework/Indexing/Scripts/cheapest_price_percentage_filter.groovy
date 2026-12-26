String getPercentageKey(def accessors, def doc) {
    for (accessor in accessors) {
        def key = accessor['key'];
        if (!doc.containsKey(key) || doc[key].empty) {
            continue;
        }

        return key;
    }

    return '';
}

boolean hasCheapestPrice(def accessors, def doc) {
    for (accessor in accessors) {
        def key = accessor['key'].replace('_percentage', '');
        if (doc.containsKey(key) && !doc[key].empty) {
            return true;
        }
    }

    return false;
}

def percentageKey = getPercentageKey(params['accessors'], doc);

// a product without a cheapest price, such as a parent with variants, has no ratio
if (percentageKey == '' && !hasCheapestPrice(params['accessors'], doc)) {
    if (params.containsKey('eq') && params['eq'] === null) {
        return true;
    }

    return false;
}

// without a list price nothing is taken off, so the ratio is 100
def ratio = percentageKey == '' ? 100.0 : 100 - (double) doc[percentageKey].value;

def match = true;
if (params.containsKey('eq')) {
    match = match && ratio == params['eq'];
}
if (params.containsKey('gte')) {
    match = match && ratio >= params['gte'];
}
if (params.containsKey('gt')) {
    match = match && ratio > params['gt'];
}
if (params.containsKey('lte')) {
    match = match && ratio <= params['lte'];
}
if (params.containsKey('lt')) {
    match = match && ratio < params['lt'];
}

return match;
