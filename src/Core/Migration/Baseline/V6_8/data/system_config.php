<?php declare(strict_types=1);

/**
 * The default system configuration indexed by its key.
 */
return [
    'core.basicInformation.activeCaptchas' => [
        '_value' => [
            'honeypot',
        ],
    ],
    'core.basicInformation.activeCaptchasV2' => [
        '_value' => [
            'honeypot' => [
                'name' => 'Honeypot',
                'isActive' => true,
            ],
            'basicCaptcha' => [
                'name' => 'basicCaptcha',
                'isActive' => false,
            ],
            'googleReCaptchaV2' => [
                'name' => 'googleReCaptchaV2',
                'config' => [
                    'siteKey' => '',
                    'invisible' => false,
                    'secretKey' => '',
                ],
                'isActive' => false,
            ],
            'googleReCaptchaV3' => [
                'name' => 'googleReCaptchaV3',
                'config' => [
                    'siteKey' => '',
                    'secretKey' => '',
                    'thresholdScore' => 0.5,
                ],
                'isActive' => false,
            ],
        ],
    ],
    'core.basicInformation.contactPage' => [
        '_value' => '@cms_page:Default shop page layout with contact form',
    ],
    'core.basicInformation.email' => [
        '_value' => 'doNotReply@localhost.com',
    ],
    'core.basicInformation.firstNameFieldRequired' => [
        '_value' => true,
    ],
    'core.basicInformation.imprintPage' => [
        '_value' => '@cms_page:Imprint',
    ],
    'core.basicInformation.lastNameFieldRequired' => [
        '_value' => true,
    ],
    'core.basicInformation.phoneNumberFieldRequired' => [
        '_value' => true,
    ],
    'core.basicInformation.privacyPage' => [
        '_value' => '@cms_page:Privacy',
    ],
    'core.basicInformation.revocationPage' => [
        '_value' => '@cms_page:Right of rescission',
    ],
    'core.basicInformation.revocationRequestPage' => [
        '_value' => '@cms_page:Default shop page layout with revocation request form',
    ],
    'core.basicInformation.robotsRules' => [
        '_value' => 'Disallow: /account/
Disallow: /checkout/
Disallow: /widgets/
Allow: /widgets/cms/
Allow: /widgets/menu/offcanvas',
    ],
    'core.basicInformation.shippingPaymentInfoPage' => [
        '_value' => '@cms_page:Payment / Shipping',
    ],
    'core.basicInformation.shopName' => [
        '_value' => 'Demostore',
    ],
    'core.basicInformation.showRevocationButton' => [
        '_value' => false,
    ],
    'core.basicInformation.tosPage' => [
        '_value' => '@cms_page:Terms of service',
    ],
    'core.basicInformation.useDefaultCookieConsent' => [
        '_value' => true,
    ],
    'core.cart.columnTaxInsteadUnitPrice' => [
        '_value' => true,
    ],
    'core.cart.maxQuantity' => [
        '_value' => '100',
    ],
    'core.cart.openOffcanvasAfterAddToCart' => [
        '_value' => true,
    ],
    'core.cart.showDeliveryTime' => [
        '_value' => true,
    ],
    'core.cart.showSubtotal' => [
        '_value' => true,
    ],
    'core.cart.showTosCheckbox' => [
        '_value' => false,
    ],
    'core.cart.wishlistEnabled' => [
        '_value' => false,
    ],
    'core.cms.default_category_cms_page' => [
        '_value' => '@cms_page:Default listing layout',
    ],
    'core.cms.default_product_cms_page' => [
        '_value' => '@cms_page:Default product page Layout',
    ],
    'core.listing.allowBuyInListing' => [
        '_value' => true,
    ],
    'core.listing.defaultSearchResultSorting' => [
        '_value' => '@product_sorting:score',
    ],
    'core.listing.defaultSorting' => [
        '_value' => '@product_sorting:name-asc',
    ],
    'core.listing.findBestVariant' => [
        '_value' => false,
    ],
    'core.listing.ignoreMainVariantOnPriceSorting' => [
        '_value' => false,
    ],
    'core.listing.markAsNew' => [
        '_value' => '30',
    ],
    'core.listing.productsPerPage' => [
        '_value' => 24,
    ],
    'core.listing.reviewsPerPage' => [
        '_value' => 10,
    ],
    'core.listing.showDisplayedVariantUrl' => [
        '_value' => false,
    ],
    'core.listing.showReview' => [
        '_value' => true,
    ],
    'core.listing.showVariantOptionInSearchSuggestionResult' => [
        '_value' => false,
    ],
    'core.logging.cleanupInterval' => [
        '_value' => '86400',
    ],
    'core.logging.entryLifetimeSeconds' => [
        '_value' => '2678400',
    ],
    'core.logging.entryLimit' => [
        '_value' => '10000000',
    ],
    'core.loginRegistration.addressInputFieldArrangement' => [
        '_value' => 'zip-city-state',
    ],
    'core.loginRegistration.confirmationUrl' => [
        '_value' => '/registration/confirm?em=%%HASHEDEMAIL%%&hash=%%SUBSCRIBEHASH%%',
    ],
    'core.loginRegistration.doubleOptInResendInterval' => [
        '_value' => 24,
    ],
    'core.loginRegistration.invalidateSessionOnLogOut' => [
        '_value' => false,
    ],
    'core.loginRegistration.nameFieldsRequiredForCompanyAccounts' => [
        '_value' => true,
    ],
    'core.loginRegistration.passwordMinLength' => [
        '_value' => '8',
    ],
    'core.loginRegistration.pwdRecoverUrl' => [
        '_value' => '/account/recover/password?hash=%%RECOVERHASH%%',
    ],
    'core.loginRegistration.requireDataProtectionCheckbox' => [
        '_value' => false,
    ],
    'core.loginRegistration.showLegalGuaranteeNotice' => [
        '_value' => true,
    ],
    'core.loginRegistration.showSalutation' => [
        '_value' => true,
    ],
    'core.loginRegistration.unusedGuestCustomerLifetime' => [
        '_value' => 86400,
    ],
    'core.measurementUnits.length' => [
        '_value' => 'mm',
    ],
    'core.measurementUnits.system' => [
        '_value' => 'metric',
    ],
    'core.measurementUnits.weight' => [
        '_value' => 'kg',
    ],
    'core.newsletter.doubleOptIn' => [
        '_value' => true,
    ],
    'core.newsletter.doubleOptInRegistered' => [
        '_value' => false,
    ],
    'core.newsletter.subscribeUrl' => [
        '_value' => '/newsletter-subscribe?em=%%HASHEDEMAIL%%&hash=%%SUBSCRIBEHASH%%',
    ],
    'core.register.minPasswordLength' => [
        '_value' => 8,
    ],
    'core.scheduled_indexers' => [
        '_value' => [
            'flow.indexer' => [],
            'rule.indexer' => [],
            'media.indexer' => [],
            'product.indexer' => [],
            'Swag.TreeIndexer' => [],
            'Swag.EntityIndexer' => [],
            'Swag.SeoUrlIndexer' => [],
            'media_folder.indexer' => [],
            'sales_channel.indexer' => [],
            'Swag.BreadcrumbIndexer' => [],
            'Swag.ChildCountIndexer' => [],
            'media.path.post_update' => [],
            'payment_method.indexer' => [],
            'product_stream.indexer' => [],
            'Swag.InheritanceIndexer' => [],
            'Swag.RulePayloadIndexer' => [],
            'Swag.ProductStockIndexer' => [],
            'Swag.ProductStreamIndexer' => [],
            'Swag.MediaThumbnailIndexer' => [],
            'Swag.ProductKeywordIndexer' => [],
            'Swag.VariantListingIndexer' => [],
            'Swag.MediaFolderSizeIndexer' => [],
            'cms_page_media_usage.indexer' => [],
            'newsletter_recipient.indexer' => [],
            'Swag.ManyToManyIdFieldIndexer' => [],
            'Swag.MediaFolderConfigIndexer' => [],
            'Swag.PromotionExclusionIndexer' => [],
            'Swag.ProductCategoryTreeIndexer' => [],
            'Swag.ProductListingPriceIndexer' => [],
            'Swag.PromotionRedemptionIndexer' => [],
            'Swag.ProductRatingAverageIndexer' => [],
            'Swag.ProductSearchKeywordIndexer' => [],
            'media_folder_configuration.indexer' => [],
            'product.description_teaser.indexer' => [],
            'product_translation_media_usage.indexer' => [],
            'category_translation_media_usage.indexer' => [],
            'landing_page_translation_media_usage.indexer' => [],
        ],
    ],
    'core.seo.redirectToCanonicalUrl' => [
        '_value' => true,
    ],
    'core.sitemap.excludeLinkedProducts' => [
        '_value' => false,
    ],
    'core.sitemap.sitemapRefreshStrategy' => [
        '_value' => '2',
    ],
    'core.sitemap.sitemapRefreshTime' => [
        '_value' => 3600,
    ],
    'core.store.apiUri' => [
        '_value' => 'https://api.shopware.com',
    ],
    'core.storefrontSettings.iconCache' => [
        '_value' => true,
    ],
    'core.tax.defaultTaxRate' => [
        '_value' => '@tax:Standard rate',
    ],
    'core.update.apiUri' => [
        '_value' => 'https://update-api.shopware.com',
    ],
    'core.update.channel' => [
        '_value' => 'stable',
    ],
    'core.update.code' => [
        '_value' => '',
    ],
    'core.userPermission.passwordMinLength' => [
        '_value' => 8,
    ],
    'core.webhook.entryLifetimeSeconds' => [
        '_value' => '1209600',
    ],
];
