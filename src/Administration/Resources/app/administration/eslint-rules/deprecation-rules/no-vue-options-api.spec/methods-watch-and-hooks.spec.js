/**
 * @sw-package framework
 */

const { ruleTester, rule, importsError, optionsApiError } = require('./helpers');

// The settings of a `{ handler, … }` watcher, as written in the option and in the generated watch() call
const watcherSettings = [
    ['deep', ['deep: true']],
    ['immediate', ['immediate: true']],
    ['deep + immediate', ['immediate: true', 'deep: true']],
];

const watcherCases = watcherSettings.map(([label, settings]) => ({
    name: `Invalid: Convert watch with handler and ${label} to watch() in setup()`,
    code: `
      export default {
        watch: {
          count: {
            handler(newValue, oldValue) {
              console.log('Count changed:', newValue, oldValue);
            },
            ${settings.join(',\n            ')}
          }
        }
      };
      `,
    output: `
      import { watch } from 'vue';
export default {
        setup() {
          watch(count, (newValue, oldValue) => {
              console.log('Count changed:', newValue, oldValue);
            }, { ${settings.join(', ')} });

          return {
          };
        },

      };
      `,
    errors: [importsError, optionsApiError],
}));

// A Vue 2 lifecycle hook, its Composition API replacement and the text it logs
const lifecycleHooks = [
    ['mounted', 'onMounted', 'mounted'],
    ['updated', 'onUpdated', 'updated'],
    ['unmounted', 'onUnmounted', 'unmounted'],
    ['beforeMount', 'onBeforeMount', 'before mount'],
    ['beforeUpdate', 'onBeforeUpdate', 'before update'],
    ['beforeUnmount', 'onBeforeUnmount', 'before unmount'],
];

const lifecycleCases = lifecycleHooks.map(([hook, replacement, text]) => ({
    name: `Invalid: Convert "${replacement}" lifecycle hook to Composition API`,
    code: `
        export default {
            ${hook}() {
                console.log('Component ${text}');
            }
        };`,
    output: `
        import { ${replacement} } from 'vue';
export default {
            setup() {
          ${replacement}(() => {
                console.log('Component ${text}');
            });

          return {
          };
        },

        };`,
    errors: [importsError, optionsApiError],
}));

ruleTester.run('vue2-to-vue3-composition', rule, {
    valid: [
        {
            name: 'Valid: Vue 3 Composition API syntax (no errors)',
            code: `
      export default {
        setup() {
          const count = ref(0);
          const doubleCount = computed(() => count.value * 2);
          const increment = () => count.value++;
          watch(() => count.value, (newValue, oldValue) => console.log('Count changed:', newValue, oldValue));

          return { count, doubleCount, increment };
        }
      };
      `,
        },
        {
            name: 'Default export object which is not a Vue component (no errors)',
            code: `
            export default {
                get(key) {
                    const hash = crypto.createHash('sha1');
                    hash.update(key);
                    return hash.digest('hex');
                },
            };
            `,
        },
    ],
    invalid: [
        {
            name: 'Invalid without fix: Vue 2 Options API with disableFix option (no fix applied)',
            code: `
      export default {
        data() {
          return { count: 0 };
        }
      };
      `,
            options: ['disableFix'],
            errors: [optionsApiError],
        },
        {
            name: 'Invalid: Convert methods to functions in setup()',
            code: `
      export default {
        methods: {
          increment() {
            this.count++;
          }
        }
      };
      `,
            output: `
      export default {
        setup() {
          const increment = () => {
            this.count++;
          };

          return {
            increment,
          };
        },

      };
      `,
            errors: [optionsApiError],
        },
        {
            name: 'Invalid: Convert methods with debounce to functions in setup()',
            code: `
      export default {
        methods: {
        foo() {
            // Do something
            },
          debouncedSearch: debounce(function debouncedSearch() {
            // Do something
          }, 500),

          doChange: utils.debounce(function doChange() {
            // Do something
          }, 300),
        }
      };
      `,
            output: `
      export default {
        setup() {
          const foo = () => {
            // Do something
            };
      const debouncedSearch = debounce(function debouncedSearch() {
            // Do something
          }, 500);
      const doChange = utils.debounce(function doChange() {
            // Do something
          }, 300);

          return {
            foo,
            debouncedSearch,
            doChange,
          };
        },

      };
      `,
            errors: [optionsApiError],
        },
        {
            name: 'Invalid: Convert methods with TS types to functions in setup()',
            code: `
      export default {
        methods: {
            search(): void {
                // Do something
            },
            onSave(data: any): void {
                // Do something
            },
            async wait(): void {
                // Do something
            },
        }
      };
      `,
            output: `
      export default {
        setup() {
          const search = (): void => {
                // Do something
            };
      const onSave = (data: any): void => {
                // Do something
            };
      const wait = async (): void => {
                // Do something
            };

          return {
            search,
            onSave,
            wait,
          };
        },

      };
      `,
            errors: [optionsApiError],
        },
        {
            name: 'Invalid: Convert async methods to functions in setup()',
            code: `
      export default {
        methods: {
          async onSave() {
            await doSomething();
          }
        }
      };
      `,
            output: `
      export default {
        setup() {
          const onSave = async () => {
            await doSomething();
          };

          return {
            onSave,
          };
        },

      };
      `,
            errors: [optionsApiError],
        },
        {
            name: 'Invalid: Accessing props in setup()',
            code: `
      export default {
      props: ['count'],
        methods: {
          increment() {
            this.count++;
          }
        }
      };
      `,
            output: `
      export default {
      setup(props) {
          const increment = () => {
            props.count++;
          };

          return {
            increment,
          };
        },
props: ['count'],
        
      };
      `,
            errors: [optionsApiError],
        },
        {
            name: 'Invalid: Convert watch to watch() in setup()',
            code: `
      export default {
        watch: {
          count(newValue, oldValue) {
            console.log('Count changed:', newValue, oldValue);
          }
        }
      };
      `,
            output: `
      import { watch } from 'vue';
export default {
        setup() {
          watch(count, (newValue, oldValue) => {
            console.log('Count changed:', newValue, oldValue);
          });

          return {
          };
        },

      };
      `,
            errors: [importsError, optionsApiError],
        },
        {
            name: 'Invalid: Convert watch() with correct access to props',
            code: `
        export default {
            props: ['count'],
            watch: {
                count(newValue, oldValue) {
                    console.log('Count changed:', newValue, oldValue);
                }
            }
        };
        `,
            output: `
        import { watch } from 'vue';
export default {
            setup(props) {
          watch(props.count, (newValue, oldValue) => {
                    console.log('Count changed:', newValue, oldValue);
                });

          return {
          };
        },
props: ['count'],
            
        };
        `,
            errors: [importsError, optionsApiError],
        },
        ...watcherCases,
        ...lifecycleCases,
    ],
});
