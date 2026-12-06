const defaultConfig = require( '@wordpress/scripts/config/jest-unit.config' );

module.exports = {
	...defaultConfig,
	roots: [ '<rootDir>/assets/src', '<rootDir>/tests/js' ],
	testMatch: [ '**/?(*.)+(spec|test).[jt]s?(x)' ],
};
