/**
 * @sw-package discovery
 */

import fileValidationService from 'src/app/service/file-validation.service';
import {
    getFileIconFormat,
    getFileNameOfUrl,
    getMimeTypeByFileName,
    isPlayableMediaFormat,
    shouldShowUnsupportedFormatWarning,
} from './media-format.service';

describe('app/service/media-format.service.js', () => {
    it.each([
        { mimeType: 'video/mp4', expected: true },
        { mimeType: 'video/ogg', expected: true },
        { mimeType: 'video/webm', expected: true },
        { mimeType: 'audio/mp3', expected: true },
        { mimeType: 'audio/mpeg', expected: true },
        { mimeType: 'audio/ogg', expected: true },
        { mimeType: 'audio/wav', expected: true },
        { mimeType: 'video/quicktime', expected: false },
        { mimeType: 'video/x-msvideo', expected: false },
        { mimeType: 'audio/aac', expected: false },
        { mimeType: 'image/jpeg', expected: false },
        { mimeType: 'application/pdf', expected: false },
    ])(
        'isPlayableMediaFormat should return correct value (mimeType: $mimeType, expected: $expected)',
        ({ mimeType, expected }) => {
            expect(isPlayableMediaFormat(mimeType)).toBe(expected);
        },
    );

    it.each([
        { mimeType: 'video/quicktime', expected: true },
        { mimeType: 'video/x-msvideo', expected: true },
        { mimeType: 'audio/aac', expected: true },
        { mimeType: 'video/mp4', expected: false },
        { mimeType: 'audio/mp3', expected: false },
        { mimeType: 'image/jpeg', expected: false },
        { mimeType: 'application/pdf', expected: false },
    ])(
        'shouldShowUnsupportedFormatWarning should return correct value (mimeType: $mimeType, expected: $expected)',
        ({ mimeType, expected }) => {
            expect(shouldShowUnsupportedFormatWarning(mimeType)).toBe(expected);
        },
    );

    describe('getMimeTypeByFileName', () => {
        const validation = fileValidationService();

        /** @characterization */
        it.each([
            ['manual.pdf', 'application/pdf'],
            ['song.mp3', 'audio/mp3'],
            ['clip.mov', 'video/quicktime'],
            ['archive.unknown-extension', ''],
        ])('resolves %s to the mime type %s, a playable one first', (fileName, expected) => {
            expect(getMimeTypeByFileName(fileName, validation)).toBe(expected);
        });

        /** @characterization */
        it('returns an empty string without the file validation service', () => {
            expect(getMimeTypeByFileName('manual.pdf', undefined)).toBe('');
        });
    });

    describe('getFileIconFormat', () => {
        const validation = fileValidationService();

        /** @characterization */
        it.each([
            ['application/pdf', 'pdf'],
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'],
            ['video/quicktime', 'mov'],
        ])('takes the format of %s from the mime type', (mimeType, expected) => {
            expect(getFileIconFormat(mimeType, validation)).toBe(expected);
        });

        /** @characterization */
        it.each([
            'application/octet-stream',
            'text/plain',
            'application/zip',
            'application/x-zip',
            'application/x-zip-compressed',
            'application/x-unknown',
            '',
            null,
            undefined,
        ])('leaves the format open for the generic or unknown mime type %s', (mimeType) => {
            expect(getFileIconFormat(mimeType, validation)).toBeUndefined();
        });

        /** @characterization */
        it('leaves the format open without the file validation service', () => {
            expect(getFileIconFormat('application/pdf', undefined)).toBeUndefined();
        });
    });

    describe('getFileNameOfUrl', () => {
        /** @characterization */
        it.each([
            ['https://example.com/files/manual.pdf', 'manual.pdf'],
            ['https://example.com/files/manual.pdf?download=1#page=2', 'manual.pdf'],
            ['https://example.com/download', 'download'],
        ])('reads the file name of %s as %s', (href, expected) => {
            expect(getFileNameOfUrl(new URL(href))).toBe(expected);
        });

        /** @characterization */
        it('returns an empty string for a value that is no URL', () => {
            expect(getFileNameOfUrl({ href: 'not a url' })).toBe('');
        });
    });
});
