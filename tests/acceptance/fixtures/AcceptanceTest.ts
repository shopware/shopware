import { BUNDLED_RESOURCES, mergeTests, test as ShopwareTestSuite } from '@shopware-ag/acceptance-test-suite';
import { test as shopAdminTasks } from '@tasks/ShopAdminTasks';
import { test as shopCustomerTasks } from '@tasks/ShopCustomerTasks';
import { test as HomeProducts } from './HomeProducts';
import { test as VisualTestSetup } from './VisualTestSetup';

export * from '@shopware-ag/acceptance-test-suite';

BUNDLED_RESOURCES.en['storefront/checkout'].confirm.submitOrder = 'Buy now';

export const test = mergeTests(ShopwareTestSuite, shopCustomerTasks, shopAdminTasks, HomeProducts, VisualTestSetup);
