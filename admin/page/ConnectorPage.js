import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { cx } from '@Components/ui';
import { api } from './api';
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
			<div className="font-se text-se-text">
				<header className="mb-5 flex flex-wrap items-center justify-between gap-3">
					<div>
						<h1 className="m-0 p-0 text-[22px] font-semibold leading-tight text-se-text">
							{ __( 'Freemius Connector', 'storeengine-freemius-connector' ) }
						</h1>
						<p className="m-0 mt-1 text-sm text-se-subtitle">
							{ __( 'Bring your Freemius customers into StoreEngine. Freemius keeps billing the subscriptions it already has.', 'storeengine-freemius-connector' ) }
						</p>
					</div>
					{ window.sefcData?.version && (
						<span className="rounded-full border border-se-border bg-white px-2.5 py-1 text-xs text-se-subtitle">
							v{ window.sefcData.version }
						</span>
					) }
				</header>

				<nav className="mb-5 flex flex-wrap items-center gap-1 border-b border-se-border" aria-label={ __( 'Steps', 'storeengine-freemius-connector' ) }>
					{ tabs.map( ( [ key, label ] ) => (
						<button
							type="button"
							key={ key }
							onClick={ () => goTo( key ) }
							aria-current={ tab === key ? 'page' : undefined }
							className={ cx(
								'-mb-px cursor-pointer border-0 border-b-2 border-solid bg-transparent px-3 py-2.5 text-sm font-medium transition-colors',
								tab === key
									? 'border-se-primary text-se-primary'
									: 'border-transparent text-se-subtitle hover:text-se-text'
							) }
						>
							{ label }
						</button>
					) ) }
				</nav>

				{ status && ! status.dependencies_met && (
					<div className="mb-4">
						<InlineNotice type="warning">
							{ __(
								'Creating and syncing subscriptions needs StoreEngine Pro with the Subscription and License Management addons turned on. Fetching, mapping, reviewing and exporting work without them.',
								'storeengine-freemius-connector'
							) }
						</InlineNotice>
					</div>
				) }

				{ ! status && <div className="text-sm text-se-subtitle">{ __( 'Loading…', 'storeengine-freemius-connector' ) }</div> }
				{ status && 'connect' === tab && <Connect onSaved={ refresh } /> }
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
