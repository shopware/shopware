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
