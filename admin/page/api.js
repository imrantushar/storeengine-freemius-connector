import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const BASE = '/storeengine-freemius-connector/v1';

const get = ( path, query = {} ) =>
	apiFetch( { path: addQueryArgs( BASE + path, query ) } );
const post = ( path, data = {} ) =>
	apiFetch( { path: BASE + path, method: 'POST', data } );

export const api = {
	settings: () => get( '/settings' ),
	saveSettings: ( data ) => post( '/settings', data ),
	test: () => post( '/test' ),
	status: () => get( '/status' ),
	tick: () => post( '/tick' ),
	activateAddons: () => post( '/addons/activate' ),
	startFetch: () => post( '/fetch' ),
	cancelFetch: () => post( '/fetch/cancel' ),
	map: () => get( '/map' ),
	saveMap: ( items ) => post( '/map', { items } ),
	suggest: ( productId, planId ) =>
		get( '/map/suggest', { product_id: productId, fs_plan_id: planId } ),
	products: ( search = '', include = 0 ) =>
		get( '/products', { search, include: include || undefined } ),
	prices: ( productId ) => get( `/products/${ productId }/prices` ),
	records: ( query ) => get( '/records', query ),
	apply: ( body ) => post( '/records/apply', body ),
	applyOne: ( id ) => post( `/records/${ id }/apply` ),
	syncOne: ( id ) => post( `/records/${ id }/sync` ),
	gemcrm: ( body ) => post( '/records/gemcrm', body ),
	startReview: () => post( '/review' ),
	reviewItems: ( query ) => get( '/review/items', query ),
	startImport: ( body ) => post( '/import', body ),
	cancelImport: () => post( '/import/cancel' ),
	affiliatesImport: ( token, chunk ) =>
		post( '/affiliates/import', { token, chunk } ),
	affiliatesUpload: ( file ) => {
		const body = new window.FormData();
		body.append( 'file', file );
		return apiFetch( { path: BASE + '/affiliates/upload', method: 'POST', body } );
	},
};

export const errorMessage = ( e ) =>
	( e && ( e.message || e.code ) ) || String( e );
