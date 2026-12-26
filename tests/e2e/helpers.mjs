/**
 * Shared helpers for Windrose Anchors' Playwright tests, run on a WordPress multisite test network with WP-CLI.
 * Environment: WINDROSE_E2E_HOST (the network's host), WINDROSE_E2E_USER (the login name of the network
 * administrator whose stored login the Playwright configuration uses), WINDROSE_E2E_WP_PATH (WordPress's folder, for
 * WP-CLI; without it WP-CLI looks from the current folder) and WINDROSE_E2E_DATA (the data folder of the WordPress
 * test library, for the test media files).
 */
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect } from '@playwright/test';

export const HOST = process.env.WINDROSE_E2E_HOST ?? 'localhost';
export const USER = process.env.WINDROSE_E2E_USER ?? 'admin';

const WP_PATH = process.env.WINDROSE_E2E_WP_PATH ?? '';

/** WP-CLI's `--path`: WordPress's folder when WINDROSE_E2E_WP_PATH names it; without it WP-CLI looks from the current folder. */
export const WP_CLI_PATH = WP_PATH ? [ `--path=${ WP_PATH }` ] : [];

let wpFolder = WP_PATH;

/** The uploads folder of a site (not the main site), in WordPress's folder: WINDROSE_E2E_WP_PATH, else the one WP-CLI finds. */
export function siteUploads( id ) {
	if ( ! wpFolder ) {
		wpFolder = execFileSync( 'wp', [ 'eval', 'echo ABSPATH;', `--url=https://${ HOST }` ], {
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		} ).trim();
	}
	if ( ! wpFolder ) {
		throw new Error( 'WordPress\'s folder is not known: set WINDROSE_E2E_WP_PATH.' );
	}
	return `${ wpFolder.replace( /\/+$/, '' ) }/wp-content/uploads/sites/${ id }`;
}

/** A file of the WordPress test library's data folder (`tests/phpunit/data` of wordpress-develop), which WINDROSE_E2E_DATA names. */
export function testData( file ) {
	const folder = process.env.WINDROSE_E2E_DATA ?? '';
	if ( ! folder ) {
		throw new Error( 'Set WINDROSE_E2E_DATA to the data folder of the WordPress test library (tests/phpunit/data of wordpress-develop).' );
	}
	return `${ folder.replace( /\/+$/, '' ) }/${ file }`;
}

/** Runs WP-CLI on the test network. */
export function wp( ...args ) {
	return execFileSync( 'wp', [ ...args, ...WP_CLI_PATH, `--url=https://${ HOST }` ], {
		encoding: 'utf8',
	} ).trim();
}

/** Records every browser request to another host. */
export function recordExternal( page ) {
	const external = [];
	page.on( 'request', ( request ) => {
		const url = new URL( request.url() );
		if ( url.protocol.startsWith( 'http' ) && url.hostname !== HOST ) {
			external.push( `${ url.hostname }${ url.pathname }` );
		}
	} );
	return external;
}

/** WCAG 2.2 AA checks (axe) on part of the page. */
export async function expectAccessible( page, selector ) {
	const results = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ] )
		.analyze();
	const violations = results.violations;
	expect( violations.map( ( v ) => `${ v.id }: ${ v.nodes.map( ( n ) => n.target ).join( ', ' ) }` ) ).toEqual( [] );
}

const HUB_OPTIONS = [ 'windrose_anchors_hubs', 'windrose_anchors_site_hubs', 'windrose_anchors_follow_groups' ];

/** WP-CLI on the main site, quietly; null when it fails (for example an option that does not exist). */
function quietWp( ...args ) {
	try {
		return execFileSync( 'wp', [ ...args, ...WP_CLI_PATH, `--url=https://${ HOST }` ], {
			encoding: 'utf8',
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		} ).trim();
	} catch {
		return null;
	}
}

/**
 * Puts the default media hub setup in place for a test file (the main site is the only hub and the hub of every site)
 * and returns a function that puts the test network's own setup back.
 */
export function defaultHubs() {
	const saved = {};
	for ( const option of HUB_OPTIONS ) {
		saved[ option ] = quietWp( 'site', 'option', 'get', option, '--format=json' );
		quietWp( 'site', 'option', 'delete', option );
	}
	return () => {
		for ( const option of HUB_OPTIONS ) {
			quietWp( 'site', 'option', 'delete', option );
			if ( null !== saved[ option ] ) {
				quietWp( 'site', 'option', 'update', option, saved[ option ], '--format=json' );
			}
		}
	};
}
