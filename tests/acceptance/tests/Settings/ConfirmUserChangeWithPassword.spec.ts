import { test, expect } from '@fixtures/AcceptanceTest';

test(
    'As an admin, I must confirm a change to a user with my password before it is saved.',
    { tag: '@Settings' },
    async ({ ShopAdmin, AdminPage, AdminSession, TestDataService, InstanceMeta }) => {
        test.skip(InstanceMeta.isSaaS, 'SaaS sessions are verified at the identity provider, not with a password');

        const user = await TestDataService.createUser();
        const changedFirstName = `${user.firstName} changed`;

        const confirmModal = AdminPage.locator('.sw-modal');
        const passwordField = confirmModal.locator('.sw-settings-user-detail__confirm-password input');

        await test.step('Change the first name of the user and save.', async () => {
            await ShopAdmin.goesTo(`#/sw/users/permissions/user.detail/${user.id}`);

            const firstNameField = AdminPage.locator('.sw-settings-user-detail__grid-firstName input');
            await ShopAdmin.expects(firstNameField).toHaveValue(user.firstName);
            await firstNameField.fill(changedFirstName);

            await AdminPage.locator('.smart-bar__actions .sw-settings-user-detail__save-action').click();
        });

        await test.step('The change waits for the password.', async () => {
            await ShopAdmin.expects(passwordField).toBeVisible();

            const storedUser = await TestDataService.getUserById(user.id);
            expect(storedUser.firstName).toBe(user.firstName);
        });

        await test.step('Confirm with the password of the logged in admin.', async () => {
            const saveResponse = AdminPage.waitForResponse(
                (response) => response.url().includes(`/api/user/${user.id}`) && response.request().method() === 'PATCH',
            );

            await passwordField.fill(AdminSession.user.password);
            await confirmModal.locator('.sw-modal__footer .mt-button--primary').click();

            expect((await saveResponse).ok()).toBeTruthy();
            await ShopAdmin.expects(confirmModal).toBeHidden();

            const storedUser = await TestDataService.getUserById(user.id);
            expect(storedUser.firstName).toBe(changedFirstName);
        });
    },
);
