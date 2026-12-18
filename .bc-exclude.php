<?php declare(strict_types=1);

/**
 * A null destination adds |null to the previous type.
 *
 * @param list<array{'default'|'property'|'getter'|'association', string, string|null, non-empty-list<string>}> $changes
 */
$entityExclusions = static function (string $entity, array $changes): string {
    $messages = [];
    foreach ($changes as [$kind, $from, $to, $members]) {
        $to ??= $from . '|null';
        foreach ($members as $member) {
            $property = $entity . '#$' . $member;
            $getter = $entity . '#get' . ucfirst($member) . '()';
            $setter = '$' . $member . ' of ' . $entity . '#set' . ucfirst($member) . '()';

            array_push($messages, ...match ($kind) {
                'default' => ["Property $property changed default value from $from to $to"],
                'property' => ["Type of property $property changed from $from to $to"],
                'getter' => [
                    "The return type of $getter changed from $from to $to",
                    "The return type of $getter changed from $from to the non-covariant $to",
                ],
                'association' => [
                    "Type of property $property changed from $from|null to $to|null",
                    "The return type of $getter changed from $from|null to $to|null",
                    "The return type of $getter changed from $from|null to the non-covariant $to|null",
                    "The parameter $setter changed from $from to $to",
                    "The parameter $setter changed from $from to a non-contravariant $to",
                ],
            });
        }
    }

    return '\A\[BC\] CHANGED: (?:' . implode('|', array_map(static fn (string $message): string => preg_quote($message, '/'), $messages)) . ')\z';
};

return [
    'filePatterns' => [
        '**/Test/**', // Testing
        '**/src/Core/Framework/Update/**', // Updater
        '**/src/Core/TestBootstrapper.php', // Testing
        '**/src/Core/Framework/Demodata/Faker/Commerce.php', // dev dependency
        '**/src/Core/DevOps/StaticAnalyze/**', // dev dependency
        '**/src/Core/Profiling/Doctrine/BacktraceDebugDataHolder.php', // dev dependency
        '**/src/Core/Migration/Traits/MigrationUntouchedDbTestTrait.php', // Test code in prod
        '**src/Core/Framework/Script/ServiceStubs.php', // never intended to be extended
        '**/tests/unit/Core/DevOps/Docs/Script/_fixtures/**', // Testing
        '**/src/Core/Framework/App/AppException.php', // intended to be internal
    ],
    'errors' => [
        // Don't complain about doctrine library changes
        'Doctrine\\\\DBAL',

        // Will be typed in Symfony 8 (maybe)
        preg_quote('Symfony\Component\Console\Command\Command#configure() changed from no type to void', '/'),

        // False positive, when an object extends Symfony Command and has its own constructor
        '.* was added to Method __construct\(\) of class Symfony\\\\Component\\\\Console\\\\Command\\\\Command',
        preg_quote('Symfony\Component\Console\Command\Command#__construct()', '/'),

        // Cannot be inspected through reflection https://github.com/Roave/BetterReflection/issues/1376
        'An enum expression .* is not supported in .*',

        // Expected to be appended when a new event is added
        preg_quote('Value of constant Shopware\Core\Framework\Webhook\Hookable', '/'),

        // Expected to be appended when a new default admin user privilege is added; existing entries are never removed
        preg_quote('Value of constant Shopware\Core\Framework\Api\Context\AdminApiSource::DEFAULT_USER_PRIVILEGES', '/'),

        // Expected to be appended when a new internal route default is added; existing entries are never removed
        preg_quote('Value of constant Shopware\Core\PlatformRequest::ATTRIBUTE_INTERNAL_ROUTE_PARAMS', '/'),

        // Expected to grow when new robots.txt directives are supported
        preg_quote('ADDED: Case Shopware\Storefront\Page\Robots\Struct\RobotsDirectiveType::', '/') . '.* was added',

        // swagger-php 6.4 is required for OpenAPI 3.2 generation. The reported
        // BC changes are in the third-party OpenApi\Analysis API. Extensions
        // that only define OpenAPI annotations/attributes continue to work; code
        // using swagger-php programmatically has a documented migration path in
        // RELEASE_INFO-6.7.md / UPGRADE-6.7.md.
        preg_quote('REMOVED: Method OpenApi\Analysis#getSchemaForSource() was removed', '/'),
        preg_quote('REMOVED: Method OpenApi\Analysis#getContext() was removed', '/'),
        preg_quote('REMOVED: Method OpenApi\Analysis#process() was removed', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$annotations changed from having no type to SplObjectStorage', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$classes changed from having no type to array', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$interfaces changed from having no type to array', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$traits changed from having no type to array', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$enums changed from having no type to array', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$openapi changed from having no type to OpenApi\Annotations\OpenApi|null', '/'),
        preg_quote('CHANGED: Type of property OpenApi\Analysis#$context changed from having no type to OpenApi\Context|null', '/'),
        preg_quote('CHANGED: The parameter $annotation of OpenApi\Analysis#addAnnotation() changed from object', '/'),
        preg_quote('CHANGED: The parameter $class of OpenApi\Analysis#getSuperClasses() changed from string to string|null', '/'),
        preg_quote('CHANGED: The parameter $class of OpenApi\Analysis#getInterfacesOfClass() changed from string to string|null', '/'),
        preg_quote('CHANGED: The parameter $source of OpenApi\Analysis#getTraitsOfClass() changed from string to string|null', '/'),
        preg_quote('ADDED: Parameter sourceClass was added to Method getAnnotationForSource() of class OpenApi\Analysis', '/'),
        preg_quote('CHANGED: Parameter 1 of OpenApi\Analysis#getAnnotationForSource() changed name from class to sourceClass', '/'),
        preg_quote('CHANGED: The return type of OpenApi\Analysis#split() changed from no type to stdClass', '/'),

        // MailDataSimulatorFieldEvent no longer exposes Faker in the runtime simulate feature
        preg_quote('REMOVED: Property Shopware\Core\Content\MailTemplate\Service\Event\MailDataSimulatorFieldEvent#$faker was removed', '/'),
        preg_quote('REMOVED: Parameter faker was removed from Method Shopware\Core\Content\MailTemplate\Service\Event\MailDataSimulatorFieldEvent::__construct()', '/'),

        // Optional parameter added with default null; existing callers are unaffected
        preg_quote('ADDED: Parameter introducedIn was added to Method triggerDeprecationOrThrow() of class Shopware\Core\Framework\Feature', '/'),
        preg_quote('ADDED: Parameter silentUntil was added to Method triggerDeprecationOrThrow() of class Shopware\Core\Framework\Feature', '/'),

        // Optional parameter added with default null; callers are unaffected and decorations go through
        // AbstractCartLoadRoute::load(), which keeps its signature until the change announced for 6.8.
        // CartLoadRoute is not an extension point, its getDecorated() throws a DecorationPatternException.
        preg_quote('ADDED: Parameter cart was added to Method load() of class Shopware\Core\Checkout\Cart\SalesChannel\CartLoadRoute', '/'),

        // Optional parameter added with default null; existing callers and subclass constructors are unaffected
        preg_quote('ADDED: Parameter text was added to Method __construct() of class Shopware\Core\Content\LegalGuaranteeNotice\SalesChannel\LegalGuaranteeNoticeRouteResponse', '/'),

        // Promoted properties expose their default on the constructor parameter rather than
        // ReflectionProperty. CustomerZipCode still initializes this property to true.
        preg_quote('CHANGED: Property Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerZipCode#$caseSensitiveCheck changed default value from true to NULL', '/'),

        // Rule classes are tagged @final
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Customer\Rule\CustomerBirthdayRule#$birthday changed from string|null to string|array|null', '/'),
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Cart\Rule\LineItemReleaseDateRule#$lineItemReleaseDate changed from string|null to string|array|null', '/'),
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Cart\Rule\LineItemCreationDateRule#$lineItemCreationDate changed from string|null to string|array|null', '/'),
        preg_quote('REMOVED: Property Shopware\Core\Checkout\Cart\Rule\LineItemPurchasePriceRule#$isNet was removed', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Framework\Rule\Rule#getConfig() changed from Shopware\Core\Framework\Rule\RuleConfig|null to Shopware\Core\Framework\Rule\RuleConfig', '/'),

        // Rule::getConfig() already permits null. These deprecated implementations keep returning
        // RuleConfig in 6.7 and only return null when their removal flag v6.8.0.0 is active.
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Cart\Rule\LineItemStockRule#getConfig() changed from Shopware\Core\Framework\Rule\RuleConfig to ', '/') . '(?:the non-covariant )?' . preg_quote('Shopware\Core\Framework\Rule\RuleConfig|null', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Cart\Rule\LineItemProductStatesRule#getConfig() changed from Shopware\Core\Framework\Rule\RuleConfig to ', '/') . '(?:the non-covariant )?' . preg_quote('Shopware\Core\Framework\Rule\RuleConfig|null', '/'),

        // DefinitionValidator is @final; optional parameter added with default [], existing callers are unaffected
        preg_quote('ADDED: Parameter toleratedNonStandardForeignKeys was added to Method validate() of class Shopware\Core\Framework\DataAbstractionLayer\DefinitionValidator', '/'),

        // DocumentType translations were incorrectly typed as product translations
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeEntity#$translations changed from Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationCollection|null', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeEntity#getTranslations() changed from Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationCollection|null', '/'),
        preg_quote('CHANGED: The parameter $translations of Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeEntity#setTranslations() changed from Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationCollection', '/'),

        // Contravariant widening so the filter also accepts PartialEntity media from partial listing loading
        preg_quote('The parameter $media of Shopware\Storefront\Framework\Twig\Extension\UrlEncodingTwigFilter#encodeMediaUrl() changed from', '/'),

        // Contravariant widening: the event now also accepts the UserRecoveryStruct that replaces the
        // deprecated user_recovery entity. Every existing caller keeps working, the entity arm is
        // deprecated for v6.8.0 (see the #[ParameterTypeNarrowing] attribute on the constructor).
        preg_quote('CHANGED: The parameter $userRecovery of Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent#__construct() changed from Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity', '/'),

        // Experimental MCP feature (gated behind the MCP_SERVER flag, all MCP classes are
        // @experimental stableVersion:v6.8.0). The MCP rate-limit route was split per API
        // scope, replacing the single RateLimiter::MCP constant with MCP_ADMIN_API /
        // MCP_STORE_API. The constant lived on the non-experimental RateLimiter class so it
        // was not auto-skipped, but it is part of the still-experimental MCP surface.
        preg_quote('REMOVED: Constant Shopware\Core\Framework\RateLimiter\RateLimiter::MCP was removed', '/'),

        // Experimental app MCP DAL aggregates were replaced by the generic app feature storage.
        // Their accessors lived on stable parent entities, so the BC checker does not infer the
        // experimental status from the removed aggregate types.
        preg_quote('REMOVED: Property Shopware\Core\Framework\App\AppEntity#$mcp', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Framework\App\AppEntity#getMcp', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Framework\App\AppEntity#setMcp', '/'),
        preg_quote('REMOVED: Property Shopware\Core\System\Language\LanguageEntity#$appMcp', '/'),
        preg_quote('REMOVED: Method Shopware\Core\System\Language\LanguageEntity#getAppMcp', '/'),
        preg_quote('REMOVED: Method Shopware\Core\System\Language\LanguageEntity#setAppMcp', '/'),

        // EntitySearchResult::merge() takes EntityCollection (not self) so it accepts any collection, not just other search results.
        'CHANGED: The parameter \$collection of Shopware\\\\Core\\\\Framework\\\\DataAbstractionLayer\\\\EntityCollection#merge\(\) changed from self to (?:a non-contravariant )?Shopware\\\\Core\\\\Framework\\\\DataAbstractionLayer\\\\EntityCollection',

        // Translated CustomerGroupEntity properties are now nullable like the translation entity (fixes #16461).
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#$registrationTitle changed from string to string|null', '/'),
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#$registrationIntroduction changed from string to string|null', '/'),
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#$registrationOnlyCompanyRegistration changed from bool to bool|null', '/'),
        preg_quote('CHANGED: Type of property Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#$registrationSeoMetaDescription changed from string to string|null', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#getRegistrationTitle() changed from string', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#getRegistrationIntroduction() changed from string', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#getRegistrationOnlyCompanyRegistration() changed from bool', '/'),
        preg_quote('CHANGED: The return type of Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity#getRegistrationSeoMetaDescription() changed from string', '/'),

        // ProductEntity::$guaranteeConfirmed is null for a variant that inherits it, like every other inherited product flag.
        preg_quote('CHANGED: Type of property Shopware\Core\Content\Product\ProductEntity#$guaranteeConfirmed changed from bool to bool|null', '/'),
        preg_quote('CHANGED: Property Shopware\Core\Content\Product\ProductEntity#$guaranteeConfirmed changed default value from false to NULL', '/'),

        // An uninitialized typed property cannot be read, so initializing it with [] does not break any working caller.
        preg_quote('CHANGED: Property Shopware\Core\Checkout\Cart\CartContextHashStruct#$lineItems changed default value from NULL to array', '/'),

        // parent method has no type. not really a break
        preg_quote('CHANGED: The return type of Shopware\Core\Framework\Migration\Command\RefreshMigrationCommand#configure() changed from void to ', '/'),

        // intended to be internal on release
        preg_quote('CHANGED: Shopware\Core\Content\Seo\SeoUrlRoute\EntitySeoUrlRouteInterface was marked "@internal"', '/'),
        preg_quote('CHANGED: Shopware\Core\Content\Seo\SeoUrlRoute\EntityRouteResolver was marked "@internal"', '/'),

        // AppException is internal, but its methods are still compared through subclasses that are not marked internal
        preg_quote('Shopware\Core\Framework\App\AppException', '/') . '(::|#|$)',

        // Only thrown during the legacy commercial license sync; all services
        // that used it have published versions using the new webhooks instead
        preg_quote('REMOVED: Constant Shopware\Core\Service\ServiceException::SERVICE_MISSING_APP_SECRET_INFO was removed', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Service\ServiceException::missingAppSecretInfo() was removed', '/'),

        // Not sure why an external library is complained about
        preg_quote('CHANGED: The return type of Twig\Extension\AbstractExtension#getNodeVisitors() changed from no type to array', '/'),

        // Not released yet, so safe to be removed again
        preg_quote('REMOVED: Class Shopware\Core\System\SystemConfig\Service\SystemConfigDefinitionService has been deleted', '/'),
        preg_quote('REMOVED: Class Shopware\Core\Checkout\Document\Extension\DocumentRouteExtension has been deleted', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\WriteOutcome#rows() was removed', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\OutcomeRow#isInPayload() was removed', '/'),

        // The content system is unreleased (absent from every release tag) and its extension surface,
        // listed in InternalClassRule::CONTENT_SYSTEM_PUBLIC_SURFACE, carries no @experimental marker yet,
        // so a removal on it is not auto-skipped the way the MCP and DocumentV2 surfaces are.
        // Marking the surface @experimental removes the need for these entries.
        preg_quote('REMOVED: Method Shopware\Core\Framework\ContentSystem\Layout\StoredTree#validate() was removed', '/'),
        preg_quote('REMOVED: Constant Shopware\Core\Framework\ContentSystem\ContentSystemException::INVALID_VERSION_TOKEN was removed', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Framework\ContentSystem\ContentSystemException::invalidVersionToken() was removed', '/'),
        preg_quote('REMOVED: Constant Shopware\Core\Framework\ContentSystem\ContentSystemException::DEFAULT_CONTENT_LAYOUT_DELETION was removed', '/'),
        preg_quote('REMOVED: Method Shopware\Core\Framework\ContentSystem\ContentSystemException::defaultContentLayoutDeletion() was removed', '/'),

        // Entity defaults and type corrections. Match each member and its exact transition.
        $entityExclusions('Shopware\Core\Content\Cms\CmsPageEntity', [
            ['default', 'NULL', 'false', ['locked']],
            ['association', 'Shopware\Core\Content\Cms\CmsPageCollection', 'Shopware\Core\System\SalesChannel\SalesChannelCollection', ['homeSalesChannels']],
        ]),
        $entityExclusions('Shopware\Core\Content\Flow\FlowEntity', [
            ['property', 'string', null, ['description']],
        ]),
        $entityExclusions('Shopware\Core\Content\ImportExport\Aggregate\ImportExportFile\ImportExportFileEntity', [
            ['property', 'int', null, ['size']],
        ]),
        $entityExclusions('Shopware\Core\Content\ImportExport\ImportExportProfileEntity', [
            ['property', 'string', null, ['label']],
        ]),
        $entityExclusions('Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateType\MailTemplateTypeEntity', [
            ['property', 'string', null, ['name']],
        ]),
        $entityExclusions('Shopware\Core\Content\Product\ProductEntity', [
            ['property', 'Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceCollection', null, ['prices']],
        ]),
        $entityExclusions('Shopware\Core\Framework\App\Aggregate\FlowAction\AppFlowActionEntity', [
            ['property', 'string', null, ['label']],
            ['property', 'array', null, ['parameters', 'config', 'headers', 'requirements']],
        ]),
        $entityExclusions('Shopware\Core\Framework\App\AppEntity', [
            ['default', 'NULL', 'true', ['allowDisable']],
            ['default', 'NULL', 'false', ['active', 'configurable']],
            ['default', 'NULL', var_export([], true), ['modules', 'cookies']],
            ['default', 'NULL', '0', ['templateLoadPriority']],
            ['property', 'array', null, ['modules', 'cookies']],
        ]),
        $entityExclusions('Shopware\Core\Framework\Plugin\PluginEntity', [
            ['default', 'NULL', 'false', ['active', 'managedByComposer']],
            ['property', 'string', null, ['label']],
        ]),
        $entityExclusions('Shopware\Core\System\Country\CountryEntity', [
            ['default', 'NULL', '1', ['position']],
            ['default', 'NULL', 'false', [
                'displayStateInRegistration', 'forceStateInRegistration', 'checkVatIdPattern', 'vatIdRequired',
                'postalCodeRequired', 'isEu', 'checkPostalCodePattern', 'checkAdvancedPostalCodePattern',
            ]],
            ['default', 'NULL', 'true', ['active', 'shippingAvailable']],
            ['property', 'Shopware\Core\Framework\DataAbstractionLayer\TaxFreeConfig', null, ['customerTax', 'companyTax']],
            ['property', 'array', null, ['addressFormat']],
        ]),
        $entityExclusions('Shopware\Core\System\Language\LanguageEntity', [
            ['default', 'NULL', 'true', ['active']],
            [
                'association',
                'Shopware\Core\Content\MailTemplate\Aggregate\MailHeaderFooter\MailHeaderFooterCollection',
                'Shopware\Core\Content\MailTemplate\Aggregate\MailHeaderFooterTranslation\MailHeaderFooterTranslationCollection',
                ['mailHeaderFooterTranslations'],
            ],
            [
                'association',
                'Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateType\MailTemplateTypeDefinition',
                'Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateTypeTranslation\MailTemplateTypeTranslationCollection',
                ['mailTemplateTypeTranslations'],
            ],
            [
                'association',
                'Shopware\Core\Content\MailTemplate\MailTemplateCollection',
                'Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateTranslation\MailTemplateTranslationCollection',
                ['mailTemplateTranslations'],
            ],
            [
                'association',
                'Shopware\Core\System\DeliveryTime\DeliveryTimeCollection',
                'Shopware\Core\System\DeliveryTime\Aggregate\DeliveryTimeTranslation\DeliveryTimeTranslationCollection',
                ['deliveryTimeTranslations'],
            ],
        ]),
        $entityExclusions('Shopware\Core\System\NumberRange\Aggregate\NumberRangeType\NumberRangeTypeEntity', [
            ['property', 'string', null, ['typeName', 'technicalName']],
            ['getter', 'string', null, ['typeName', 'technicalName']],
            [
                'association',
                'Shopware\Core\System\NumberRange\Aggregate\NumberRangeSalesChannel\NumberRangeSalesChannelEntity',
                'Shopware\Core\System\NumberRange\Aggregate\NumberRangeSalesChannel\NumberRangeSalesChannelCollection',
                ['numberRangeSalesChannels'],
            ],
        ]),
        $entityExclusions('Shopware\Core\System\SalesChannel\Aggregate\SalesChannelTranslation\SalesChannelTranslationEntity', [
            ['default', 'NULL', 'true', ['homeEnabled']],
            ['property', 'bool', null, ['homeEnabled']],
        ]),
        $entityExclusions('Shopware\Core\System\SalesChannel\SalesChannelEntity', [
            ['default', 'NULL', '\'horizontal\'', ['taxCalculationType']],
            ['default', 'NULL', '2', ['navigationCategoryDepth']],
            ['default', 'NULL', 'false', ['maintenance']],
            ['default', 'NULL', 'true', ['active', 'homeEnabled']],
            ['property', 'bool', null, ['homeEnabled', 'hreflangActive']],
            ['property', 'Shopware\Core\Content\MeasurementSystem\MeasurementUnits', null, ['measurementUnits']],
            [
                'association',
                'Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition',
                'Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelCollection',
                ['documentBaseConfigSalesChannels'],
            ],
        ]),
        $entityExclusions('Shopware\Core\System\Tax\Aggregate\TaxRuleType\TaxRuleTypeEntity', [
            ['property', 'string', null, ['typeName']],
            ['getter', 'string', null, ['typeName']],
        ]),
        $entityExclusions('Shopware\Core\System\User\UserEntity', [
            ['default', 'NULL', '\'UTC\'', ['timeZone']],
            ['default', 'NULL', 'true', ['active']],
            ['property', 'bool', null, ['admin']],
        ]),
        $entityExclusions('Shopware\Core\Checkout\Customer\Aggregate\CustomerGroup\CustomerGroupEntity', [
            ['default', 'NULL', 'true', ['displayGross']],
            ['default', 'NULL', 'false', ['registrationActive']],
        ]),
        $entityExclusions('Shopware\Core\Checkout\DocumentV2\DocumentEntity', [
            ['default', 'NULL', 'false', ['sent', 'static']],
            ['default', 'NULL', var_export([], true), ['config']],
            ['property', 'array', null, ['config']],
            ['property', 'string', null, ['orderId', 'orderVersionId']],
        ]),
        $entityExclusions('Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity', [
            ['default', 'NULL', 'true', ['good', 'removable', 'stackable']],
            ['default', 'NULL', '1', ['position']],
            ['property', 'array', null, ['states']],
            ['property', 'string', null, ['parentVersionId', 'productVersionId']],
        ]),
        $entityExclusions('Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity', [
            ['property', 'array', null, ['validationData']],
        ]),
        $entityExclusions('Shopware\Core\Checkout\Promotion\PromotionEntity', [
            ['default', 'NULL', 'false', ['active', 'exclusive', 'useIndividualCodes']],
            ['default', 'NULL', '1', ['priority']],
            ['default', 'NULL', '0', ['orderCount']],
            ['property', 'array', null, ['exclusionIds']],
        ]),
        $entityExclusions('Shopware\Core\Checkout\Shipping\ShippingMethodEntity', [
            ['default', 'NULL', 'false', ['active']],
            ['default', 'NULL', '1', ['position']],
            ['default', 'NULL', '\'auto\'', ['taxType']],
        ]),
    ],
];
