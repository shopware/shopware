#!/usr/bin/env node
/**
 * @sw-package framework
 */

'use strict';

require('../lib/cli')
    .main(process.argv.slice(2))
    .then((exitCode) => {
        process.exitCode = exitCode;
    });
