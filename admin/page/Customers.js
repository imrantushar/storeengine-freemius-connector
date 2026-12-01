import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Checkbox, Input, Select, Table, THead, TH, TR, TD, cx } from '@Components/ui';
import { api, errorMessage } from './api';
import {
	APPLY_META,
	InlineNotice,
	Pill,
	STATUS_META,
	cycleLabel,
	money,
	shortDate,
	sitesLabel,
} from './parts';

const PER_PAGE = 20;

const STATUS_TABS = [ 'all', 'active', 'trial', 'past_due', 'cancelled', 'expired', 'lifetime', 'non_renewing', 'replaced' ];

const Customers = ( { status, refresh } ) => {
	const [ filters, setFilters ] = useState( {
		status: 'all',
		fs_plan_id: '',
		billing_cycle: '',
		mapped: '',
		key_reissued: new URLSearchParams( window.location.search ).get( 'key_reissued' ) ? '1' : '',
		apply_state: '',
		search: '',
	} );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ selected, setSelected ] = useState( [] );
	const [ busy, setBusy ] = useState( '' );
	const [ rowBusy, setRowBusy ] = useState( 0 );
	const [ notice, setNotice ] = useState( null );
	const [ search, setSearch ] = useState( '' );
	const searchTimer = useRef();

	const queryFilters = useCallback(
		() => ( {
			...filters,
			status: 'all' === filters.status ? '' : filters.status,
		} ),
		[ filters ]
	);

	const load = useCallback( async () => {
		setLoading( true );
		try {
			setData( await api.records( { ...queryFilters(), page, per_page: PER_PAGE } ) );
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setLoading( false );
	}, [ queryFilters, page ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// Reload when a background apply run finishes.
	const wasApplying = useRef( false );
	useEffect( () => {
		const running = !! status?.apply?.running;
		if ( wasApplying.current && ! running ) {
			load();
		}
		wasApplying.current = running;
	}, [ status?.apply?.running, load ] );

	const setFilter = ( key, value ) => {
		setFilters( ( f ) => ( { ...f, [ key ]: value } ) );
		setPage( 1 );
		setSelected( [] );
	};

	const onSearch = ( value ) => {
		setSearch( value );
		clearTimeout( searchTimer.current );
		searchTimer.current = setTimeout( () => setFilter( 'search', value ), 350 );
	};

	const items = data?.items || [];
	const total = data?.total || 0;
	const pages = Math.max( 1, Math.ceil( total / PER_PAGE ) );
	const allOnPage = items.length > 0 && items.every( ( r ) => selected.includes( r.id ) );

	const bulkBody = () => ( selected.length ? { ids: selected } : { filters: queryFilters() } );
	const targetLabel = selected.length
		? sprintf(
				/* translators: %d: number of selected rows. */
				__( '%d selected', 'storeengine-freemius-connector' ),
				selected.length
		  )
		: sprintf(
				/* translators: %d: number of rows matching the filters. */
				__( 'all %d shown by filters', 'storeengine-freemius-connector' ),
				total
		  );

	const applyBulk = async () => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf(
			/* translators: %s: which rows. */
			__( 'Create or update StoreEngine customers, subscriptions and licenses for %s? Billing stays with Freemius and no emails are sent.', 'storeengine-freemius-connector' ),
			targetLabel
		) ) ) {
			return;
		}
		setBusy( 'apply' );
		setNotice( null );
		try {
			const res = await api.apply( bulkBody() );
			setNotice( {
				type: 'info',
				text: sprintf(
					/* translators: %d: number of records queued. */
					__( '%d record(s) queued. They are applied in the background; this list refreshes when done.', 'storeengine-freemius-connector' ),
					res.total
				),
			} );
			setSelected( [] );
			refresh();
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setBusy( '' );
	};

	const pushGemcrm = async () => {
		setBusy( 'gemcrm' );
		setNotice( null );
		try {
			const res = await api.gemcrm( bulkBody() );
			setNotice( {
				type: res.error ? 'error' : 'success',
				text:
					res.error ||
					sprintf(
						/* translators: 1: created, 2: updated, 3: failed. */
						__( 'GemCRM: %1$d contact(s) created, %2$d updated, %3$d failed. Tagged “freemius”, “freemius-<status>” and the plan.', 'storeengine-freemius-connector' ),
						res.created,
						res.updated,
						res.failed
					),
			} );
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setBusy( '' );
	};

	const rowAction = async ( id, kind ) => {
		setRowBusy( id );
		setNotice( null );
		try {
			const res = 'sync' === kind ? await api.syncOne( id ) : await api.applyOne( id );
			if ( res.record ) {
				setData( ( d ) => ( {
					...d,
					items: d.items.map( ( r ) => ( r.id === id ? res.record : r ) ),
				} ) );
			}
			if ( 'skipped' === res.result ) {
				setNotice( { type: 'warning', text: res.record?.apply_error } );
			}
			refresh();
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setRowBusy( 0 );
	};

	const exportUrl = data?.export_url
		? data.export_url + ( selected.length ? '&ids=' + selected.join( ',' ) : '' )
		: '';
	const applying = status?.apply?.running;

	return (
		<div className="flex flex-col gap-4">
			{ /* Status tabs with counts */ }
			<div className="flex flex-wrap gap-2">
				{ STATUS_TABS.map( ( s ) => {
					const count = data?.counts?.[ s ] ?? 0;
					if ( 'all' !== s && ! count && filters.status !== s ) {
						return null;
					}
					return (
						<button
							type="button"
							key={ s }
							onClick={ () => setFilter( 'status', s ) }
							className={ cx(
								'rounded-full border px-3 py-1.5 text-sm transition-colors',
								filters.status === s
									? 'border-se-primary bg-se-primary text-white'
									: 'border-se-border bg-white text-se-text hover:border-se-primary'
							) }
						>
							{ 'all' === s ? __( 'All', 'storeengine-freemius-connector' ) : STATUS_META[ s ].label }
							<span className="ml-1.5 opacity-75">{ count }</span>
						</button>
					);
				} ) }
			</div>

			<Card className="p-0">
				{ /* Filters */ }
				<div className="grid grid-cols-1 gap-3 border-b border-se-border p-4 md:grid-cols-3 xl:grid-cols-6">
					<Input
						type="search"
						value={ search }
						placeholder={ __( 'Search email, name or Freemius id…', 'storeengine-freemius-connector' ) }
						onChange={ ( e ) => onSearch( e.target.value ) }
					/>
					<Select
						isClearable
						placeholder={ __( 'Any plan', 'storeengine-freemius-connector' ) }
						options={ data?.plans || [] }
						value={ filters.fs_plan_id }
						onChange={ ( v ) => setFilter( 'fs_plan_id', v ) }
					/>
					<Select
						isClearable
						isSearchable={ false }
						placeholder={ __( 'Any billing cycle', 'storeengine-freemius-connector' ) }
						options={ [
							{ value: '1', label: cycleLabel( 1 ) },
							{ value: '12', label: cycleLabel( 12 ) },
							{ value: '0', label: cycleLabel( 0 ) },
						] }
						value={ filters.billing_cycle }
						onChange={ ( v ) => setFilter( 'billing_cycle', v ) }
					/>
					<Select
						isClearable
						isSearchable={ false }
						placeholder={ __( 'Mapped or not', 'storeengine-freemius-connector' ) }
						options={ [
							{ value: 'yes', label: __( 'Mapped', 'storeengine-freemius-connector' ) },
							{ value: 'no', label: __( 'Not mapped', 'storeengine-freemius-connector' ) },
						] }
						value={ filters.mapped }
						onChange={ ( v ) => setFilter( 'mapped', v ) }
					/>
					<Select
						isClearable
						isSearchable={ false }
						placeholder={ __( 'Any StoreEngine state', 'storeengine-freemius-connector' ) }
						options={ Object.keys( APPLY_META ).map( ( k ) => ( { value: k, label: APPLY_META[ k ].label } ) ) }
						value={ filters.apply_state }
						onChange={ ( v ) => setFilter( 'apply_state', v ) }
					/>
					<Select
						isClearable
						isSearchable={ false }
						placeholder={ __( 'Any license key', 'storeengine-freemius-connector' ) }
						options={ [ { value: '1', label: __( 'New key issued (bundle)', 'storeengine-freemius-connector' ) } ] }
						value={ filters.key_reissued }
						onChange={ ( v ) => setFilter( 'key_reissued', v ) }
					/>
				</div>

				{ /* Bulk actions */ }
				<div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
					<div className="text-sm text-se-subtitle">
						{ sprintf(
							/* translators: %s: which rows. */
							__( 'Actions apply to %s.', 'storeengine-freemius-connector' ),
							targetLabel
						) }
					</div>
					<div className="flex flex-wrap gap-2">
						<Button
							as="a"
							preset="outline"
							href={ exportUrl || undefined }
							className={ ! total ? 'pointer-events-none opacity-50' : '' }
						>
							{ __( 'Export CSV', 'storeengine-freemius-connector' ) }
						</Button>
						{ status?.gemcrm && (
							<Button preset="outline" isLoading={ 'gemcrm' === busy } disabled={ ! total } onClick={ pushGemcrm }>
								{ __( 'Push to GemCRM', 'storeengine-freemius-connector' ) }
							</Button>
						) }
						<Button
							isLoading={ 'apply' === busy || applying }
							loadingLabel={ applying ? __( 'Applying…', 'storeengine-freemius-connector' ) : undefined }
							disabled={ ! total || ! status?.dependencies_met }
							onClick={ applyBulk }
						>
							{ __( 'Apply to StoreEngine', 'storeengine-freemius-connector' ) }
						</Button>
					</div>
				</div>

				{ applying && (
					<div className="px-4 pb-3">
						<InlineNotice type="info">
							{ sprintf(
								/* translators: 1: done, 2: total. */
								__( 'Applying in the background: %1$d of %2$d…', 'storeengine-freemius-connector' ),
								status.apply.done,
								status.apply.total
							) }
						</InlineNotice>
					</div>
				) }
				{ ! applying && status?.apply?.finished_at && status.apply.total > 0 && (
					<div className="px-4 pb-3">
						<InlineNotice type={ status.apply.errors ? 'warning' : 'success' }>
							{ sprintf(
								/* translators: 1: applied, 2: skipped, 3: errors. */
								__( 'Last apply run: %1$d applied, %2$d skipped, %3$d with errors.', 'storeengine-freemius-connector' ),
								status.apply.applied,
								status.apply.skipped,
								status.apply.errors
							) }
						</InlineNotice>
					</div>
				) }
				{ notice && (
					<div className="px-4 pb-3">
						<InlineNotice type={ notice.type } onClose={ () => setNotice( null ) }>
							{ notice.text }
						</InlineNotice>
					</div>
				) }

				<Table className={ loading ? 'opacity-60' : '' }>
					<THead>
						<tr>
							<TH className="w-10">
								<Checkbox
									checked={ allOnPage }
									aria-label={ __( 'Select page', 'storeengine-freemius-connector' ) }
									onChange={ ( on ) =>
										setSelected( ( sel ) =>
											on
												? [ ...new Set( [ ...sel, ...items.map( ( r ) => r.id ) ] ) ]
												: sel.filter( ( id ) => ! items.some( ( r ) => r.id === id ) )
										)
									}
								/>
							</TH>
							<TH>{ __( 'Customer', 'storeengine-freemius-connector' ) }</TH>
							<TH>{ __( 'Package bought', 'storeengine-freemius-connector' ) }</TH>
							<TH>{ __( 'Freemius status', 'storeengine-freemius-connector' ) }</TH>
							<TH>{ __( 'Dates', 'storeengine-freemius-connector' ) }</TH>
							<TH>{ __( 'StoreEngine', 'storeengine-freemius-connector' ) }</TH>
							<TH className="text-end">{ __( 'Actions', 'storeengine-freemius-connector' ) }</TH>
						</tr>
					</THead>
					<tbody>
						{ ! loading && ! items.length && (
							<TR>
								<TD colSpan={ 7 } className="py-10 text-center text-se-subtitle">
									{ __( 'No customers match these filters.', 'storeengine-freemius-connector' ) }
								</TD>
							</TR>
						) }
						{ items.map( ( r ) => (
							<TR key={ r.id } className={ selected.includes( r.id ) ? 'bg-se-primary-light/40' : '' }>
								<TD>
									<Checkbox
										checked={ selected.includes( r.id ) }
										aria-label={ r.email }
										onChange={ ( on ) =>
											setSelected( ( sel ) => ( on ? [ ...sel, r.id ] : sel.filter( ( id ) => id !== r.id ) ) )
										}
									/>
								</TD>
								<TD>
									<div className="font-medium">
										{ [ r.first_name, r.last_name ].filter( Boolean ).join( ' ' ) || '—' }
									</div>
									<div className="text-xs text-se-subtitle">{ r.email || '—' }</div>
									{ false === r.marketing_allowed && (
										<div className="text-[11px] text-amber-700">
											{ __( 'No marketing consent', 'storeengine-freemius-connector' ) }
										</div>
									) }
								</TD>
								<TD>
									<div className="font-medium">{ r.plan_name || '—' }</div>
									<div className="text-xs text-se-subtitle">
										{ sitesLabel( r.license_quota ?? r.licenses ) } · { cycleLabel( r.billing_cycle ) } ·{ ' ' }
										{ money( r.amount, r.currency ) }
									</div>
									{ ! r.price_id && (
										<div className="text-[11px] text-amber-700">
											{ __( 'Not mapped', 'storeengine-freemius-connector' ) }
										</div>
									) }
								</TD>
								<TD>
									<Pill meta={ STATUS_META } value={ r.status } />
									{ r.gateway && <div className="mt-1 text-[11px] text-se-subtitle">{ r.gateway }</div> }
								</TD>
								<TD className="text-xs leading-5">
									{ r.canceled_at && (
										<div>
											{ __( 'Cancelled', 'storeengine-freemius-connector' ) } { shortDate( r.canceled_at ) }
										</div>
									) }
									{ r.next_payment && ! r.canceled_at && (
										<div>
											{ __( 'Renews', 'storeengine-freemius-connector' ) } { shortDate( r.next_payment ) }
										</div>
									) }
									<div className="text-se-subtitle">
										{ r.license_expiration
											? sprintf(
													/* translators: %s: date. */
													__( 'Access until %s', 'storeengine-freemius-connector' ),
													shortDate( r.license_expiration )
											  )
											: r.fs_license_id
											? __( 'No expiry', 'storeengine-freemius-connector' )
											: '' }
									</div>
								</TD>
								<TD>
									<Pill meta={ APPLY_META } value={ r.apply_state } title={ r.apply_error || undefined } />
									<div className="mt-1 flex flex-wrap gap-x-2 text-[11px]">
										{ r.se_subscription_id && (
											<a
												className="text-se-primary hover:underline"
												href={ ( window.sefcData?.subscriptionUrl || '' ) + r.se_subscription_id }
											>
												{ sprintf(
													/* translators: %d: subscription id. */
													__( 'Subscription #%d', 'storeengine-freemius-connector' ),
													r.se_subscription_id
												) }
											</a>
										) }
										{ r.se_license_id && (
											<span className="text-se-subtitle">
												{ sprintf(
													/* translators: %d: license id. */
													__( 'License #%d', 'storeengine-freemius-connector' ),
													r.se_license_id
												) }
											</span>
										) }
									</div>
									{ r.key_reissued && (
										<div
											className="mt-1 w-fit rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700"
											title={ __( 'This product was part of a Freemius bundle that used one key for every product. StoreEngine needs one key per product, so this license has a new key (under the bundle license). Tell the customer — the new key is in the CSV export.', 'storeengine-freemius-connector' ) }
										>
											{ __( 'New key (bundle)', 'storeengine-freemius-connector' ) }
										</div>
									) }
									{ r.apply_error && 'applied' !== r.apply_state && (
										<div className="mt-1 max-w-[220px] text-[11px] text-se-subtitle">{ r.apply_error }</div>
									) }
								</TD>
								<TD className="text-end">
									<div className="inline-flex gap-1">
										<Button
											size="xs"
											preset="outline"
											isLoading={ rowBusy === r.id }
											disabled={ ! status?.dependencies_met || 'storeengine' === r.billing }
											onClick={ () => rowAction( r.id, 'apply' ) }
										>
											{ 'applied' === r.apply_state ? __( 'Re-apply', 'storeengine-freemius-connector' ) : __( 'Apply', 'storeengine-freemius-connector' ) }
										</Button>
										<Button
											size="xs"
											preset="ghost"
											disabled={ rowBusy === r.id }
											title={ __( 'Re-read this purchase from Freemius', 'storeengine-freemius-connector' ) }
											onClick={ () => rowAction( r.id, 'sync' ) }
										>
											{ __( 'Sync', 'storeengine-freemius-connector' ) }
										</Button>
									</div>
								</TD>
							</TR>
						) ) }
					</tbody>
				</Table>

				{ /* Pagination */ }
				<div className="flex items-center justify-between gap-3 px-4 py-3 text-sm text-se-subtitle">
					<span>
						{ sprintf(
							/* translators: 1: total rows, 2: page, 3: pages. */
							__( '%1$d purchase(s) · page %2$d of %3$d', 'storeengine-freemius-connector' ),
							total,
							page,
							pages
						) }
					</span>
					<div className="flex gap-2">
						<Button size="xs" preset="outline" disabled={ page <= 1 } onClick={ () => setPage( ( p ) => p - 1 ) }>
							{ __( 'Previous', 'storeengine-freemius-connector' ) }
						</Button>
						<Button size="xs" preset="outline" disabled={ page >= pages } onClick={ () => setPage( ( p ) => p + 1 ) }>
							{ __( 'Next', 'storeengine-freemius-connector' ) }
						</Button>
					</div>
				</div>
			</Card>
		</div>
	);
};

export default Customers;
