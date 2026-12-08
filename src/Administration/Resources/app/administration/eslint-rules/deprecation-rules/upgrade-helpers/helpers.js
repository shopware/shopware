/**
 * @sw-package framework
 *
 * Shared helpers for the Shopware upgrade ESLint rules: AST traversal, component & override
 * detection, member/global lookup, Twig template analysis, TODO comment insertion, and Twig block matching.
 */

const fs = require('fs');
const path = require('path');
const vueParser = require('vue-eslint-parser');

const TODO_PREFIX = 'TODO Codemod';
const LINE_TERMINATORS = /\r\n|[\r\n\u2028\u2029]/g;
const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
const COMPONENT_METHODS = ['override', 'extend', 'register', 'build', 'wrapComponentConfig'];
const OPTION_KINDS = ['computed', 'methods', 'watch', 'props', 'inject', 'provide', 'data', 'emits'];
const OVERRIDE_CALL = /Component\s*\.\s*(override|extend)\(\s*(['"`])([\w-]+)\2\s*(?:,\s*(['"`])([\w-]+)\4)?/g;
const REGISTER_CALL_RE = /Component\s*\.\s*register\(\s*(['"`])([\w-]+)\1/g;
const SCRIPT_FILE = /\.(?:[cm]?js|[cm]?ts)$/;
const SPEC_FILE = /\.spec\.[cm]?[jt]s$/;
const TEMPLATE_COMMENTS = /\{#[\s\S]*?#\}|<!--[\s\S]*?-->/g;
const TWIG_COMMENT = /\{#[\s\S]*?#\}/g;
const TWIG_BLOCK = /\{%-?\s*block\s+([A-Za-z0-9_]+)\s*-?%\}/g;
const TWIG_TAG = /\{%-?\s*(?:block\s+[A-Za-z0-9_]+|endblock(?:\s+([A-Za-z0-9_]+))?)\s*-?%\}/g;
const SHARED_NAME_MESSAGE = 'Block name is used by several core components. Check which one you override.';
const OPEN_TPL = '<template>';

const overrideCache = new WeakMap();
const ownComponentCache = new WeakMap();
const aliasCache = new WeakMap();

const escapeRegExp = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const physicalFilename = (context) => context.physicalFilename ?? context.filename ?? '';
const isTwigFile = (context) => /\.twig$/.test(physicalFilename(context));
const todoTag = (id, version = '6.8') => `${TODO_PREFIX}(${version}, ${id})`;
const lineStartIndex = (text, index) => text.lastIndexOf('\n', index - 1) + 1;
const indentationAt = (text, start) => /^[ \t]*/.exec(text.slice(start))[0];
const lineIndentation = (text, index) => indentationAt(text, lineStartIndex(text, index));
const locOf = (sourceCode, node) => ({
    start: sourceCode.getLocFromIndex(node.range[0]),
    end: sourceCode.getLocFromIndex(node.range[1]),
});

// --- All-or-nothing conversion guard ---

class Unconvertible extends Error {}

function fail(reason) {
    throw new Unconvertible(reason);
}

function attempt(convert) {
    try {
        return { result: convert(), reason: null };
    } catch (error) {
        if (!(error instanceof Unconvertible)) throw error;
        return { result: null, reason: error.message };
    }
}

// --- AST & component helpers ---

function walk(root, visit) {
    const stack = [root];
    while (stack.length > 0) {
        const node = stack.pop();
        if (!node || typeof node.type !== 'string') continue;
        visit(node);
        for (const key of Object.keys(node)) {
            if (key === 'parent' || key === 'tokens' || key === 'comments' || key === 'templateBody') continue;
            const value = node[key];
            if (Array.isArray(value)) {
                for (let i = value.length - 1; i >= 0; i -= 1) stack.push(value[i]);
            } else if (value && typeof value.type === 'string') {
                stack.push(value);
            }
        }
    }
}

function stringValue(node) {
    if (!node) return null;
    if (node.type === 'Literal' && typeof node.value === 'string') return node.value;
    if (node.type === 'TemplateLiteral' && node.expressions.length === 0) return node.quasis[0].value.cooked;
    return null;
}

function isComponentFactory(node) {
    if (node.type === 'Identifier') return node.name === 'Component';
    return (
        node.type === 'MemberExpression' &&
        !node.computed &&
        node.object.type === 'Identifier' &&
        node.object.name === 'Shopware' &&
        node.property.type === 'Identifier' &&
        node.property.name === 'Component'
    );
}

function readComponentCall(node) {
    if (node.type !== 'CallExpression' || node.callee.type !== 'MemberExpression' || node.callee.computed) return null;
    const method = node.callee.property.type === 'Identifier' ? node.callee.property.name : null;
    if (!COMPONENT_METHODS.includes(method) || !isComponentFactory(node.callee.object)) return null;

    const [first, second, third] = node.arguments;
    const name = stringValue(first);
    if (method === 'extend') return { method, name, target: stringValue(second), options: third ?? null, call: node };
    if (method === 'wrapComponentConfig') return { method, name: null, target: null, options: first ?? null, call: node };
    return { method, name, target: name, options: second ?? null, call: node };
}

const elementName = (element) =>
    String(element.rawName ?? element.name)
        .replace(/([a-z0-9])([A-Z])/g, '$1-$2')
        .toLowerCase();

function attributeName(attribute) {
    if (!attribute.directive) return attribute.key.rawName ?? attribute.key.name;
    if (attribute.key.name?.name !== 'bind' || attribute.key.argument?.type !== 'VIdentifier') return null;
    return attribute.key.argument.rawName ?? attribute.key.argument.name;
}

const normalizedName = (name) => name.replace(/-/g, '').toLowerCase();

function attributeKey(attribute) {
    const name = attributeName(attribute);
    return name === null ? null : normalizedName(name);
}

function findAttribute(element, name) {
    const key = normalizedName(name);
    return element.startTag.attributes.find((attribute) => attributeKey(attribute) === key);
}

function attributeRemovalRange(sourceCode, attribute) {
    let start = attribute.range[0];
    while (start > 0 && /\s/.test(sourceCode.text[start - 1])) start -= 1;
    return [start, attribute.range[1]];
}

// --- Overrides, members, globals & services ---

function unwrapOptions(node) {
    if (!node) return null;
    if (node.type === 'ObjectExpression') return node;
    if (['TSAsExpression', 'TSSatisfiesExpression', 'TSTypeAssertion'].includes(node.type)) {
        return unwrapOptions(node.expression);
    }
    if (node.type === 'CallExpression' && node.arguments.length === 1) return unwrapOptions(node.arguments[0]);
    return null;
}

function exportDefaultOptions(ast) {
    const decl = ast.body.find((stmt) => stmt.type === 'ExportDefaultDeclaration');
    return decl ? unwrapOptions(decl.declaration) : null;
}

function findOverrides(context) {
    const ast = context.sourceCode.ast;
    if (overrideCache.has(ast)) return overrideCache.get(ast);

    const overrides = [];
    walk(ast, (node) => {
        if (node.type !== 'CallExpression') return;
        const call = readComponentCall(node);
        if (call?.target && (call.method === 'override' || call.method === 'extend')) {
            overrides.push({ target: call.target, options: unwrapOptions(call.options), node, fromFolder: false });
        }
    });

    if (overrides.length === 0) {
        const folder = path.basename(path.dirname(physicalFilename(context)));
        const target = CORE_COMPONENT_NAME.test(folder) ? folder : null;
        const options = target ? exportDefaultOptions(ast) : null;
        if (options) overrides.push({ target, options, node: options, fromFolder: true });
    }

    overrideCache.set(ast, overrides);
    return overrides;
}

function findOwnComponents(context) {
    const ast = context.sourceCode.ast;
    if (ownComponentCache.has(ast)) return ownComponentCache.get(ast);

    const components = [];
    walk(ast, (node) => {
        const call = node.type === 'CallExpression' ? readComponentCall(node) : null;
        const options = call?.method === 'register' ? unwrapOptions(call.options) : null;
        if (options) components.push(options);
    });

    const exported = findOverrides(context).length === 0 ? exportDefaultOptions(ast) : null;
    if (exported) components.push(exported);

    ownComponentCache.set(ast, components);
    return components;
}

function targetAt(context, node) {
    const match = findOverrides(context).find(
        ({ options }) => options && options.range[0] <= node.range[0] && node.range[1] <= options.range[1],
    );
    return match ? match.target : null;
}

const fileTargets = (context) => [...new Set(findOverrides(context).map(({ target }) => target))];

function propertyName(node) {
    if (node?.type !== 'Property' && node?.type !== 'MemberExpression') return null;
    const key = node.type === 'Property' ? node.key : node.property;
    if (!node.computed && key.type === 'Identifier') return key.name;
    return key.type === 'Literal' ? String(key.value) : stringValue(key);
}

function returnedObject(node) {
    if (!node) return null;
    if (node.type === 'ObjectExpression') return node;
    if (node.type !== 'FunctionExpression' && node.type !== 'ArrowFunctionExpression') return null;
    if (node.body.type === 'ObjectExpression') return node.body;
    if (node.body.type !== 'BlockStatement') return null;
    const stmt = node.body.body.find((s) => s.type === 'ReturnStatement' && s.argument?.type === 'ObjectExpression');
    return stmt ? stmt.argument : null;
}

function declaredMembers(options) {
    const members = [];
    for (const property of options.properties) {
        const kind = propertyName(property);
        if (!OPTION_KINDS.includes(kind)) continue;
        const value = kind === 'data' || kind === 'provide' ? returnedObject(property.value) : property.value;
        if (!value) continue;

        if (value.type === 'ArrayExpression') {
            for (const el of value.elements) {
                if (el?.type === 'Literal' && typeof el.value === 'string') members.push({ kind, name: el.value, node: el });
            }
        } else if (value.type === 'ObjectExpression') {
            for (const member of value.properties) {
                const name = propertyName(member);
                if (name) members.push({ kind, name, node: member });
            }
        }
    }
    return members;
}

function thisMemberName(node) {
    if (node.type !== 'MemberExpression' || node.object.type !== 'ThisExpression') return null;
    if (!node.computed && node.property.type === 'Identifier') return node.property.name;
    if (node.computed && node.property.type === 'Literal' && typeof node.property.value === 'string') {
        return node.property.value;
    }
    return null;
}

function destructuredThisMembers(node) {
    if (node.type !== 'VariableDeclarator' || node.init?.type !== 'ThisExpression' || node.id.type !== 'ObjectPattern') {
        return [];
    }
    return node.id.properties
        .map((property) => ({ name: propertyName(property), node: property }))
        .filter(({ name }) => name !== null);
}

const templateMemberReferences = (container) =>
    (container.references ?? []).filter((ref) => !ref.variable).map((ref) => ref.id);

function memberPath(node, aliases) {
    if (node.type === 'Identifier') return aliases.get(node.name) ?? node.name;
    if (node.type === 'ThisExpression') return 'this';
    if (node.type === 'CallExpression') {
        const callee = memberPath(node.callee, aliases);
        const arg = stringValue(node.arguments[0]);
        return (callee === 'Shopware.Service' || callee === 'Service') && arg ? `Service(${arg})` : null;
    }
    if (node.type === 'ChainExpression') return memberPath(node.expression, aliases);
    if (node.type !== 'MemberExpression') return null;
    const obj = memberPath(node.object, aliases);
    if (obj === null) return null;
    if (!node.computed && node.property.type === 'Identifier') return `${obj}.${node.property.name}`;
    const key = stringValue(node.property);
    return key === null ? null : `${obj}.${key}`;
}

function shopwareAliases(ast) {
    if (aliasCache.has(ast)) return aliasCache.get(ast);

    const aliases = new Map();
    walk(ast, (node) => {
        if (node.type !== 'VariableDeclarator' || !node.init) return;
        if (node.init.type === 'Identifier' && node.init.name === 'Shopware' && node.id.type === 'ObjectPattern') {
            for (const prop of node.id.properties) {
                if (prop.type === 'Property' && !prop.computed && prop.key.type === 'Identifier') {
                    const local = prop.value.type === 'Identifier' ? prop.value.name : prop.key.name;
                    aliases.set(local, `Shopware.${prop.key.name}`);
                }
            }
        }
        if (node.id.type === 'Identifier' && node.init.type === 'MemberExpression') {
            const resolved = memberPath(node.init, new Map());
            if (resolved?.startsWith('Shopware.')) aliases.set(node.id.name, resolved);
        }
    });

    aliasCache.set(ast, aliases);
    return aliases;
}

function serviceCall(node, aliases) {
    if (node.type !== 'CallExpression') return null;
    const callee = node.callee.type === 'ChainExpression' ? node.callee.expression : node.callee;
    if (callee.type !== 'MemberExpression') return null;
    const receiver = memberPath(callee.object, aliases);
    const method =
        !callee.computed && callee.property.type === 'Identifier' ? callee.property.name : stringValue(callee.property);
    if (!receiver || !method) return null;
    const service = /^Service\((.+)\)$/.exec(receiver)?.[1] ?? /^(?:this\.)?([A-Za-z_$][\w$]*)$/.exec(receiver)?.[1];
    return service ? { service, method } : null;
}

const isFactoryContainer = (node) =>
    node?.type === 'CallExpression' &&
    propertyName(node.callee) === 'getContainer' &&
    stringValue(node.arguments[0]) === 'factory';

// --- Twig target, interpolation & override template helpers ---

function readScripts(directory) {
    let names;
    try {
        names = fs.readdirSync(directory);
    } catch {
        return [];
    }
    return names
        .filter((name) => SCRIPT_FILE.test(name) && !SPEC_FILE.test(name))
        .sort()
        .flatMap((name) => {
            const file = path.join(directory, name);
            try {
                return [{ file, source: fs.readFileSync(file, 'utf8') }];
            } catch {
                return [];
            }
        });
}

const joinedSources = (dir) => readScripts(dir).map(({ source }) => source).join('\n');
const overrideTargets = (source) =>
    [...source.matchAll(OVERRIDE_CALL)].map((m) => (m[1] === 'extend' && m[5] ? m[5] : m[3]));
const registersComponent = (source) => /Component\s*\.\s*register\(/.test(source);
const templateNames = (filename) => [
    path.basename(filename).replace(/(\.html)?\.twig$/, ''),
    path.basename(path.dirname(filename)),
];
const coreComponentNames = (filename) => templateNames(filename).filter((name) => CORE_COMPONENT_NAME.test(name));

function templateOwner(context) {
    const filename = physicalFilename(context);
    const directory = path.dirname(filename);
    const siblings = joinedSources(directory);
    const names = templateNames(filename);
    const targets = new Set(overrideTargets(siblings));
    if (targets.size === 0) coreComponentNames(filename).forEach((name) => targets.add(name));

    const ownComponent =
        !/Component\s*\.\s*(override|extend)\(/.test(siblings) &&
        (registersComponent(siblings) ||
            [...joinedSources(path.dirname(directory)).matchAll(REGISTER_CALL_RE)].some((m) => names.includes(m[2])));

    return { targets: [...targets], ownComponent };
}

const twigTargets = (context) => templateOwner(context).targets;
const targetsOfTemplate = (context) => (isTwigFile(context) ? twigTargets(context) : fileTargets(context));

function importingScripts(context) {
    const filename = physicalFilename(context);
    const pattern = new RegExp(`(['"\`])\\./${escapeRegExp(path.basename(filename))}\\1`);
    return readScripts(path.dirname(filename)).filter(({ source }) => pattern.test(source));
}

function templateTargets(context) {
    const scripts = importingScripts(context);
    if (scripts.length === 0) return twigTargets(context);

    const names = coreComponentNames(physicalFilename(context));
    const targets = new Set();
    for (const { source } of scripts) {
        const calls = overrideTargets(source);
        if (calls.length > 0) calls.forEach((t) => targets.add(t));
        else if (!registersComponent(source)) names.forEach((n) => targets.add(n));
    }
    return [...targets];
}

function scriptsDeclare(scripts, name) {
    const escaped = escapeRegExp(name);
    const method = new RegExp(`(?:^|[\\s,{])(?:async\\s+)?${escaped}\\s*\\([^)]*\\)\\s*\\{`, 'm');
    const property = new RegExp(`(?:^|[\\s,{])['"]?${escaped}['"]?\\s*:`, 'm');
    return scripts.some(({ source }) => method.test(source) || property.test(source));
}

function overrideTemplateText(context, options) {
    const prop = options.properties.find(
        (p) => p.type === 'Property' && !p.computed && p.key.type === 'Identifier' && p.key.name === 'template',
    );
    if (!prop) return null;
    const val = prop.value;
    if (val.type === 'Literal' && typeof val.value === 'string') return val.value;
    if (val.type === 'TemplateLiteral') return val.quasis.map((q) => q.value.cooked ?? '').join('');
    if (val.type !== 'Identifier') return null;

    const decl = context.sourceCode.ast.body.find(
        (s) =>
            s.type === 'ImportDeclaration' &&
            s.specifiers.some((sp) => sp.type === 'ImportDefaultSpecifier' && sp.local.name === val.name),
    );
    const source = decl?.source.value;
    if (typeof source !== 'string' || !source.startsWith('.') || !/\.(twig|html)$/.test(source)) return null;
    try {
        return fs.readFileSync(path.resolve(path.dirname(physicalFilename(context)), source), 'utf8');
    } catch {
        return null;
    }
}

const templateReads = (text, name) =>
    new RegExp(`(?<![\\w$.])${escapeRegExp(name)}\\b`).test(text.replace(TEMPLATE_COMMENTS, ''));

function appendMember(sourceCode, object, memberLines, { blankLine = false } = {}) {
    const text = sourceCode.text;
    const objectIndent = lineIndentation(text, object.range[0]);
    const last = object.properties[object.properties.length - 1];

    if (!last) {
        const unit = '    ';
        const lines = memberLines(unit).map((l, i) => (i === 0 || l === '' ? l : `${objectIndent}${unit}${l}`));
        return (fixer) => fixer.replaceText(object, `{\n${objectIndent}${unit}${lines.join('\n')},\n${objectIndent}}`);
    }

    const memberIndent = lineIndentation(text, last.range[0]);
    const unit = memberIndent.length > objectIndent.length ? memberIndent.slice(objectIndent.length) : '    ';
    const lines = memberLines(unit).map((l, i) => (i === 0 || l === '' ? l : `${memberIndent}${l}`));
    const comma = sourceCode.getTokenAfter(last);
    const hasComma = comma?.value === ',' && comma.range[1] <= object.range[1];
    let pos = hasComma ? comma.range[1] : last.range[1];
    const lineEnd = text.indexOf('\n', pos);
    if (hasComma && lineEnd !== -1 && /^\s*\/\/.*$/.test(text.slice(pos, lineEnd))) pos = lineEnd;

    const member = `${blankLine ? '\n' : ''}\n${memberIndent}${lines.join('\n')}`;
    return (fixer) => fixer.insertTextAfterRange([pos, pos], hasComma ? `${member},` : `,${member}`);
}

function twigInterpolations(sourceCode, textNode) {
    const text = sourceCode.text.slice(textNode.range[0], textNode.range[1]);
    if (!text.includes('{{')) return [];

    // Blank Twig comments while preserving offsets.
    const masked = text.replace(TWIG_COMMENT, (c) => c.replace(/[^\n]/g, ' '));
    let templateBody;
    try {
        templateBody = vueParser.parseForESLint(`${OPEN_TPL}${masked}</template>`, {
            filePath: 'interpolation.vue',
            ecmaVersion: 2022,
            sourceType: 'module',
        }).ast.templateBody;
    } catch {
        return [];
    }

    const delta = textNode.range[0] - OPEN_TPL.length;
    const locals = new Set();
    for (let cur = textNode; cur; cur = cur.parent) {
        (cur.variables ?? []).forEach((v) => locals.add(v.id.name));
    }

    return (templateBody?.children ?? [])
        .filter((child) => child.type === 'VExpressionContainer' && child.expression)
        .map((container) => {
            walk(container, (node) => {
                node.range = [node.range[0] + delta, node.range[1] + delta];
            });
            return {
                container,
                expression: container.expression,
                references: container.references
                    .filter((ref) => !ref.variable && !locals.has(ref.id.name))
                    .map((ref) => ref.id),
            };
        });
}

function defineStringVisitors(context, handle) {
    const sourceCode = context.sourceCode;
    const visit = (scope) => (node) => {
        if ((node.type === 'Literal' && typeof node.value === 'string') || node.type === 'TemplateElement') {
            handle(node, node.type === 'TemplateElement' ? (node.value.cooked ?? '') : node.value, scope);
        }
    };
    const scriptVisitors = { Literal: visit('script'), TemplateElement: visit('script') };
    if (!sourceCode.parserServices?.defineTemplateBodyVisitor) return scriptVisitors;

    const templateVisitors = {
        Literal: visit('template'),
        TemplateElement: visit('template'),
        VLiteral(node) {
            if (node.parent.type === 'VAttribute' && !node.parent.directive) handle(node, node.value, 'template');
        },
        ...(isTwigFile(context)
            ? {
                  VText(node) {
                      twigInterpolations(sourceCode, node).forEach(({ expression }) => walk(expression, visit('template')));
                  },
              }
            : {}),
    };
    return sourceCode.parserServices.defineTemplateBodyVisitor(templateVisitors, scriptVisitors);
}

// --- TODO comment reporting ---

function templateLineStart(sourceCode, index) {
    const tags = [];
    walk(sourceCode.ast.templateBody, (node) => {
        if (node.type === 'VStartTag' || node.type === 'VEndTag') tags.push(node.range);
    });
    const tagAround = (pos) => tags.find(([start, end]) => start < pos && pos < end);
    let lineStart = lineStartIndex(sourceCode.text, index);
    for (let tag = tagAround(lineStart); tag; tag = tagAround(lineStart)) {
        lineStart = lineStartIndex(sourceCode.text, tag[0]);
    }
    return lineStart;
}

function commentLinesAbove(text, index) {
    const lines = [];
    let lineStart = lineStartIndex(text, index);
    while (lineStart > 0) {
        const prev = lineStartIndex(text, lineStart - 1);
        const line = text.slice(prev, lineStart - 1).trim();
        if (!/^(\/\/|\{#|<!--|\/\*|\*)/.test(line)) break;
        lines.push(line);
        lineStart = prev;
    }
    return lines;
}

function wrapComment(syntax, text) {
    if (syntax === 'script') return `// ${text.replace(LINE_TERMINATORS, ' ')}`;
    if (syntax === 'twig') return `{# ${text.replace(/#\}/g, '# }')} #}`;
    return `<!-- ${text.replace(/--/g, '- -')} -->`;
}

function splitsScriptToken(sourceCode, lineStart) {
    if (lineStart === 0 || typeof sourceCode.getNodeByRangeIndex !== 'function') return false;
    const node = sourceCode.getNodeByRangeIndex(lineStart);
    if (node && ['TemplateLiteral', 'TemplateElement', 'Literal'].includes(node.type) && node.range[0] < lineStart) {
        return true;
    }
    return sourceCode.getAllComments().some((c) => c.range[0] < lineStart && c.range[1] > lineStart);
}

function reportTodo(context, { id, message, range, scope, version = '6.8', seen }) {
    const sourceCode = context.sourceCode;
    const text = sourceCode.text;
    const lineStart = scope === 'template' ? templateLineStart(sourceCode, range[0]) : lineStartIndex(text, range[0]);
    const comment = `${todoTag(id, version)}: ${message}`.replace(LINE_TERMINATORS, ' ');
    const loc = { start: sourceCode.getLocFromIndex(range[0]), end: sourceCode.getLocFromIndex(range[1]) };
    const key = `${lineStart}:${message}`;

    if (seen) {
        if (seen.has(key)) return;
        seen.add(key);
    }

    const alreadyMarked = commentLinesAbove(text, lineStart).some((line) => line.includes(comment));
    if (alreadyMarked || (scope === 'script' && splitsScriptToken(sourceCode, lineStart))) {
        context.report({ loc, message });
        return;
    }

    const syntax = scope === 'template' ? (isTwigFile(context) ? 'twig' : 'vue') : 'script';
    const line = `${indentationAt(text, lineStart)}${wrapComment(syntax, comment)}\n`;
    context.report({ loc, message, fix: (fixer) => fixer.insertTextBeforeRange([lineStart, lineStart], line) });
}

// --- Twig block override helpers ---

function indexByName(entries) {
    const index = new Map();
    for (const entry of entries) index.set(entry.name, [...(index.get(entry.name) ?? []), entry]);
    return index;
}

function findBlocks(text) {
    return [...text.matchAll(TWIG_BLOCK)].map((match) => {
        const nameStart = match.index + match[0].indexOf(match[1], match[0].indexOf('block') + 5);
        return {
            name: match[1],
            range: [match.index, match.index + match[0].length],
            nameRange: [nameStart, nameStart + match[1].length],
        };
    });
}

const commentRanges = (text) => [...text.matchAll(TWIG_COMMENT)].map((m) => [m.index, m.index + m[0].length]);
const isInside = (ranges, index) => ranges.some(([start, end]) => index >= start && index < end);

function namedEndBlockRange(text, from, comments) {
    let depth = 0;
    const tag = new RegExp(TWIG_TAG.source, 'g');
    tag.lastIndex = from;

    for (let match = tag.exec(text); match; match = tag.exec(text)) {
        if (isInside(comments, match.index)) continue;
        if (!/^\{%-?\s*endblock/.test(match[0])) {
            depth += 1;
            continue;
        }
        if (depth > 0) {
            depth -= 1;
            continue;
        }
        if (!match[1]) return null;
        const start = match.index + match[0].lastIndexOf(match[1]);
        return [start, start + match[1].length];
    }
    return null;
}

function forEachBlockOverride(context, entriesByName, onOverride, { reportSharedName = () => true } = {}) {
    if (!isTwigFile(context)) return;

    const text = context.sourceCode.text;
    const comments = commentRanges(text);
    const blocks = findBlocks(text).filter((b) => !isInside(comments, b.range[0]));
    const file = { text, comments, names: new Set(blocks.map((b) => b.name)) };
    let targets = null;

    for (const block of blocks) {
        const entries = entriesByName.get(block.name);
        if (!entries) continue;

        if (targets === null) {
            const owner = templateOwner(context);
            if (owner.ownComponent) return;
            targets = owner.targets;
        }

        const matching = entries.find((e) => e.components.some((c) => targets.includes(c)));
        const entry = matching ?? (entries.length === 1 && !entries[0].shared ? entries[0] : targets.length === 0 ? 'unknown' : null);

        if (entry === 'unknown') {
            if (reportSharedName(block.name)) {
                context.report({
                    loc: {
                        start: context.sourceCode.getLocFromIndex(block.range[0]),
                        end: context.sourceCode.getLocFromIndex(block.range[1]),
                    },
                    message: SHARED_NAME_MESSAGE,
                });
            }
            continue;
        }
        if (entry) onOverride(block, entry, file);
    }
}

function removalMessage({ name, component, shared, why = '', replacement, flag }) {
    const subject = `Block ${name}${shared ? ` of ${component}` : ''} is removed${why}`;
    const note = flag ? ` (renders with the v6.8.0.0 flag from ${flag})` : '';
    const target = typeof replacement === 'string' ? { use: replacement } : replacement;
    if (!target) return `${subject} without replacement.`;
    if (target.extend) return `${subject} without replacement. Extend ${target.extend} instead.`;
    if (target.tab) return `${subject}. Add the tab to the ${target.tab} computed instead${note}.`;
    if (target.hint) return `${subject}. ${target.hint}`;
    return `${subject}. Override ${target.use}${target.in ? ` in ${target.in}` : ''} instead${note}.`;
}

module.exports = {
    TODO_PREFIX,
    todoTag,
    isTwigFile,
    wrapComment,
    lineIndentation,
    reportTodo,
    fail,
    attempt,
    walk,
    stringValue,
    readComponentCall,
    elementName,
    attributeName,
    normalizedName,
    attributeKey,
    findAttribute,
    attributeRemovalRange,
    unwrapOptions,
    findOverrides,
    findOwnComponents,
    targetAt,
    fileTargets,
    propertyName,
    returnedObject,
    declaredMembers,
    thisMemberName,
    destructuredThisMembers,
    templateMemberReferences,
    shopwareAliases,
    memberPath,
    serviceCall,
    isFactoryContainer,
    templateOwner,
    twigTargets,
    targetsOfTemplate,
    importingScripts,
    templateTargets,
    scriptsDeclare,
    overrideTemplateText,
    templateReads,
    appendMember,
    twigInterpolations,
    locOf,
    defineStringVisitors,
    findBlocks,
    indexByName,
    forEachBlockOverride,
    namedEndBlockRange,
    removalMessage,
};
