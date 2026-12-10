Shopware.Filter.register('slug', (value: string, separator = '-'): string => value.replace(/\s+/g, separator));
