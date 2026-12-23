#!/usr/bin/env node
/**
 * @sw-package framework
 */

const { main } = require('../lib/cli');

main(process.argv.slice(2)).then(
    (exitCode) => {
        process.exitCode = exitCode;
    },
    (error) => {
        console.error(error);
        process.exitCode = 1;
    },
);
