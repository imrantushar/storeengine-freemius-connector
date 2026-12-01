import React, { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Field, Input, Checkbox } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice, SectionHeader, STATUS_META } from './parts';

const APPLY_STATUSES = [
	'active',
	'trial',
	'past_due',
	'cancelled',
	'expired',
	'lifetime',
	'non_renewing',
];

const Connect = ( { onSaved } ) => {
	const [ settings, setSettings ] = useState( null );
	const [ form, setForm ] = useState( {
		product_ids: '',
		api_token: '',
		secret_key: '',
		portal_url: '',
		apply_statuses: [],
	} );
	const [ saving, setSaving ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	const load = ( s ) => {
		setSettings( s );
		setForm( {
			product_ids: ( s.product_ids || [] ).join( ', ' ),
			api_token: '',
			secret_key: '',
			portal_url: s.portal_url || '',
			apply_statuses: s.apply_statuses || [],
		} );
	};

	useEffect( () => {
		api.settings()
			.then( load )
			.catch( ( e ) =>
				setNotice( { type: 'error', text: errorMessage( e ) } )
			);
	}, [] );

	const save = async () => {
		setSaving( true );
		setNotice( null );
		try {
			const s = await api.saveSettings( form );
			load( s );
			setNotice( {
				type: 'success',
				text: __( 'Settings saved.', 'storeengine-freemius-connector' ),
			} );
			onSaved?.();
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setSaving( false );
	};

	const test = async () => {
		setTesting( true );
		setNotice( null );
		try {
			const res = await api.test();
			setNotice( {
				type: 'success',
				text: sprintf(
					/* translators: %s: Freemius product names. */
					__( 'Connected to Freemius: %s', 'storeengine-freemius-connector' ),
					res.products.map( ( p ) => `${ p.title } (#${ p.id })` ).join( ', ' )
				),
			} );
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setTesting( false );
	};

	const toggleStatus = ( status, on ) =>
		setForm( ( f ) => ( {
			...f,
			apply_statuses: on
				? [ ...new Set( [ ...f.apply_statuses, status ] ) ]
				: f.apply_statuses.filter( ( s ) => s !== status ),
		} ) );

	if ( ! settings ) {
		return (
			<div className="text-sm text-se-subtitle">
				{ notice ? (
					<InlineNotice type="error">{ notice.text }</InlineNotice>
				) : (
					__( 'Loading…', 'storeengine-freemius-connector' )
				) }
			</div>
		);
	}

	return (
		<div className="grid grid-cols-1 gap-6 xl:grid-cols-3">
			<Card className="xl:col-span-2">
				<SectionHeader
					title={ __( 'Freemius connection', 'storeengine-freemius-connector' ) }
					description={ __(
						'Read-only access to your Freemius product. Find both keys in the Freemius dashboard under Product → Settings → Keys.',
						'storeengine-freemius-connector'
					) }
				/>
				<div className="flex flex-col gap-4">
					<Field
						label={ __( 'Freemius product ID(s)', 'storeengine-freemius-connector' ) }
						help={ __(
							'Separate several products with commas.',
							'storeengine-freemius-connector'
						) }
					>
						<Input
							value={ form.product_ids }
							placeholder="12345"
							onChange={ ( e ) =>
								setForm( ( f ) => ( {
									...f,
									product_ids: e.target.value,
								} ) )
							}
						/>
					</Field>
					<Field
						label={ __( 'API token (bearer)', 'storeengine-freemius-connector' ) }
						help={
							settings.has_api_token
								? sprintf(
										/* translators: %s: masked token. */
										__(
											'Saved (%s). Leave empty to keep it.',
											'storeengine-freemius-connector'
										),
										settings.api_token_hint
								  )
								: __(
										'Used to read plans, customers, subscriptions and licenses.',
										'storeengine-freemius-connector'
								  )
						}
					>
						<Input
							type="password"
							autoComplete="off"
							value={ form.api_token }
							onChange={ ( e ) =>
								setForm( ( f ) => ( {
									...f,
									api_token: e.target.value,
								} ) )
							}
						/>
					</Field>
					<Field
						label={ __( 'Secret key (webhooks)', 'storeengine-freemius-connector' ) }
						help={
							settings.has_secret_key
								? sprintf(
										/* translators: %s: masked key. */
										__(
											'Saved (%s). Leave empty to keep it.',
											'storeengine-freemius-connector'
										),
										settings.secret_key_hint
								  )
								: __(
										'Verifies that webhook calls really come from Freemius.',
										'storeengine-freemius-connector'
								  )
						}
					>
						<Input
							type="password"
							autoComplete="off"
							value={ form.secret_key }
							onChange={ ( e ) =>
								setForm( ( f ) => ( {
									...f,
									secret_key: e.target.value,
								} ) )
							}
						/>
					</Field>
					<Field
						label={ __( 'Customer billing portal', 'storeengine-freemius-connector' ) }
						help={ __(
							'Shown to Freemius-billed customers as “Manage billing” in My Account, instead of StoreEngine’s cancel / change card buttons.',
							'storeengine-freemius-connector'
						) }
					>
						<Input
							value={ form.portal_url }
							onChange={ ( e ) =>
								setForm( ( f ) => ( {
									...f,
									portal_url: e.target.value,
								} ) )
							}
						/>
					</Field>

					<Field
						label={ __(
							'Create in StoreEngine for these statuses',
							'storeengine-freemius-connector'
						) }
						help={ __(
							'Every customer is always fetched and listed. This only limits which ones “Apply to StoreEngine” creates subscriptions and licenses for.',
							'storeengine-freemius-connector'
						) }
					>
						<div className="flex flex-wrap gap-x-5 gap-y-2">
							{ APPLY_STATUSES.map( ( s ) => (
								<Checkbox
									key={ s }
									label={ STATUS_META[ s ].label }
									checked={ form.apply_statuses.includes( s ) }
									onChange={ ( on ) => toggleStatus( s, on ) }
								/>
							) ) }
						</div>
					</Field>

					<InlineNotice
						type={ notice?.type }
						onClose={ () => setNotice( null ) }
					>
						{ notice?.text }
					</InlineNotice>

					<div className="flex gap-2">
						<Button isLoading={ saving } onClick={ save }>
							{ __( 'Save', 'storeengine-freemius-connector' ) }
						</Button>
						<Button
							preset="outline"
							isLoading={ testing }
							disabled={ ! settings.has_api_token }
							onClick={ test }
						>
							{ __( 'Test connection', 'storeengine-freemius-connector' ) }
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
					<code className="block flex-1 overflow-x-auto whitespace-nowrap rounded-se border border-se-border bg-se-bg px-3 py-2 text-xs">
						{ settings.webhook_url }
					</code>
					<Button
						preset="outline"
						size="sm"
						onClick={ () =>
							navigator.clipboard?.writeText( settings.webhook_url )
						}
					>
						{ __( 'Copy', 'storeengine-freemius-connector' ) }
					</Button>
				</div>
				{ ! settings.has_secret_key && (
					<div className="mt-3">
						<InlineNotice type="warning">
							{ __(
								'Webhooks are rejected until the secret key is saved.',
								'storeengine-freemius-connector'
							) }
						</InlineNotice>
					</div>
				) }
			</Card>
		</div>
	);
};

export default Connect;
