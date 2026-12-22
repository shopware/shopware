import { announceHoveredDropZones } from './sidebar-tree-drag-state.util';

describe('module/sw-experience-studio/util/sidebar-tree-drag-state.util', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('announces the hovered elements outside the dragged element and not its ancestors or itself', () => {
        document.body.innerHTML = `
            <div id="tree">
                <div id="dragged"><span id="inside"></span></div>
                <div id="zone"><span id="zone-child"></span></div>
            </div>
        `;
        const entered: string[] = [];
        document.querySelectorAll<HTMLElement>('[id]').forEach((element) => {
            element.onmouseenter = () => entered.push(element.id);
        });
        const hovered = [
            'tree',
            'dragged',
            'inside',
            'zone',
            'zone-child',
        ].map((id) => document.getElementById(id));
        jest.spyOn(document, 'querySelectorAll').mockReturnValue(hovered as never);

        announceHoveredDropZones(document.getElementById('dragged') as HTMLElement);

        expect(entered).toEqual(['zone', 'zone-child']);
    });
});
