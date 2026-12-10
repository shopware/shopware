/**
 * @sw-package discovery
 */

import { flushPromises, mount } from '@vue/test-utils';
import { setupCmsEnvironment } from 'src/module/sw-cms/test-utils';

const mediaDataMock = {
    id: '1',
    url: 'http://shopware.com/video1.mp4',
};

const coverMediaMock = {
    id: 'cover-1',
    url: 'http://shopware.com/video1-cover.jpg',
};

async function createWrapper() {
    return mount(
        await wrapTestComponent('sw-cms-el-video', {
            sync: true,
        }),
        {
            global: {
                provide: {
                    cmsService: Shopware.Service('cmsService'),
                    repositoryFactory: {
                        create: () => ({
                            get: (id) => Promise.resolve(id === coverMediaMock.id ? coverMediaMock : mediaDataMock),
                        }),
                    },
                },
            },
            props: {
                element: {
                    type: 'video',
                    config: {},
                    data: {},
                },
                defaultConfig: {
                    media: {
                        source: 'static',
                        value: null,
                        required: true,
                        entity: {
                            name: 'media',
                        },
                    },
                    displayMode: {
                        source: 'static',
                        value: 'standard',
                    },
                    minHeight: {
                        source: 'static',
                        value: '340px',
                    },
                    verticalAlign: {
                        source: 'static',
                        value: null,
                    },
                    horizontalAlign: {
                        source: 'static',
                        value: null,
                    },
                    autoPlay: {
                        source: 'static',
                        value: false,
                    },
                    muted: {
                        source: 'static',
                        value: true,
                    },
                    loop: {
                        source: 'static',
                        value: false,
                    },
                    playsInline: {
                        source: 'static',
                        value: false,
                    },
                    showControls: {
                        source: 'static',
                        value: true,
                    },
                    showCover: {
                        source: 'static',
                        value: false,
                    },
                },
            },
        },
    );
}

describe('src/module/sw-cms/elements/video/component', () => {
    beforeAll(async () => {
        await setupCmsEnvironment();
        await import('src/module/sw-cms/elements/video');
    });

    it('should render without a source when there is no media data', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('video').exists()).toBe(false);
        expect(wrapper.find('.sw-cms-el-video__content-placeholder').exists()).toBe(true);
    });

    /**
     * The video stayed at the top left, because the alignment was only set on the wrapper,
     * whose content box already fills the whole slot.
     * @characterization
     */
    it('should align the video inside its content box', async () => {
        const wrapper = await createWrapper();

        await wrapper.setProps({
            element: {
                type: 'video',
                config: {
                    ...wrapper.props().element.config,
                    verticalAlign: { source: 'static', value: 'center' },
                    horizontalAlign: { source: 'static', value: 'flex-end' },
                },
                data: {
                    media: mediaDataMock,
                },
            },
        });

        const content = wrapper.find('.sw-cms-el-video__content');

        expect(content.attributes('style')).toContain('justify-content: flex-end');
        expect(content.attributes('style')).toContain('align-items: center');
    });

    /** @characterization */
    it('should not set an alignment on the content box when none is configured', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-cms-el-video__content').attributes('style')).not.toContain('justify-content');
        expect(wrapper.find('.sw-cms-el-video__content').attributes('style')).not.toContain('align-items');
    });

    /** @characterization */
    it('should offer the captions of the video in the preview player', async () => {
        const getVideoCaptionFile = jest.fn(() => Promise.resolve('WEBVTT'));

        Shopware.Service().register('mediaService', () => ({ getVideoCaptionFile }));
        Shopware.Store.get('session').currentLocale = 'en-GB';
        window.URL.createObjectURL = jest.fn(() => 'blob:caption');
        window.URL.revokeObjectURL = jest.fn();

        const wrapper = await createWrapper();

        await wrapper.setProps({
            element: {
                type: 'video',
                config: {
                    ...wrapper.props().element.config,
                    media: { source: 'static', value: '1' },
                },
                data: {
                    media: {
                        ...mediaDataMock,
                        metaData: {
                            video: {
                                captions: [
                                    { mediaId: 'de-file', language: 'de', label: null, default: true },
                                    { mediaId: 'en-file', language: 'en', label: 'English (US)', default: false },
                                ],
                            },
                        },
                    },
                },
            },
        });
        await flushPromises();

        const tracks = wrapper.findAll('track');

        expect(getVideoCaptionFile.mock.calls).toEqual([['de-file'], ['en-file']]);
        expect(tracks.map((track) => track.attributes('label'))).toEqual(['German', 'English (US)']);
        expect(tracks.map((track) => track.attributes('src'))).toEqual(['blob:caption', 'blob:caption']);
        expect(tracks[0].attributes('default')).toBeDefined();
    });

    it('should show media source regarding to media data', async () => {
        const wrapper = await createWrapper();

        await wrapper.setProps({
            element: {
                type: 'video',
                config: {
                    ...wrapper.props().element.config,
                    media: {
                        source: 'static',
                        value: '1',
                    },
                },
                data: {
                    media: mediaDataMock,
                },
            },
        });

        const video = wrapper.find('video');
        expect(video.attributes('src')).toContain(mediaDataMock.url);
    });

    it('should show mapped demo media when demo value is available', async () => {
        Shopware.Store.get('cmsPage').setCurrentDemoEntity({
            media: {
                url: 'http://shopware.com/demo-video.mp4',
            },
        });

        const wrapper = await createWrapper();

        await wrapper.setProps({
            element: {
                type: 'video',
                config: {
                    ...wrapper.props().element.config,
                    media: {
                        source: 'mapped',
                        value: 'category.media',
                    },
                },
                data: {},
            },
        });

        const video = wrapper.find('video');
        expect(video.attributes('src')).toContain('http://shopware.com/demo-video.mp4');
    });

    /**
     * Media custom fields could not be used as a mapped source for media elements.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14648
     */
    it('should resolve mapped media ids from custom fields', async () => {
        Shopware.Store.get('cmsPage').setCurrentDemoEntity({
            customFields: {
                heroVideo: '1',
            },
        });

        const wrapper = await createWrapper();

        await wrapper.setProps({
            element: {
                type: 'video',
                config: {
                    ...wrapper.props().element.config,
                    media: {
                        source: 'mapped',
                        value: 'category.customFields.heroVideo',
                    },
                },
                data: {},
            },
        });

        await flushPromises();

        const video = wrapper.find('video');
        expect(video.attributes('src')).toContain(mediaDataMock.url);
    });

    it('should show cover poster when cover media is present', async () => {
        const wrapper = await createWrapper();

        await wrapper.setProps({
            element: {
                type: 'video',
                config: {
                    ...wrapper.props().element.config,
                    showCover: {
                        source: 'static',
                        value: true,
                    },
                },
                data: {
                    media: {
                        ...mediaDataMock,
                        extensions: {
                            videoCoverMedia: coverMediaMock,
                        },
                    },
                },
            },
        });

        const video = wrapper.find('video');
        expect(video.attributes('poster')).toBe(coverMediaMock.url);
    });
});
