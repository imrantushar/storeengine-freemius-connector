import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import TopBar from '@Components/TopBar';
import { useLocationQuery } from '@Hooks';
import { cx } from '@Components/ui';
import { api } from './api';
import { InlineNotice } from './parts';
import Connect from './Connect';
import Fetch from './Fetch';
import MapPlans from './MapPlans';
import Customers from './Customers';

const TABS = [
	[ 'connect', __( '1. Connect', 'storeengine-freemius-connector' ) ],
	[ 'fetch', __( '2. Fetch', 'storeengine-freemius-connector' ) ],
	[ 'map', __( '3. Map plans', 'storeengine-freemius-connector' ) ],
	[ 'customers', __( '4. Customers', 'storeengine-freemius-connector' ) ],
];

/**
 * Freemius Connector — move a Freemius customer base onto StoreEngine while
 * Freemius keeps billing the subscriptions it already has.
 */
const FreemiusConnector = () => {
	const query = useLocationQuery();
	const initial = query.getValue( 'path', '', null, 'string' );
	const [ tab, setTab ] = useState( TABS.some( ( [ k ] ) => k === initial ) ? initial : '' );
	const [ status, setStatus ] = useState( null );
	const timer = useRef();

	const refresh = useCallback( async () => {
		try {
			const s = await api.status();
			setStatus( s );
			return s;
		} catch ( e ) {
			return null;
		}
	}, [] );

	// Poll while a background fetch/apply is running.
	useEffect( () => {
		let cancelled = false;
		const tick = async () => {
			const s = await refresh();
			if ( cancelled ) {
				return;
			}
			const busy = s?.fetch?.running || s?.apply?.running;
			timer.current = setTimeout( tick, busy ? 2500 : 15000 );
		};
		tick();
		return () => {
			cancelled = true;
			clearTimeout( timer.current );
		};
	}, [ refresh ] );

	// First visit: land on the first step that still needs doing.
	useEffect( () => {
		if ( tab || ! status ) {
			return;
		}
		if ( ! status.connected ) {
			setTab( 'connect' );
		} else if ( ! status.counts?.all ) {
			setTab( 'fetch' );
		} else if ( status.unmapped > 0 ) {
			setTab( 'map' );
		} else {
			setTab( 'customers' );
		}
	}, [ status, tab ] );

	const goTo = ( key ) => {
		setTab( key );
		const url = new URL( window.location.href );
		url.searchParams.set( 'path', key );
		window.history.replaceState( null, '', url.toString() );
	};

	return (
		<>
			<TopBar title={ __( 'Freemius Connector', 'storeengine-freemius-connector' ) } />
			<div className="se-admin-tw storeengine-page-content p-4 font-se">
				<div className="mb-5 flex flex-wrap items-center gap-2 border-b border-se-border">
					{ TABS.map( ( [ key, label ] ) => (
						<button
							type="button"
							key={ key }
							onClick={ () => goTo( key ) }
							className={ cx(
								'-mb-px border-b-2 px-3 py-2.5 text-sm font-medium transition-colors',
								tab === key
									? 'border-se-primary text-se-primary'
									: 'border-transparent text-se-subtitle hover:text-se-text'
							) }
						>
							{ label }
						</button>
					) ) }
				</div>

				{ status && ! status.dependencies_met && (
					<div className="mb-4">
						<InlineNotice type="warning">
							{ __(
								'Creating and syncing subscriptions needs StoreEngine Pro with the Subscription and License Management addons turned on. Fetching, mapping and exporting work without them.',
								'storeengine-freemius-connector'
							) }
						</InlineNotice>
					</div>
				) }

				{ 'connect' === tab && <Connect onSaved={ refresh } /> }
				{ 'fetch' === tab && <Fetch status={ status } refresh={ refresh } goTo={ goTo } /> }
				{ 'map' === tab && <MapPlans refresh={ refresh } goTo={ goTo } /> }
				{ 'customers' === tab && <Customers status={ status } refresh={ refresh } /> }
			</div>
		</>
	);
};

export default FreemiusConnector;
