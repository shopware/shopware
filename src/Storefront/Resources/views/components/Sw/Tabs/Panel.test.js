import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import * as bootstrap from 'bootstrap';
import 'shopware';
import { mount } from 'shopware-test-utils';
import TabsPanel from './Panel';

function panelMarkup(prefix = '', tabs = ['description', 'reviews']) {
    const id = (name) => `${prefix}${name}`;

    return `
        <div class="sw-tabs" data-component="Sw:Tabs:Panel" id="${id('panel')}">
            <ul class="sw-tabs__nav nav nav-tabs" role="tablist">
                ${tabs.map((name, index) => `
                    <li class="nav-item" role="presentation">
                        <button class="nav-link${index === 0 ? ' active' : ''}" id="sw-tab-${id(name)}" type="button" role="tab"
                                data-bs-toggle="tab" data-bs-target="#sw-tab-pane-${id(name)}">${name}</button>
                    </li>
                `).join('')}
            </ul>
            <div class="sw-tabs__content tab-content">
                ${tabs.map((name) => `
                    <div class="tab-pane" id="sw-tab-pane-${id(name)}" role="tabpanel" data-tab-hash="${name}"></div>
                `).join('')}
            </div>
        </div>
    `;
}

function createPanel(id = 'panel', options = {}) {
    return mount(TabsPanel, document.getElementById(id), options);
}

function isOpen(name) {
    return document.getElementById(`sw-tab-${name}`).classList.contains('active');
}

describe('Sw:Tabs:Panel', () => {
    beforeEach(() => {
        vi.stubGlobal('bootstrap', bootstrap);
        Element.prototype.scrollIntoView = vi.fn();
        window.history.replaceState(null, '', window.location.pathname);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('keeps the opened tab in the URL hash without adding a history entry', () => {
        document.body.innerHTML = panelMarkup();
        const component = createPanel();
        const entries = window.history.length;

        document.getElementById('sw-tab-reviews').click();

        expect(window.location.hash).toBe('#reviews');
        expect(window.history.length).toBe(entries);
        // Opening a tab by hand must not move the page.
        expect(component.el.scrollIntoView).not.toHaveBeenCalled();
        component.destroy();
    });

    it('opens the tab named by the hash and scrolls to the panel', () => {
        window.location.hash = '#reviews';
        document.body.innerHTML = panelMarkup();

        const component = createPanel();

        expect(isOpen('reviews')).toBe(true);
        expect(isOpen('description')).toBe(false);
        expect(component.el.scrollIntoView).toHaveBeenCalledWith({ block: 'start' });
        component.destroy();
    });

    it('follows a later change of the hash', () => {
        document.body.innerHTML = panelMarkup();
        const component = createPanel();

        window.location.hash = '#reviews';
        window.dispatchEvent(new Event('hashchange'));

        expect(isOpen('reviews')).toBe(true);
        component.destroy();
    });

    it('leaves the first tab open for a hash that names none of its tabs', () => {
        window.location.hash = '#something-else';
        document.body.innerHTML = panelMarkup();

        const component = createPanel();

        expect(isOpen('description')).toBe(true);
        expect(component.el.scrollIntoView).not.toHaveBeenCalled();
        expect(window.location.hash).toBe('#something-else');
        component.destroy();
    });

    it('only reacts in the panel that owns the tab when there are several panels', () => {
        window.location.hash = '#shipping';
        document.body.innerHTML = panelMarkup() + panelMarkup('second-', ['details', 'shipping']);

        const first = createPanel('panel');
        const second = createPanel('second-panel');

        expect(isOpen('description')).toBe(true);
        expect(isOpen('second-shipping')).toBe(true);
        expect(first.el.scrollIntoView).toHaveBeenCalledTimes(1);
        expect(first.el.scrollIntoView.mock.contexts[0]).toBe(second.el);
        first.destroy();
        second.destroy();
    });

    it('does nothing when deep linking is switched off', () => {
        window.location.hash = '#reviews';
        document.body.innerHTML = panelMarkup();
        const component = createPanel('panel', { deepLinking: false });

        expect(isOpen('reviews')).toBe(false);

        document.getElementById('sw-tab-reviews').click();
        document.getElementById('sw-tab-description').click();

        expect(window.location.hash).toBe('#reviews');
        component.destroy();
    });

    it('stops following the hash once destroyed', () => {
        document.body.innerHTML = panelMarkup();
        const component = createPanel();
        component.destroy();

        window.location.hash = '#reviews';
        window.dispatchEvent(new Event('hashchange'));
        expect(isOpen('reviews')).toBe(false);

        document.getElementById('sw-tab-description').classList.remove('active');
        document.getElementById('sw-tab-reviews').click();
        document.getElementById('sw-tab-description').click();
        expect(window.location.hash).toBe('#reviews');
    });
});
