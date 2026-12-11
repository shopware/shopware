/**
 * @sw-package framework
 */

const { ruleTester, rule, importsError, optionsApiError } = require('./helpers');

// Each component needs vue imports, so both errors are reported
const convertedComponents = [
    {
        name: 'Invalid: Convert data() to ref in setup()',
        code: `
      export default {
        data() {
          return {
            count: 0
          };
        }
      };
      `,
        output: `
      import { ref } from 'vue';
export default {
        setup() {
          const count = ref(0);

          return {
            count,
          };
        },

      };
      `,
    },
    {
        name: 'Invalid: Convert data() to reactive in setup()',
        code: `
      export default {
        data() {
          return {
            someObject: {
              count: 0
            }
          };
        }
      };
      `,
        output: `
      import { reactive } from 'vue';
export default {
        setup() {
          const someObject = reactive({
              count: 0
            });

          return {
            someObject,
          };
        },

      };
      `,
    },
    {
        name: 'Invalid: Convert data() to reactive with reassignment in setup()',
        code: `
      export default {
        data() {
          return {
            tax: {}
          };
        },
        methods: {
            setTax() {
                this.tax = { rate: 1 };
            }
        }
      };
      `,
        output: `
      import { reactive } from 'vue';
export default {
        setup() {
          const tax = reactive({});
      const setTax = () => {
                Object.assign(tax, { rate: 1 });
            };

          return {
            tax,
            setTax,
          };
        },

        
      };
      `,
    },
    {
        name: 'Invalid: Convert data() to reactive with multi-line reassignment in setup()',
        code: `
      export default {
        data() {
          return {
            numberRange: {}
          };
        },
        methods: {
            async loadEntityData() {
                this.numberRange = await this.numberRangeRepository.get(
                    this.numberRangeId,
                    Shopware.Context.api,
                    this.numberRangeCriteria,
                );
            }
        }
      };
      `,
        output: `
      import { reactive } from 'vue';
export default {
        setup() {
          const numberRange = reactive({});
      const loadEntityData = async () => {
                Object.assign(numberRange, await this.numberRangeRepository.get(
                    this.numberRangeId,
                    Shopware.Context.api,
                    this.numberRangeCriteria,
                ))
;
            };

          return {
            numberRange,
            loadEntityData,
          };
        },

        
      };
      `,
    },
    {
        name: 'Invalid: Convert data() to reactive and ref combined in setup()',
        code: `
      export default {
        data() {
          return {
            someObject: {
              count: 0
            },
            message: 'Hello World'
          };
        }
      };
      `,
        output: `
      import { reactive, ref } from 'vue';
export default {
        setup() {
          const someObject = reactive({
              count: 0
            });
      const message = ref('Hello World');

          return {
            someObject,
            message,
          };
        },

      };
      `,
    },
    {
        name: 'Invalid: Convert normal computed properties to computed() in setup()',
        code: `
      export default {
        data() {
          return {
            count: 0
          };
        },
        computed: {
          doubleCount() {
            return this.count * 2;
          }
        },};
      `,
        output: `
      import { ref, computed } from 'vue';
export default {
        setup() {
          const count = ref(0);
          const doubleCount = computed(() => {
            return count.value * 2;
          });

          return {
            count,
            doubleCount,
          };
        },

        };
      `,
    },
    {
        name: 'Invalid: Convert computed property with getter and setter to computed() in setup()',
        code: `
      export default {
        data() {
          return {
            count: 0
          };
        },
        computed: {
          doubleCount: {
            get() {
                return this.count * 2;
            },
            set(value) {
                this.count = value / 2;
            }
          }
        }};
      `,
        output: `
      import { ref, computed } from 'vue';
export default {
        setup() {
          const count = ref(0);
          const doubleCount = computed({
            get() {
                return count.value * 2;
            },
            set(value) {
                count.value = value / 2;
            }
          });

          return {
            count,
            doubleCount,
          };
        },

        };
      `,
    },
    {
        name: 'Invalid: Convert multiple Vue 2 Options API properties (data, computed, methods, watch) to Composition API',
        code: `
      export default {
        data() {
          return { count: 0 };
        },
        computed: {
          doubleCount() {
            return this.count * 2;
          }
        },
        methods: {
          increment() {
            this.count++;
          }
        },
        watch: {
          count(newValue, oldValue) {
            console.log('Count changed:', newValue, oldValue);
          }
        }
    };`,
        output: `
      import { ref, computed, watch } from 'vue';
export default {
        setup() {
          const count = ref(0);
          const doubleCount = computed(() => {
            return count.value * 2;
          });
      const increment = () => {
            count.value++;
          };
      watch(count, (newValue, oldValue) => {
            console.log('Count changed:', newValue, oldValue);
          });

          return {
            count,
            doubleCount,
            increment,
          };
        },

        
        
        
    };`,
    },
];

ruleTester.run('vue2-to-vue3-composition', rule, {
    valid: [],
    invalid: convertedComponents.map((component) => ({ ...component, errors: [importsError, optionsApiError] })),
});
