import { test as base } from '@playwright/test';
import type { FixtureTypes, Task } from '@fixtures/AcceptanceTest';
import { getLanguageData } from '@fixtures/AcceptanceTest';

/**
 * Switches the Administration content language via the smart-bar language switch on the product
 * detail page. The option label is taken from the language itself, so it stays correct for any locale.
 */
export const SwitchAdminLanguage = base.extend<{ SwitchAdminLanguage: Task }, FixtureTypes>({
    SwitchAdminLanguage: async ({ AdminProductDetail, TestDataService }, use) => {
        const task = (locale: string) => {
            return async function SwitchAdminLanguage() {
                const label = (await getLanguageData(TestDataService.AdminApiClient, locale)).name;
                // Searchable select: open, type to filter, click the exact match ("Deutsch" is a prefix
                // of "Deutsch (Schweiz)", so the option is matched on its full text).
                await AdminProductDetail.languageSwitch.click();
                await AdminProductDetail.languageSwitchInput.fill(label);
                await AdminProductDetail.languageSwitchOption(label).click();
            };
        };

        await use(task);
    },
});
