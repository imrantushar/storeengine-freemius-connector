import React, { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, cx } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice, SectionHeader, StatCard, STATUS_META, shortDate } from './parts';

const STAGES = [
	[ 'plans', __( 'Plans & pricing', 'storeengine-freemius-connector' ) ],
	[ 'users', __( 'Customers', 'storeengine-freemius-connector' ) ],
	[ 'subscriptions', __( 'Subscriptions', 'storeengine-freemius-connector' ) ],
	[ 'licenses', __( 'Licenses', 'storeengine-freemius-connector' ) ],
	[ 'payments', __( 'Payments', 'storeengine-freemius-connector' ) ],
	[ 'refunds', __( 'Refunds', 'storeengine-freemius-connector' ) ],
];

const Fetch = ( { status, refresh, goTo } ) => {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const fetch = status?.fetch || {};
	const counts = status?.counts || {};
	const stageIndex = STAGES.findIndex( ( [ k ] ) => k === fetch.stage );

	const start = async () => {
		setBusy( true );
		setError( '' );
		try {
			await api.startFetch();
			await refresh();
		} catch ( e ) {
			setError( errorMessage( e ) );
		}
		setBusy( false );
	};

	const cancel = async () => {
		setBusy( true );
		try {
			await api.cancelFetch();
			await refresh();
		} catch ( e ) {
			setError( errorMessage( e ) );
		}
		setBusy( false );
	};

	return (
		<div className="flex flex-col gap-6">
			<Card>
				<SectionHeader
					title={ __( 'Fetch from Freemius', 'storeengine-freemius-connector' ) }
					description={ __(
						'Copies plans, customers, subscriptions (including cancelled ones), licenses, payments and refunds into staging tables. Nothing is created in your store yet, and running it again refreshes the data. When it finishes, the connector checks what is new.',
						'storeengine-freemius-connector'
					) }
					actions={
						fetch.running ? (
							<Button preset="outline-danger" isLoading={ busy } onClick={ cancel }>
								{ __( 'Stop', 'storeengine-freemius-connector' ) }
							</Button>
						) : (
							<Button
								isLoading={ busy }
								disabled={ ! status?.connected }
								onClick={ start }
							>
								{ fetch.finished_at
									? __( 'Fetch again', 'storeengine-freemius-connector' )
									: __( 'Start fetch', 'storeengine-freemius-connector' ) }
							</Button>
						)
					}
				/>

				{ ! status?.connected && (
					<InlineNotice type="warning">
						{ __( 'Connect your Freemius product first.', 'storeengine-freemius-connector' ) }{ ' ' }
						<button type="button" className="underline" onClick={ () => goTo( 'connect' ) }>
							{ __( 'Open Connect', 'storeengine-freemius-connector' ) }
						</button>
					</InlineNotice>
				) }

				<InlineNotice type="error" onClose={ () => setError( '' ) }>
					{ error || fetch.error }
				</InlineNotice>

				<ol className="m-0 mt-4 grid list-none grid-cols-1 gap-3 p-0 sm:grid-cols-3 xl:grid-cols-6">
					{ STAGES.map( ( [ key, label ], i ) => {
						const done = fetch.finished_at && ! fetch.running ? true : fetch.running && i < stageIndex;
						const current = fetch.running && i === stageIndex;
						return (
							<li
								key={ key }
								className={ cx(
									'rounded-se border px-4 py-3',
									current ? 'border-se-primary bg-se-primary-light' : 'border-se-border bg-white'
								) }
							>
								<div className="flex items-center justify-between text-sm font-medium text-se-text">
									<span>{ label }</span>
									<span className="text-xs text-se-subtitle">
										{ current && __( 'Running…', 'storeengine-freemius-connector' ) }
										{ done && ! current && '✓' }
									</span>
								</div>
								<div className="mt-1 text-2xl font-semibold text-se-text">
									{ fetch.counts?.[ key ] ?? 0 }
								</div>
							</li>
						);
					} ) }
				</ol>

				<p className="m-0 mt-3 text-xs text-se-subtitle">
					{ fetch.running &&
						__( 'Runs in the background — you can leave this page.', 'storeengine-freemius-connector' ) }
					{ ! fetch.running &&
						fetch.finished_at &&
						sprintf(
							/* translators: %s: date. */
							__( 'Last completed %s.', 'storeengine-freemius-connector' ),
							shortDate( fetch.finished_at )
						) }
				</p>
			</Card>

			{ counts.all > 0 && (
				<Card>
					<SectionHeader
						title={ __( 'What was found', 'storeengine-freemius-connector' ) }
						description={ __(
							'Each row is one purchase: a subscription, or a license without one (lifetime / one-off).',
							'storeengine-freemius-connector'
						) }
						actions={
							<>
								<Button preset="outline" onClick={ () => goTo( 'customers' ) }>
									{ __( 'View customers', 'storeengine-freemius-connector' ) }
								</Button>
								<Button preset={ status.unmapped > 0 ? 'primary' : 'outline' } onClick={ () => goTo( 'map' ) }>
									{ status.unmapped > 0
										? sprintf(
												/* translators: %d: number of unmapped purchases. */
												__( 'Map plans (%d unmapped)', 'storeengine-freemius-connector' ),
												status.unmapped
										  )
										: __( 'Review plan map', 'storeengine-freemius-connector' ) }
								</Button>
								{ ! status.unmapped && (
									<Button onClick={ () => goTo( 'review' ) }>
										{ __( 'Review & import', 'storeengine-freemius-connector' ) }
									</Button>
								) }
							</>
						}
					/>
					<div className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-8">
						<StatCard label={ __( 'All', 'storeengine-freemius-connector' ) } value={ counts.all } />
						{ Object.keys( STATUS_META ).map( ( s ) => (
							<StatCard key={ s } label={ STATUS_META[ s ].label } value={ counts[ s ] || 0 } />
						) ) }
					</div>
				</Card>
			) }
		</div>
	);
};

export default Fetch;
