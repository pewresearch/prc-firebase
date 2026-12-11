/**
 * Jest configuration for prc-firebase unit tests.
 * Unit tests live under monorepo root tests/prc-firebase/unit/.
 */
const path = require('path');

const unitRoot = path.resolve(__dirname, '../../tests/prc-firebase/unit');

module.exports = {
	...require('@wordpress/scripts/config/jest-unit.config'),
	rootDir: __dirname,
	roots: [unitRoot],
	// Unit tests live outside the plugin; npm may nest `firebase` under it.
	modulePaths: [path.resolve(__dirname, 'node_modules')],
	testMatch: ['**/*.test.js'],
};
