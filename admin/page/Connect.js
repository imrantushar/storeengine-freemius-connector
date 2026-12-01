import React, { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Field, Input, Checkbox } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice, SectionHeader, STATUS_META } from './parts';

const APPLY_STATUSES = [ 'active', 'trial', 'past_due', 'cancelled', 'expired', 'lifetime', 'non_renewing' ];

const secretHelp = ( has, hint, fallback ) =>
	has
		? sprintf(
				/* translators: %s: masked secret. */
				__( 'Saved (%s). Leave empty to keep it.', 'storeengine-freemius-connector' ),
				hint
		  )
		: fallback;

const Connect = ( { onSaved } ) => {
	const [ settings, setSettings ] = useState( null );
	const [ form, setForm ] = useState( null );
	const [ showAdvanced, setShowAdvanced ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	const load = ( s ) => {
		setSettings( s );
		setForm( {
			store_id: s.store_id || '',
			public_key: s.public_key || '',
			secret_key: '',
			product_ids: s.product_ids || [],
			manual_ids: '',
			api_token: '',
			webhook_secret: '',
			portal_url: s.portal_url || '',
			apply_statuses: s.apply_statuses || [],
		} );
		if ( s.has_api_token || s.has_webhook_secret ) {
			setShowAdvanced( true );
		}
	};

	useEffect( () => {
		api.settings()
			.then( load )
			.catch( ( e ) => setNotice( { type: 'error', text: errorMessage( e ) } ) );
	}, [] );

	const set = ( key, value ) => setForm( ( f ) => ( { ...f, [ key ]: value } ) );

	const payload = () => {
		const manual = form.manual_ids.split( /[\s,]+/ ).map( Number ).filter( Boolean );
		return {
			...form,
			product_ids: [ ...new Set( [ ...form.product_ids, ...manual ] ) ],
		};
	};

	// Save, then test: listing the store's products is the connection check.
	const saveAndTest = async () => {
		setSaving( true );
		setNotice( null );
		try {
			load( await api.saveSettings( payload() ) );
			const res = await api.test();
			load( res.settings );
			const names = ( res.checked || [] ).map( ( p ) => `${ p.title } (#${ p.id })` ).join( ', ' );
			setNotice( {
				type: 'success',
				text:
					'store' === res.scope
						? sprintf(
								/* translators: 1: number of products, 2: selected product names. */
								__( 'Connected to your Freemius store: %1$d product(s) found. %2$s', 'storeengine-freemius-connector' ),
								res.products.length,
								names
									? sprintf(
											/* translators: %s: product names. */
											__( 'Migrating: %s.', 'storeengine-freemius-connector' ),
											names
									  )
									: __( 'Now pick the product(s) to migrate below and save again.', 'storeengine-freemius-connector' )
						  )
						: sprintf(
								/* translators: %s: product names. */
								__( 'Connected with the product API token: %s', 'storeengine-freemius-connector' ),
								names
						  ),
			} );
			onSaved?.();
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setSaving( false );
	};

	if ( ! settings || ! form ) {
		return (
			<div className="text-sm text-se-subtitle">
				{ notice ? <InlineNotice type="error">{ notice.text }</InlineNotice> : __( 'Loading…', 'storeengine-freemius-connector' ) }
			</div>
		);
	}

	const toggleProduct = ( id, on ) =>
		set( 'product_ids', on ? [ ...new Set( [ ...form.product_ids, id ] ) ] : form.product_ids.filter( ( p ) => p !== id ) );

	const toggleStatus = ( status, on ) =>
		set( 'apply_statuses', on ? [ ...new Set( [ ...form.apply_statuses, status ] ) ] : form.apply_statuses.filter( ( s ) => s !== status ) );

	// Products picked earlier that the store list doesn't show (e.g. typed by hand).
	const listed = settings.products.map( ( p ) => p.id );
	const extra = form.product_ids.filter( ( id ) => ! listed.includes( id ) );

	return (
		<div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
			<Card className="xl:col-span-2">
				<SectionHeader
					title={ __( 'Freemius store', 'storeengine-freemius-connector' ) }
					description={ __(
						'Read-only access to your Freemius store. Find the store ID, public key and secret key in the Freemius dashboard under your store’s Settings → Keys.',
						'storeengine-freemius-connector'
					) }
				/>
				<div className="flex flex-col gap-4">
					<div className="grid grid-cols-1 gap-4 md:grid-cols-3">
						<Field label={ __( 'Store ID', 'storeengine-freemius-connector' ) }>
							<Input inputMode="numeric" value={ form.store_id } placeholder="12345" onChange={ ( e ) => set( 'store_id', e.target.value.replace( /\D/g, '' ) ) } />
						</Field>
						<Field label={ __( 'Public key', 'storeengine-freemius-connector' ) }>
							<Input value={ form.public_key } placeholder="pk_…" autoComplete="off" onChange={ ( e ) => set( 'public_key', e.target.value.trim() ) } />
						</Field>
						<Field label={ __( 'Secret key', 'storeengine-freemius-connector' ) } help={ secretHelp( settings.has_secret_key, settings.secret_key_hint, '' ) }>
							<Input type="password" value={ form.secret_key } placeholder="sk_…" autoComplete="off" onChange={ ( e ) => set( 'secret_key', e.target.value.trim() ) } />
						</Field>
					</div>

					<Field
						label={ __( 'Products to migrate', 'storeengine-freemius-connector' ) }
						help={
							settings.products.length
								? __( 'Products found in your Freemius store.', 'storeengine-freemius-connector' )
								: __( 'Save & connect first — your store’s products will appear here.', 'storeengine-freemius-connector' )
						}
					>
						{ settings.products.length > 0 && (
							<div className="flex flex-col gap-2 rounded-se border border-se-border p-3">
								{ settings.products.map( ( p ) => (
									<Checkbox
										key={ p.id }
										label={ `${ p.title || p.slug } (#${ p.id })` }
										checked={ form.product_ids.includes( p.id ) }
										onChange={ ( on ) => toggleProduct( p.id, on ) }
									/>
								) ) }
								{ extra.map( ( id ) => (
									<Checkbox key={ id } label={ `#${ id }` } checked onChange={ ( on ) => toggleProduct( id, on ) } />
								) ) }
							</div>
						) }
					</Field>

					<Field
						label={ __( 'Customer billing portal', 'storeengine-freemius-connector' ) }
						help={ __( 'Shown to Freemius-billed customers as “Manage billing” in My Account, instead of StoreEngine’s cancel / change card buttons.', 'storeengine-freemius-connector' ) }
					>
						<Input value={ form.portal_url } onChange={ ( e ) => set( 'portal_url', e.target.value ) } />
					</Field>

					<Field
						label={ __( 'Create in StoreEngine for these statuses', 'storeengine-freemius-connector' ) }
						help={ __( 'Every customer is always fetched and listed. This only limits which purchases the import creates subscriptions and licenses for.', 'storeengine-freemius-connector' ) }
					>
						<div className="flex flex-wrap gap-x-5 gap-y-2">
							{ APPLY_STATUSES.map( ( s ) => (
								<Checkbox key={ s } label={ STATUS_META[ s ].label } checked={ form.apply_statuses.includes( s ) } onChange={ ( on ) => toggleStatus( s, on ) } />
							) ) }
						</div>
					</Field>

					<div>
						<button
							type="button"
							className="cursor-pointer border-0 bg-transparent p-0 text-sm text-se-primary hover:underline"
							aria-expanded={ showAdvanced }
							onClick={ () => setShowAdvanced( ( v ) => ! v ) }
						>
							{ showAdvanced ? '▾ ' : '▸ ' }
							{ __( 'Advanced', 'storeengine-freemius-connector' ) }
						</button>
						{ showAdvanced && (
							<div className="mt-3 grid grid-cols-1 gap-4 rounded-se border border-se-border bg-se-bg p-4 md:grid-cols-2">
								<Field
									label={ __( 'Product API token (fallback)', 'storeengine-freemius-connector' ) }
									help={ secretHelp( settings.has_api_token, settings.api_token_hint, __( 'Only used when no store keys are set.', 'storeengine-freemius-connector' ) ) }
								>
									<Input type="password" autoComplete="off" value={ form.api_token } onChange={ ( e ) => set( 'api_token', e.target.value.trim() ) } />
								</Field>
								<Field
									label={ __( 'Product ID(s) by hand', 'storeengine-freemius-connector' ) }
									help={ __( 'For the token fallback, or a product the store list does not show. Comma-separated.', 'storeengine-freemius-connector' ) }
								>
									<Input value={ form.manual_ids } placeholder="12345, 67890" onChange={ ( e ) => set( 'manual_ids', e.target.value ) } />
								</Field>
								<Field
									label={ __( 'Webhook secret', 'storeengine-freemius-connector' ) }
									help={ secretHelp(
										settings.has_webhook_secret,
										settings.webhook_secret_hint,
										__( 'Freemius signs webhooks with the product’s secret key. Only needed if your store list does not include it.', 'storeengine-freemius-connector' )
									) }
								>
									<Input type="password" autoComplete="off" value={ form.webhook_secret } onChange={ ( e ) => set( 'webhook_secret', e.target.value.trim() ) } />
								</Field>
							</div>
						) }
					</div>

					<InlineNotice type={ notice?.type } onClose={ () => setNotice( null ) }>
						{ notice?.text }
					</InlineNotice>

					<div className="flex gap-2">
						<Button isLoading={ saving } onClick={ saveAndTest }>
							{ settings.has_secret_key ? __( 'Save & test connection', 'storeengine-freemius-connector' ) : __( 'Save & connect', 'storeengine-freemius-connector' ) }
						</Button>
					</div>
				</div>
			</Card>

			<Card>
				<SectionHeader
					title={ __( 'Webhook', 'storeengine-freemius-connector' ) }
					description={ __(
						'Add this URL in Freemius → Product → Integrations → Webhooks and select all subscription, payment and license events. Renewals and cancellations then reach StoreEngine within seconds; a daily sync catches anything missed.',
						'storeengine-freemius-connector'
					) }
				/>
				<div className="flex items-center gap-2">
					<code className="block flex-1 overflow-x-auto whitespace-nowrap rounded-se border border-se-border bg-se-bg px-3 py-2 text-xs">{ settings.webhook_url }</code>
					<Button preset="outline" size="sm" onClick={ () => window.navigator.clipboard?.writeText( settings.webhook_url ) }>
						{ __( 'Copy', 'storeengine-freemius-connector' ) }
					</Button>
				</div>
			</Card>
		</div>
	);
};

export default Connect;
