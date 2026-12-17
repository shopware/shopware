/**
 * @sw-package framework
 */
import type Criteria from '@shopware-ag/meteor-admin-sdk/es/data/Criteria';
import { defineComponent } from 'vue';
import type RuleConditionService from '../service/rule-condition.service';
import createCriteriaFromArray from '../service/criteria-helper.service';
import convertUnit from '../../module/sw-settings-rule/utils/unit-conversion.utils';

const { Mixin } = Shopware;

interface Field {
    name: string;
    type: string;
    config: {
        name: string;
        componentName?: string;
        criteria: Criteria;
        options: unknown[];
        placeholder: string;
        descriptionProperty?: string;
        descriptionPosition?: string;
    };
}

interface Config {
    operatorSet: null;
    fields: Field[];
}

type BetweenValue = {
    from: string | null;
    to: string | null;
};

const FIELD_TYPE = {
    BOOL: 'bool',
    DATE: 'date',
    DATETIME: 'datetime',
    MULTI_ENTITY_SELECT: 'multi-entity-id-select',
    MULTI_SELECT: 'multi-select',
    SINGLE_ENTITY_SELECT: 'single-entity-id-select',
    SINGLE_SELECT: 'single-select',
    TAGGED: 'tagged',
    TIMEZONE: 'timezone',
} as const;

const FIELD_TYPE_GROUP: Record<'DATE' | 'ENTITY_SELECT' | 'LIST_VALUED' | 'OPTION_SELECT', string[]> = {
    DATE: [FIELD_TYPE.DATE, FIELD_TYPE.DATETIME],
    ENTITY_SELECT: [FIELD_TYPE.MULTI_ENTITY_SELECT, FIELD_TYPE.SINGLE_ENTITY_SELECT],
    LIST_VALUED: [FIELD_TYPE.MULTI_ENTITY_SELECT, FIELD_TYPE.MULTI_SELECT, FIELD_TYPE.TAGGED],
    OPTION_SELECT: [FIELD_TYPE.MULTI_SELECT, FIELD_TYPE.SINGLE_SELECT],
};

const FIELD_DEFAULT = {
    DESCRIPTION_POSITION: 'bottom',
    NAME_PREFIX: 'sw-field--',
    TAGGED_COMPONENT: 'sw-multi-tag-select',
} as const;

const OPERATOR = {
    BETWEEN: 'between',
} as const;

const SNIPPET = {
    BASE_PATH: 'global.sw-condition-generic',
    NO: 'global.default.no',
    OPTIONS: 'options',
    PLACEHOLDER: 'placeholder',
    YES: 'global.default.yes',
} as const;

const CSS_CLASS = {
    CONDITION_TYPE_PREFIX: 'sw-condition__condition-type-',
    CONDITION_VALUE: 'sw-condition__condition-value',
} as const;

/* Mixin uses many untyped dependencies */
/* eslint-disable @typescript-eslint/no-unsafe-call,@typescript-eslint/no-unsafe-member-access,@typescript-eslint/no-unsafe-return,@typescript-eslint/no-unsafe-assignment */

/**
 * @private
 */
export default Mixin.register(
    'generic-condition',
    defineComponent({
        data(): {
            visibleValue: null | number;
            baseUnit: unknown;
            selectedUnit: unknown;
        } {
            return {
                visibleValue: null,
                baseUnit: null,
                selectedUnit: null,
            };
        },

        computed: {
            config(): Config {
                // @ts-expect-error - condition is available in base component
                const config = Shopware.Store.get('ruleConditionsConfig').getConfigForType(this.condition.type as string) as
                    | Config
                    | undefined;

                if (!config) {
                    return { operatorSet: null, fields: [] };
                }

                return config;
            },

            inputKey(): string | null {
                if (!this.config.fields.length) {
                    return null;
                }

                return this.config.fields[0].name;
            },

            operators(): ReturnType<RuleConditionService['getOperatorOptionsByIdentifiers']> | null {
                if (!this.config.operatorSet) {
                    return null;
                }

                const isMultiValue = Object.values(this.config.fields ?? {}).some((field) =>
                    FIELD_TYPE_GROUP.LIST_VALUED.includes(field.type),
                );

                // @ts-expect-error
                return this.conditionDataProviderService.getOperatorOptionsByIdentifiers(
                    // @ts-expect-error
                    this.config.operatorSet.operators,
                    isMultiValue,
                );
            },

            /**
             * This computed property serves the purpose of dynamically matching the values of the condition from the config.
             * From the config we create nested properties with their own getters/setters. We iterate the `fields` objects
             * that contain the properties `type` and `name` for each field. The `type` property is used to determine
             * the initial value of the nested property within the getter. The `name` property is used as the key within
             * the `rule_condition` entities `value` object, setting/getting the actual values accordingly.
             */
            values() {
                const values = {};

                Object.values(this.config.fields).forEach((field) => {
                    const { name, type } = field;

                    Object.defineProperty(values, name, {
                        get: () => {
                            // @ts-expect-error
                            this.ensureValueExist();

                            if (FIELD_TYPE_GROUP.LIST_VALUED.includes(type)) {
                                // @ts-expect-error
                                return this.condition.value[name] || [];
                            }

                            // @ts-expect-error
                            return this.condition.value[name];
                        },
                        set: (value) => {
                            // @ts-expect-error
                            this.ensureValueExist();

                            // @ts-expect-error
                            this.condition.value = {
                                // @ts-expect-error
                                ...this.condition.value,
                                [name]: value,
                            };
                        },
                    });
                });

                return values;
            },

            boolOptions() {
                return [
                    {
                        label: this.$t(SNIPPET.YES),
                        value: true,
                    },
                    {
                        label: this.$t(SNIPPET.NO),
                        value: false,
                    },
                ];
            },

            timezoneOptions(): { label: string; value: string }[] {
                return Shopware.Service('timezoneService').getTimezoneOptions();
            },

            conditionValueClasses(): { [key: string]: boolean } {
                return {
                    [CSS_CLASS.CONDITION_VALUE]: !!this.config.operatorSet || Object.values(this.config.fields).length > 1,
                    // @ts-expect-error
                    [`${CSS_CLASS.CONDITION_TYPE_PREFIX}${this.condition.type}`]: true,
                };
            },
        },

        methods: {
            getBind(field: Field) {
                const fieldClone = Shopware.Utils.object.cloneDeep(field);

                const snippetBasePath = [
                    SNIPPET.BASE_PATH,
                    // @ts-expect-error
                    this.condition.type,
                    fieldClone.name,
                ];

                const placeholderPath = [
                    ...snippetBasePath,
                    SNIPPET.PLACEHOLDER,
                ].join('.');

                if (FIELD_TYPE_GROUP.ENTITY_SELECT.includes(fieldClone.type) && fieldClone.config.criteria) {
                    fieldClone.config.criteria = createCriteriaFromArray(fieldClone.config.criteria);
                }

                if (FIELD_TYPE_GROUP.OPTION_SELECT.includes(fieldClone.type) && fieldClone.config.options) {
                    fieldClone.config.options = fieldClone.config.options.map((value) => {
                        return {
                            label: this.$t([...snippetBasePath, SNIPPET.OPTIONS, value].join('.')),
                            value,
                        };
                    });
                }

                if (fieldClone.config.descriptionProperty) {
                    fieldClone.config.descriptionPosition ??= FIELD_DEFAULT.DESCRIPTION_POSITION;
                }

                if (fieldClone.type === FIELD_TYPE.BOOL) {
                    fieldClone.type = FIELD_TYPE.SINGLE_SELECT;
                    fieldClone.config.options = this.boolOptions;
                }

                if (fieldClone.type === FIELD_TYPE.TIMEZONE) {
                    fieldClone.type = FIELD_TYPE.SINGLE_SELECT;
                    fieldClone.config.options = this.timezoneOptions;
                }

                if (fieldClone.type === FIELD_TYPE.TAGGED) {
                    fieldClone.config.componentName ??= FIELD_DEFAULT.TAGGED_COMPONENT;
                }

                if (this.$te(placeholderPath)) {
                    fieldClone.config.placeholder = this.$t(placeholderPath);
                }

                fieldClone.config.name = `${FIELD_DEFAULT.NAME_PREFIX}${fieldClone.name}`;

                return fieldClone;
            },

            updateFieldValue(fieldName: string, value: number, to = undefined, from = undefined) {
                if (!from || !to || from === to) {
                    // @ts-expect-error
                    this.values[fieldName] = value;

                    return;
                }

                // @ts-expect-error
                this.values[fieldName] = convertUnit(value, {
                    from,
                    to,
                });
            },

            updateVisibleValue(value: number) {
                this.visibleValue = value;
            },

            getVisibleValue(fieldName: string) {
                if (this.visibleValue === null) {
                    // @ts-expect-error - value exists in main component
                    return this.values[fieldName];
                }

                return this.visibleValue;
            },

            isBetweenDateField(field: Field): boolean {
                // @ts-expect-error - operator is available in base component
                if (this.operator !== OPERATOR.BETWEEN) {
                    return false;
                }

                return FIELD_TYPE_GROUP.DATE.includes(field.type);
            },

            updateBetweenDateValue(fieldName: string, value: BetweenValue) {
                // @ts-expect-error - value exists in main component
                this.values[fieldName] = value;
            },

            handleUnitChange(event: { unit: unknown; value: number }) {
                this.selectedUnit = event.unit;

                this.updateVisibleValue(event.value);
            },

            /**
             * @param event represents the base unit
             */
            setDefaultUnit(event: unknown) {
                this.baseUnit = event;
            },
        },
    }),
);
