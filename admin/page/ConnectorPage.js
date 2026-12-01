import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, cx } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice } from './parts';
import Connect from './Connect';
import Fetch from './Fetch';
import MapPlans from './MapPlans';
import Review from './Review';
import Customers from './Customers';
import Affiliates from './Affiliates';

const ALL_TABS = [
	[ 'connect', __( '1. Connect', 'storeengine-freemius-connector' ) ],
	[ 'fetch', __( '2. Fetch', 'storeengine-freemius-connector' ) ],
	[ 'map', __( '3. Map plans', 'storeengine-freemius-connector' ) ],
	[ 'review', __( '4. Review & import', 'storeengine-freemius-connector' ) ],
	[ 'customers', __( 'Customers', 'storeengine-freemius-connector' ) ],
	[ 'affiliates', __( 'Affiliates', 'storeengine-freemius-connector' ) ],
];

const readTab = () => new URLSearchParams( window.location.search ).get( 'tab' ) || '';

/**
 * Subscription + License Management must be on to import. One click turns
 * them on through StoreEngine's own addon API; without StoreEngine Pro the
 * notice points to the Plugins screen instead.
 */
const AddonsNotice = ( { status, refresh } ) => {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const names = status.missing_addons.map( ( a ) => a.label ).join( ' & ' );
	const needsPro = ! status.pro_active && status.missing_addons.some( ( a ) => a.pro );

	const activate = async () => {
		setBusy( true );
		setError( '' );
		try {
			await api.activateAddons();
			await refresh();
		} catch ( e ) {
			setError( errorMessage( e ) );
		}
		setBusy( false );
	};

	return (
		<div className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-se border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" role="status">
			<div>
				<strong className="font-semibold">
					{ sprintf(
						/* translators: %s: addon names. */
						__( '%s turned off.', 'storeengine-freemius-connector' ),
						names
					) }
				</strong>{ ' ' }
				{ needsPro
					? __( 'License Management is part of StoreEngine Pro — install and activate StoreEngine Pro first. Fetching, mapping and reviewing work in the meantime.', 'storeengine-freemius-connector' )
					: __( 'They are needed to import subscriptions and licenses and keep them in sync. Fetching, mapping and reviewing work without them.', 'storeengine-freemius-connector' ) }
				{ error && <div className="mt-1 text-rose-700">{ error }</div> }
			</div>
			{ needsPro ? (
				<Button as="a" preset="outline" href={ status.plugins_url }>
					{ __( 'Go to Plugins', 'storeengine-freemius-connector' ) }
				</Button>
			) : (
				<Button isLoading={ busy } onClick={ activate }>
					{ sprintf(
						/* translators: %s: addon names. */
						__( 'Turn on %s', 'storeengine-freemius-connector' ),
						names
					) }
				</Button>
			) }
		</div>
	);
};

/**
 * Freemius Connector — move a Freemius customer base onto StoreEngine while
 * Freemius keeps billing the subscriptions it already has.
 */
const FreemiusConnector = () => {
	const [ tab, setTab ] = useState( readTab() );
	const [ status, setStatus ] = useState( null );
	const timer = useRef();

	const isBusy = ( s ) => !! ( s?.fetch?.running || s?.review?.running || s?.import?.running || s?.apply?.running );
	const last = useRef( null );
	const tickRef = useRef( null );

	const refresh = useCallback( async () => {
		try {
			const s = await api.status();
			last.current = s;
			setStatus( s );
			// A tab just started a job: start ticking now, not at the next slow poll.
			if ( isBusy( s ) && tickRef.current ) {
				clearTimeout( timer.current );
				timer.current = setTimeout( tickRef.current, 300 );
			}
			return s;
		} catch ( e ) {
			return null;
		}
	}, [] );

	// While a job runs, each poll also processes one chunk (POST /tick), so
	// progress doesn't depend on the site's cron. Otherwise poll slowly.
	useEffect( () => {
		let cancelled = false;
		const tick = async () => {
			let s = null;
			try {
				s = isBusy( last.current ) ? await api.tick() : await api.status();
				last.current = s;
				setStatus( s );
			} catch ( e ) {
				s = last.current;
			}
			if ( cancelled ) {
				return;
			}
			timer.current = setTimeout( tick, isBusy( s ) ? 600 : 15000 );
		};
		tickRef.current = tick;
		tick();
		return () => {
			cancelled = true;
			clearTimeout( timer.current );
		};
	}, [ refresh ] );

	const tabs = ALL_TABS.filter( ( [ key ] ) => 'affiliates' !== key || status?.affiliates );

	// First visit: land on the first step that still needs doing.
	useEffect( () => {
		if ( tab || ! status ) {
			return;
		}
		const s = status.summary || {};
		const newCount = ( s.customers?.new || 0 ) + ( s.purchases?.new || 0 ) + ( s.payments?.new || 0 ) + ( s.refunds?.new || 0 );
		if ( ! status.connected ) {
			setTab( 'connect' );
		} else if ( ! status.counts?.all ) {
			setTab( 'fetch' );
		} else if ( status.unmapped > 0 ) {
			setTab( 'map' );
		} else if ( newCount > 0 || status.review?.running || status.import?.running ) {
			setTab( 'review' );
		} else {
			setTab( 'customers' );
		}
	}, [ status, tab ] );

	const goTo = ( key ) => {
		setTab( key );
		const url = new URL( window.location.href );
		url.searchParams.set( 'tab', key );
		window.history.replaceState( null, '', url.toString() );
	};

	return (
		<div className="se-admin-tw">
			<div className="mx-auto w-full max-w-[1200px] py-6 font-se text-se-text">
				<div className="mb-6 overflow-hidden rounded-se border border-se-border bg-white shadow-se-card">
					<header className="flex flex-wrap items-center justify-between gap-4 px-6 pb-4 pt-5">
						<div className="flex items-center gap-3">
							<span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-se bg-se-primary-light text-se-primary" aria-hidden="true">
								<svg viewBox="0 0 20 20" width="20" height="20" fill="currentColor">
									<path d="M7 1a1 1 0 0 1 1 1v3h4V2a1 1 0 1 1 2 0v3h1a1 1 0 0 1 1 1v3a6 6 0 0 1-5 5.91V18a1 1 0 1 1-2 0v-3.09A6 6 0 0 1 4 9V6a1 1 0 0 1 1-1h1V2a1 1 0 0 1 1-1z" />
								</svg>
							</span>
							<div>
								<h1 className="m-0 p-0 text-[20px] font-semibold leading-tight text-se-text">
									{ __( 'Freemius Connector', 'storeengine-freemius-connector' ) }
								</h1>
								<p className="m-0 mt-1 text-sm text-se-subtitle">
									{ __( 'Bring your Freemius customers into StoreEngine. Freemius keeps billing the subscriptions it already has.', 'storeengine-freemius-connector' ) }
								</p>
							</div>
						</div>
						{ window.sefcData?.version && (
							<span className="rounded-full border border-se-border bg-se-bg px-2.5 py-1 text-xs text-se-subtitle">
								v{ window.sefcData.version }
							</span>
						) }
					</header>

					<nav className="flex flex-wrap items-end gap-1 border-0 border-t border-solid border-se-border px-4" aria-label={ __( 'Steps', 'storeengine-freemius-connector' ) }>
						{ tabs.map( ( [ key, label ] ) => (
							<button
								type="button"
								key={ key }
								onClick={ () => goTo( key ) }
								aria-current={ tab === key ? 'page' : undefined }
								className={ cx(
									'cursor-pointer border-0 border-b-2 border-solid bg-transparent px-3 py-3 text-sm font-medium transition-colors',
									tab === key
										? 'border-se-primary text-se-primary'
										: 'border-transparent text-se-subtitle hover:text-se-text'
								) }
							>
								{ label }
							</button>
						) ) }
					</nav>
				</div>

				{ status?.missing_addons?.length > 0 && <AddonsNotice status={ status } refresh={ refresh } /> }

				{ ! status && <div className="text-sm text-se-subtitle">{ __( 'Loading…', 'storeengine-freemius-connector' ) }</div> }
				{ status && 'connect' === tab && <Connect onSaved={ refresh } onConnected={ () => goTo( 'fetch' ) } /> }
				{ status && 'fetch' === tab && <Fetch status={ status } refresh={ refresh } goTo={ goTo } /> }
				{ status && 'map' === tab && <MapPlans refresh={ refresh } goTo={ goTo } /> }
				{ status && 'review' === tab && <Review status={ status } refresh={ refresh } goTo={ goTo } /> }
				{ status && 'customers' === tab && <Customers status={ status } refresh={ refresh } /> }
				{ status && 'affiliates' === tab && <Affiliates /> }
			</div>
		</div>
	);
};

export default FreemiusConnector;
