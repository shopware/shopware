import { getRepeatedSlotCollectionTitle, translateContentSystemText } from './content-system-translation.util';

describe('translateContentSystemText', () => {
    const messages: Record<string, string> = { 'plugin.label': 'Bild' };
    const exists = (key: string) => key in messages;
    const translate = (key: string) => messages[key];

    it('uses the explicit translation and preserves the fallback when it is missing', () => {
        expect(translateContentSystemText('plugin.label', 'Image', exists, translate)).toBe('Bild');
        expect(translateContentSystemText('plugin.missing', 'Image', exists, translate)).toBe('Image');
        expect(translateContentSystemText(undefined, 'Image', exists, translate)).toBe('Image');
    });

    it('uses the current locale each time it resolves the label', () => {
        expect(translateContentSystemText('plugin.label', 'Image', exists, translate)).toBe('Bild');
        messages['plugin.label'] = 'Image';
        expect(translateContentSystemText('plugin.label', 'Image', exists, translate)).toBe('Image');
    });
});

describe('getRepeatedSlotCollectionTitle', () => {
    const exists = (key: string) => key === 'listing.title';
    const translate = () => 'Produktliste';
    const repeated = { repeat: { over: 'listing', as: 'product' } };

    it('returns null for a slot rendered once', () => {
        expect(getRepeatedSlotCollectionTitle({ properties: {} }, { repeat: null }, exists, translate)).toBeNull();
        expect(getRepeatedSlotCollectionTitle(undefined, undefined, exists, translate)).toBeNull();
    });

    it('names the collection by its translated title, its declared title or its key', () => {
        const translated = { properties: { listing: { title: 'Listing', titleSnippet: 'listing.title' } } };
        const declared = { properties: { listing: { title: 'Listing' } } };

        expect(getRepeatedSlotCollectionTitle(translated as never, repeated, exists, translate)).toBe('Produktliste');
        expect(getRepeatedSlotCollectionTitle(declared as never, repeated, exists, translate)).toBe('Listing');
        expect(getRepeatedSlotCollectionTitle(undefined, repeated, exists, translate)).toBe('listing');
    });
});
