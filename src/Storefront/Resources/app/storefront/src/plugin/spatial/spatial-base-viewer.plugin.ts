// @ts-ignore
import Plugin from 'src/plugin-system/plugin.class';
// @ts-ignore
import type NativeEventEmitter from 'src/helper/emitter.helper';
import type { QuickView } from '@shopware-ag/dive/quickview';
import type { StateData } from '@shopware-ag/dive/state';
import { loadDIVE } from './utils/spatial-dive-load-util';

/**
 * How long the viewer waits for its scene state before it gives up and shows its error state, in milliseconds.
 */
const SCENE_STATE_TIMEOUT = 15000;

/**
 * @package innovation
 *
 * @experimental stableVersion:v6.8.0 feature:SPATIAL_BASES
 */
// @ts-ignore
export default class SpatialBaseViewerPlugin extends Plugin {

    /**
     * Without a `sceneStateUrl`, the viewer shows the model behind `modelUrl`.
     */
    public static options: { sceneStateUrl: string | null } = {
        sceneStateUrl: null,
    };

    protected rendering = false;

    public canvas: HTMLCanvasElement | undefined;

    public ready = false;
    $emitter: NativeEventEmitter;

    public options!: {
        modelUrl: string;
        sliderPosition: number;
        sceneStateUrl: string | null;
    };

    protected dive: QuickView | undefined;

    /**
     * initialize plugin
     */
    public async init() {
        await loadDIVE();

        await this.initViewer();
    }

    /**
     * initialize the viewer
     * @param force - Will reinitialize the viewer entirely. Otherwise, only the canvas and renderer will be reinitialized.
     */
    public async initViewer() {
        this.setReady(false);
        // @ts-ignore
        this.canvas = this.el as HTMLCanvasElement;
        this.canvas.tabIndex = 0;

        if (this.dive == undefined) {
            const dive = await this.createQuickView(this.options.modelUrl);

            if (dive === null) return;

            this.dive = dive;

            const model = 'model' in this.dive ? this.dive.model : undefined;

            // @ts-ignore - animations is inherited from Object3D
            const animations: { name: string }[] = model ? model.animations : [];
            if (model && animations.length > 0) {
                // instantiate animation system
                const animSystem = new window.DIVEAnimationPlugin.AnimationSystem();
                await animSystem.fromClips(model, animations as never);
                this.dive.clock.addTicker(animSystem);

                // create animator
                const animator = await animSystem.fromClips(model, animations as never);
                animator.loop = 'repeat';

                // automatically play the first animation
                animator.play();

                // container
                const animContainer = this.canvas.parentElement?.querySelector('.spatial-anim-container') as HTMLElement | null;
                if (!animContainer) {
                    return;
                }

                // button
                const animButton = animContainer.querySelector('.spatial-anim-button');
                if (!animButton) {
                    return;
                }

                animButton.addEventListener('click', () => {
                    if (animator.state === 'playing') {
                        animator.pause();
                        animButton.classList.remove('spatial-anim-play');
                    } else {
                        animator.resume();
                        animButton.classList.add('spatial-anim-play');
                    }
                });

                const animButtonCircle = animButton.querySelector('.spatial-anim-button-circle') as HTMLElement;
                if (!animButtonCircle) {
                    return;
                }
                animButtonCircle.style.setProperty('--progress', String(0));

                const originalUpdate = animator.update.bind(animator);
                animator.update = (deltaTime: number) => {
                    originalUpdate(deltaTime);
                    const progress = animator.duration > 0 ? animator.time / animator.duration : 0;
                    animButtonCircle.style.setProperty('--progress', String(progress));
                };

                // show button
                animButton.classList.add('spatial-anim-play');
                animButton.classList.remove('visually-hidden');

                if (animations.length > 1) {
                    const animSwitchContainer = animContainer.querySelector('.spatial-anim-switch-container') as HTMLElement;
                    if (!animSwitchContainer) {
                        return;
                    }
                    const animSwitch = animSwitchContainer.querySelector('.spatial-anim-switch') as HTMLSelectElement;
                    if (!animSwitch) {
                        return;
                    }
                    animations.forEach((animation) => {
                        const option = document.createElement('option');
                        option.value = animation.name;
                        option.textContent = animation.name;
                        animSwitch.appendChild(option);
                    });
                    animSwitch.addEventListener('change', (event: Event) => {
                        const selectedOption = (event.target as HTMLSelectElement).value;
                        animator.play(selectedOption);
                        animButton.classList.add('spatial-anim-play');
                        animButtonCircle.style.setProperty('--progress', String(0));
                    });

                    animSwitchContainer.classList.remove('visually-hidden');
                }
            }
        }

        // @ts-ignore
        this.$emitter.publish('Viewer/initViewer');
    }

    /**
     * Builds the viewer for this canvas: from the scene state behind `sceneStateUrl` when the option is set,
     * from the model URL otherwise. Returning null leaves the canvas empty;
     * a rejection, also when the scene state cannot be loaded, puts the viewer into its error state.
     */
    protected async createQuickView(modelUrl: string): Promise<QuickView | null> {
        if (this.options.sceneStateUrl) {
            const state = await this.loadSceneState(this.options.sceneStateUrl);

            return window.DIVEQuickViewPlugin.QuickView(state, { autoStart: false, canvas: this.canvas });
        }

        return window.DIVEQuickViewPlugin.QuickView(modelUrl, { autoStart: false, canvas: this.canvas });
    }

    /**
     * Fetches the scene state for the viewer. Override it to change how the state is fetched.
     * Rejects when the state cannot be loaded within 15 seconds or is not a JSON object,
     * which puts the viewer into its error state.
     * @param sceneStateUrl - The URL of the DIVE scene state JSON, from the `sceneStateUrl` option.
     */
    protected async loadSceneState(sceneStateUrl: string): Promise<StateData> {
        const request = new AbortController();
        const timeout = window.setTimeout(() => request.abort(), SCENE_STATE_TIMEOUT);

        try {
            const response = await fetch(sceneStateUrl, {
                headers: { Accept: 'application/json' },
                signal: request.signal,
            });

            if (!response.ok) {
                throw new Error(`The scene state at ${sceneStateUrl} could not be loaded: HTTP ${response.status}`);
            }

            const state: unknown = await response.json();

            // A string would be loaded as a model URI, so only a plain object counts as scene state.
            if (typeof state !== 'object' || state === null || Array.isArray(state)) {
                throw new Error(`The scene state at ${sceneStateUrl} is not a JSON object`);
            }

            return state as StateData;
        } catch (error) {
            if (request.signal.aborted) {
                throw new Error(`The scene state at ${sceneStateUrl} did not load within ${SCENE_STATE_TIMEOUT} ms`);
            }

            throw error;
        } finally {
            window.clearTimeout(timeout);
        }
    }

    /**
     * Start rendering loop
     */
    public async startRendering() {
        // Prevent multiple render loops
        if (this.rendering) {
            return;
        }

        // start render loop
        this.rendering = true;
        await this.dive?.startAsync();

        if (!this.rendering) {
            return;
        }

        // Add classes to canvas parent
        this.canvas?.parentElement?.classList.add('spatial-canvas-rendering');

        if (this.ready) {
            this.canvas?.parentElement?.classList.add('spatial-canvas-display');
        }

        // Publish events
        // @ts-ignore
        this.$emitter.publish('Viewer/startRendering');
    }

    /**
     * Stop rendering loop
     */
    public stopRendering() {
        if (!this.rendering) {
            return;
        }

        // stop render loop
        this.rendering = false;

        this.dive?.stop();

        // Remove classes from canvas parent
        this.canvas?.parentElement?.classList.remove('spatial-canvas-rendering');

        // Publish events
        // @ts-ignore
        this.$emitter.publish('Viewer/stopRendering');
    }

    public setReady(ready: boolean) {
        if (this.ready === ready) {
            return;
        }
        this.ready = ready;
        this.onReady(ready);
    }

    protected onReady(state: boolean) {
        if (this.canvas == undefined) {
            return;
        }
        if (state) {
            // @ts-ignore
            this.$emitter.publish('Viewer/ready');
            this.canvas.parentElement?.classList.add('spatial-canvas-ready');
            if (this.rendering) {
                this.canvas.parentElement?.classList.add('spatial-canvas-display');
            }
        } else {
            // @ts-ignore
            this.$emitter.publish('Viewer/notReady');
            this.canvas.parentElement?.classList.remove('spatial-canvas-ready');
            this.canvas.parentElement?.classList.remove('spatial-canvas-display');
        }
    }
}
