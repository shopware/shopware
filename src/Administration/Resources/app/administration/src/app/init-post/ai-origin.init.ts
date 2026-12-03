/**
 * @sw-package discovery
 */
import { startC2pa } from 'src/core/helper/ai-origin.helper';

function start(): void {
    startC2pa().catch(() => {
        // the first upload of an image starts it again
    });
}

/**
 * Starts the C2PA SDK in the background, so the AI origin of the first uploaded image is detected without waiting for it.
 *
 * @private
 */
export default function initializeAiOriginDetection(): void {
    const loginService = Shopware.Service('loginService');

    loginService.addOnLoginListener(start);

    if (loginService.isLoggedIn()) {
        start();
    }
}
