import { test, expect } from '@fixtures/AcceptanceTest';
import { satisfies } from 'compare-versions';

test(
    `Update an existing Shopware ${process.env.SHOPWARE_UPDATE_FROM} instance.`,
    { tag: '@Update' },
    async ({ page, AdminApiContext, InstanceMeta }) => {
        test.slow();

        await page.goto(process.env.ADMIN_URL);

        await expect(page.locator('css=.sw-admin-menu__header-logo').first()).toBeVisible({
            timeout: 20000,
        });

        (await (await AdminApiContext.get(`./_info/config`)).json()) as {
            version: string;
        };

        await page.goto('#/sw/settings/shopware/updates/wizard');

        await page.getByRole('button', { name: 'Start update' }).click();

        const updateModal = page.getByRole('dialog');

        await updateModal.getByLabel("Yes, I've created a backup.").check();

        // eslint-disable-next-line playwright/no-conditional-in-test
        if (satisfies(InstanceMeta.version, '<6.7.15.0')) {
            await updateModal.getByRole('button', { name: 'Install' }).click();
        } else {
            await updateModal.getByRole('button', { name: 'Continue' }).click();
        }
        await page.waitForLoadState('domcontentloaded');

        await page.getByRole('link', { name: 'Continue' }).click();
        await page.waitForLoadState('domcontentloaded');

        await page.getByRole('button', { name: 'Continue' }).click();
        await page.waitForLoadState('domcontentloaded');

        await page.getByRole('button', { name: 'Update Shopware' }).click();

        const response = await page.waitForResponse((response) => response.url().includes('/update/_finish'), {
            timeout: 120000,
        });
        expect(response.status()).toBe(200);

        await page.screenshot();

        await expect(page.getByRole('heading', { name: 'Finish' })).toBeVisible({ timeout: 120000 });

        const versionResponse = await AdminApiContext.get('./_info/config');
        expect(versionResponse.ok(), '/_info/config request failed').toBeTruthy();
        const config = (await versionResponse.json()) as { version: string };

        // The updated instance re-enables the first run wizard, whose modal cannot be closed from
        // the UI and covers the admin menu. Mark it as finished before the Administration loads:
        // reloading it afterwards could abort its token refresh and revoke the session.
        const firstRunWizardResponse = await AdminApiContext.post('./_action/store/frw/finish');
        expect(firstRunWizardResponse.ok(), '/_action/store/frw/finish request failed').toBeTruthy();

        await page.getByRole('button', { name: 'Open Administration' }).click();

        // test admin login
        // Wait until the page is loaded
        await expect(page.locator('css=.sw-admin-menu__header-logo').first()).toBeVisible({
            timeout: 60000,
        });

        // The version is shown inside the user actions menu in the admin menu footer.
        await page.locator('css=.sw-admin-menu__user-actions-toggle').click();
        await expect(page.locator('css=.sw-version__info').first()).toContainText(`${config.version}`, {
            timeout: 60000,
        });
    },
);
