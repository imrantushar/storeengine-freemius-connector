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

const Connect = ( { onSaved, onConnected } ) => {
	const [ settings, setSettings ] = useState( null );
	const [ form, setForm ] = useState( null );
	const [ showAdvanced, setShowAdvanced ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	const load = ( s ) => {
		setSettings( s );
		setForm( {
			developer_id: s.developer_id || '',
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

	// One button: save, connect (list products + check the selected ones),
	// and move on to Fetch as soon as there is something to fetch.
	const saveAndConnect = async () => {
		setSaving( true );
		setNotice( null );
		try {
			load( await api.saveSettings( payload() ) );
			const res = await api.test();
			load( res.settings );
			onSaved?.();

			if ( res.ready ) {
				setNotice( {
					type: 'success',
					text: sprintf(
						/* translators: %s: product names. */
						__( 'Connected. Migrating %s — opening Fetch…', 'storeengine-freemius-connector' ),
						res.checked.map( ( p ) => p.title ).join( ', ' )
					),
				} );
				setTimeout( () => onConnected?.(), 900 );
			} else {
				setNotice( {
					type: 'info',
					text: sprintf(
						/* translators: %d: number of products. */
						__( 'Connected — %d product(s) found. Tick the product(s) to migrate, then click “Save & continue”.', 'storeengine-freemius-connector' ),
						res.products.length
					),
				} );
			}
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
			// Store keys were entered: pre-fill the real developer ID and
			// clear the store keys so the right ones go in.
			if ( 'freemius_store_keys' === e?.code && e?.data?.developer_id ) {
				setForm( ( f ) => ( { ...f, developer_id: String( e.data.developer_id ), public_key: '', secret_key: '' } ) );
				// The saved secret is the store's — don't offer to keep it.
				setSettings( ( prev ) => ( { ...prev, has_secret_key: false, secret_key_hint: '' } ) );
			}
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
		<div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-3">
			<Card className="xl:col-span-2">
				<SectionHeader
					title={ __( 'Freemius account', 'storeengine-freemius-connector' ) }
					description={ __(
						'Read-only access with your Freemius developer keys: Freemius dashboard → My Profile → Keys (ID, public key, secret key). One set of keys reads all your products.',
						'storeengine-freemius-connector'
					) }
				/>
				<div className="flex flex-col gap-4">
					{ settings.legacy_store_keys && (
						<InlineNotice type="warning">
							{ __( 'Store keys only let Freemius list your products — they can’t read customers, subscriptions or payments. Enter your developer keys instead.', 'storeengine-freemius-connector' ) }
						</InlineNotice>
					) }
					<div className="grid grid-cols-1 gap-4 md:grid-cols-3">
						<Field label={ __( 'Developer ID', 'storeengine-freemius-connector' ) } help={ __( 'Not your store ID.', 'storeengine-freemius-connector' ) }>
							<Input inputMode="numeric" value={ form.developer_id } placeholder="12345" onChange={ ( e ) => set( 'developer_id', e.target.value.replace( /\D/g, '' ) ) } />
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
								? __( 'Products in your Freemius account.', 'storeengine-freemius-connector' )
								: __( 'Connect first — your Freemius products will appear here.', 'storeengine-freemius-connector' )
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
									help={ secretHelp( settings.has_api_token, settings.api_token_hint, __( 'Only used when no developer keys are set.', 'storeengine-freemius-connector' ) ) }
								>
									<Input type="password" autoComplete="off" value={ form.api_token } onChange={ ( e ) => set( 'api_token', e.target.value.trim() ) } />
								</Field>
								<Field
									label={ __( 'Product ID(s) by hand', 'storeengine-freemius-connector' ) }
									help={ __( 'For the token fallback, or a product the list does not show. Comma-separated.', 'storeengine-freemius-connector' ) }
								>
									<Input value={ form.manual_ids } placeholder="12345, 67890" onChange={ ( e ) => set( 'manual_ids', e.target.value ) } />
								</Field>
								<Field
									label={ __( 'Webhook secret', 'storeengine-freemius-connector' ) }
									help={ secretHelp(
										settings.has_webhook_secret,
										settings.webhook_secret_hint,
										__( 'Freemius signs webhooks with the product’s secret key. Only needed if your product list does not include it.', 'storeengine-freemius-connector' )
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
						<Button isLoading={ saving } onClick={ saveAndConnect }>
							{ settings.products.length ? __( 'Save & continue', 'storeengine-freemius-connector' ) : __( 'Save & connect', 'storeengine-freemius-connector' ) }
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
