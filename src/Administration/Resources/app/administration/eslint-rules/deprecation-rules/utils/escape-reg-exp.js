/**
 * @sw-package framework
 */

/**
 * `text` as a pattern that matches exactly this text.
 */
function escapeRegExp(text) {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

module.exports = {
    escapeRegExp,
};
