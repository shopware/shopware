/**
 * @sw-package framework
 *
 * Finds component references for the upgrade codemods: `Component.override/extend/register/build` calls in
 * scripts, and element names and attributes in templates.
 */

const COMPONENT_METHODS = ['override', 'extend', 'register', 'build', 'wrapComponentConfig'];

/**
 * Whether `node` is `Component` or `Shopware.Component`.
 */
function isComponentFactory(node) {
    if (node.type === 'Identifier') {
        return node.name === 'Component';
    }

    return (
        node.type === 'MemberExpression' &&
        !node.computed &&
        node.object.type === 'Identifier' &&
        node.object.name === 'Shopware' &&
        node.property.type === 'Identifier' &&
        node.property.name === 'Component'
    );
}

function stringValue(node) {
    if (!node) {
        return null;
    }

    if (node.type === 'Literal' && typeof node.value === 'string') {
        return node.value;
    }

    if (node.type === 'TemplateLiteral' && node.expressions.length === 0) {
        return node.quasis[0].value.cooked;
    }

    return null;
}

const destructured = new WeakMap();

function programOf(node) {
    let root = node;

    while (root.parent) {
        root = root.parent;
    }

    return root;
}

/**
 * The methods a program destructures from the component factory, by their local names, as in
 * `const { register, extend } = Shopware.Component`.
 */
function destructuredMethods(program) {
    if (!destructured.has(program)) {
        const methods = new Map();

        walk(program, (node) => {
            if (node.type !== 'VariableDeclarator' || node.id.type !== 'ObjectPattern' || !node.init || !isComponentFactory(node.init)) {
                return;
            }

            node.id.properties
                .filter(({ type, computed, key, value }) => type === 'Property' && !computed && key.type === 'Identifier' && value.type === 'Identifier')
                .filter(({ key }) => COMPONENT_METHODS.includes(key.name))
                .forEach(({ key, value }) => methods.set(value.name, key.name));
        });

        destructured.set(program, methods);
    }

    return destructured.get(program);
}

/**
 * The method of the component factory that `callee` calls, also through a name the program destructures, or `null`.
 */
function calledMethod(callee) {
    if (callee.type === 'Identifier') {
        return destructuredMethods(programOf(callee)).get(callee.name) ?? null;
    }

    const isFactoryMethod =
        callee.type === 'MemberExpression' &&
        !callee.computed &&
        callee.property.type === 'Identifier' &&
        COMPONENT_METHODS.includes(callee.property.name) &&
        isComponentFactory(callee.object);

    return isFactoryMethod ? callee.property.name : null;
}

/**
 * Reads a `Component.<method>(…)` call, also of a method the program destructures from `Component`.
 *
 * - `override('sw-x', options)`: `name` and `target` are `sw-x`.
 * - `extend('acme-x', 'sw-x', options)`: `name` is `acme-x`, `target` is `sw-x`.
 * - `register('acme-x', options)` and `build('sw-x')`: `name` and `target` are the first argument.
 */
function readComponentCall(node) {
    const method = node.type === 'CallExpression' ? calledMethod(node.callee) : null;

    if (method === null) {
        return null;
    }

    const [first, second, third] = node.arguments;
    const name = stringValue(first);

    if (method === 'extend') {
        return { method, name, target: stringValue(second), options: third ?? null, call: node };
    }

    if (method === 'wrapComponentConfig') {
        return { method, name: null, target: null, options: first ?? null, call: node };
    }

    return { method, name, target: name, options: second ?? null, call: node };
}

/**
 * The name of a template element as written, lowercased (`<sw-tabs>`, `<SwTabs>` → `sw-tabs`).
 */
function elementName(element) {
    return String(element.rawName ?? element.name)
        .replace(/([a-z0-9])([A-Z])/g, '$1-$2')
        .toLowerCase();
}

/**
 * The key of an attribute or directive without `:`/`v-bind:` (`:resize-width` → `resize-width`).
 */
function attributeName(attribute) {
    if (!attribute.directive) {
        return attribute.key.rawName ?? attribute.key.name;
    }

    if (attribute.key.name?.name !== 'bind' || !attribute.key.argument || attribute.key.argument.type !== 'VIdentifier') {
        return null;
    }

    return attribute.key.argument.rawName ?? attribute.key.argument.name;
}

/**
 * A prop or attribute name without dashes and case, so `resize-width`, `resizeWidth` and `resizewidth` compare equal.
 */
function normalizedName(name) {
    return name.replace(/-/g, '').toLowerCase();
}

/**
 * The normalized key of a static attribute or `v-bind`, or null for other directives.
 */
function attributeKey(attribute) {
    const name = attributeName(attribute);

    return name === null ? null : normalizedName(name);
}

/**
 * Finds a static attribute or `v-bind` of an element by its name in any case style.
 */
function findAttribute(element, name) {
    const key = normalizedName(name);

    return element.startTag.attributes.find((attribute) => attributeKey(attribute) === key);
}

/**
 * The range of an attribute including the whitespace before it, for removing it cleanly.
 */
function attributeRemovalRange(sourceCode, attribute) {
    const text = sourceCode.text;
    let start = attribute.range[0];

    while (start > 0 && /\s/.test(text[start - 1])) {
        start -= 1;
    }

    return [start, attribute.range[1]];
}

/**
 * Whether `node` lies within `outer`.
 */
function contains(outer, node) {
    return outer.range[0] <= node.range[0] && node.range[1] <= outer.range[1];
}

/**
 * Visits every node below `root` depth-first. Skips `parent` links and token/comment arrays.
 */
function walk(root, visit) {
    const stack = [root];

    while (stack.length > 0) {
        const node = stack.pop();

        if (!node || typeof node.type !== 'string') {
            continue;
        }

        visit(node);

        for (const key of Object.keys(node)) {
            if (key === 'parent' || key === 'tokens' || key === 'comments' || key === 'templateBody') {
                continue;
            }

            const value = node[key];

            if (Array.isArray(value)) {
                for (let index = value.length - 1; index >= 0; index -= 1) {
                    stack.push(value[index]);
                }
            } else if (value && typeof value.type === 'string') {
                stack.push(value);
            }
        }
    }
}

module.exports = {
    walk,
    contains,
    stringValue,
    readComponentCall,
    elementName,
    attributeName,
    normalizedName,
    attributeKey,
    findAttribute,
    attributeRemovalRange,
};
