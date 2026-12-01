import React, { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Checkbox, Table, THead, TH, TR, TD, cx } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice, Pill, SectionHeader, STATUS_META, cycleLabel, money, shortDate } from './parts';

const KINDS = [
	{
		key: 'customers',
		label: __( 'Customers', 'storeengine-freemius-connector' ),
		hint: __( 'WordPress customer accounts', 'storeengine-freemius-connector' ),
	},
	{
		key: 'purchases',
		label: __( 'Subscriptions & licenses', 'storeengine-freemius-connector' ),
		hint: __( 'One per Freemius purchase', 'storeengine-freemius-connector' ),
	},
	{
		key: 'payments',
		label: __( 'Payments', 'storeengine-freemius-connector' ),
		hint: __( 'Become completed orders', 'storeengine-freemius-connector' ),
	},
	{
		key: 'refunds',
		label: __( 'Refunds', 'storeengine-freemius-connector' ),
		hint: __( 'Attached to their orders', 'storeengine-freemius-connector' ),
	},
];

const PHASE_LABELS = {
	customers: __( 'Customers', 'storeengine-freemius-connector' ),
	purchases: __( 'Subscriptions & licenses', 'storeengine-freemius-connector' ),
	link: __( 'Linking existing subscriptions', 'storeengine-freemius-connector' ),
	payments: __( 'Payments → orders', 'storeengine-freemius-connector' ),
	refunds: __( 'Refunds', 'storeengine-freemius-connector' ),
};

const REVIEW_META = {
	new: { label: __( 'New', 'storeengine-freemius-connector' ), cls: 'bg-sky-50 text-sky-700 border-sky-200' },
	exists: { label: __( 'Already in StoreEngine', 'storeengine-freemius-connector' ), cls: 'bg-gray-100 text-gray-600 border-gray-200' },
	linked: { label: __( 'Linked', 'storeengine-freemius-connector' ), cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
};

const Bar = ( { value, max } ) => (
	<div className="h-2 w-full overflow-hidden rounded-full bg-se-bg" role="progressbar" aria-valuenow={ value } aria-valuemin={ 0 } aria-valuemax={ max }>
		<div className="h-full rounded-full bg-se-primary transition-all" style={ { width: `${ max ? Math.min( 100, ( value / max ) * 100 ) : 100 }%` } } />
	</div>
);

/** Drill-down list behind a count. */
const ItemList = ( { kind, review, onClose } ) => {
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		setData( null );
		api.reviewItems( { kind, review, page, per_page: 15 } )
			.then( setData )
			.catch( ( e ) => setError( errorMessage( e ) ) );
	}, [ kind, review, page ] );

	const pages = Math.max( 1, Math.ceil( ( data?.total || 0 ) / 15 ) );
	const title = KINDS.find( ( k ) => k.key === kind )?.label;

	return (
		<Card className="p-0">
			<div className="flex items-center justify-between gap-3 border-b border-se-border px-5 py-3">
				<div className="text-sm font-semibold">
					{ title } · <Pill meta={ REVIEW_META } value={ review } />
					{ data && <span className="ml-2 font-normal text-se-subtitle">{ data.total }</span> }
				</div>
				<Button size="xs" preset="ghost" onClick={ onClose }>
					{ __( 'Close', 'storeengine-freemius-connector' ) }
				</Button>
			</div>
			<InlineNotice type="error">{ error }</InlineNotice>
			<Table className={ ! data ? 'opacity-60' : '' }>
				<THead>
					<tr>
						{ 'customers' === kind && (
							<>
								<TH>{ __( 'Customer', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Freemius user', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Since', 'storeengine-freemius-connector' ) }</TH>
							</>
						) }
						{ 'purchases' === kind && (
							<>
								<TH>{ __( 'Customer', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Package', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Freemius status', 'storeengine-freemius-connector' ) }</TH>
							</>
						) }
						{ ( 'payments' === kind || 'refunds' === kind ) && (
							<>
								<TH>{ __( 'Date', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Customer', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Amount', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Freemius id', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'StoreEngine', 'storeengine-freemius-connector' ) }</TH>
							</>
						) }
					</tr>
				</THead>
				<tbody>
					{ data && ! data.items.length && (
						<TR>
							<TD colSpan={ 5 } className="py-8 text-center text-se-subtitle">
								{ __( 'Nothing here.', 'storeengine-freemius-connector' ) }
							</TD>
						</TR>
					) }
					{ ( data?.items || [] ).map( ( r ) => (
						<TR key={ r.id || r.fs_user_id }>
							{ 'customers' === kind && (
								<>
									<TD>
										<div className="font-medium">{ [ r.first_name, r.last_name ].filter( Boolean ).join( ' ' ) || '—' }</div>
										<div className="text-xs text-se-subtitle">{ r.email }</div>
									</TD>
									<TD>#{ r.fs_user_id }</TD>
									<TD className="text-xs">{ shortDate( r.created_at ) }</TD>
								</>
							) }
							{ 'purchases' === kind && (
								<>
									<TD>
										<div className="font-medium">{ [ r.first_name, r.last_name ].filter( Boolean ).join( ' ' ) || '—' }</div>
										<div className="text-xs text-se-subtitle">{ r.email }</div>
									</TD>
									<TD>
										<div>{ r.plan_name || '—' }</div>
										<div className="text-xs text-se-subtitle">
											{ cycleLabel( r.billing_cycle ) } · { money( r.amount, r.currency ) }
											{ ! r.price_id && <span className="ml-1 text-amber-700">· { __( 'not mapped', 'storeengine-freemius-connector' ) }</span> }
										</div>
									</TD>
									<TD>
										<Pill meta={ STATUS_META } value={ r.status } />
									</TD>
								</>
							) }
							{ ( 'payments' === kind || 'refunds' === kind ) && (
								<>
									<TD className="text-xs">{ shortDate( r.created ) }</TD>
									<TD className="text-xs">{ r.email || '—' }</TD>
									<TD>
										{ 'refund' === r.type ? '−' : '' }
										{ money( r.gross + ( 'refund' === r.type ? 0 : r.vat ), r.currency ) }
										{ r.is_renewal && <div className="text-[11px] text-se-subtitle">{ __( 'Renewal', 'storeengine-freemius-connector' ) }</div> }
										{ 'payment' === r.type && ! r.price_id && <div className="text-[11px] text-amber-700">{ __( 'Not mapped', 'storeengine-freemius-connector' ) }</div> }
									</TD>
									<TD className="text-xs">#{ r.fs_payment_id }</TD>
									<TD className="text-xs">
										{ r.se_order_id ? (
											<a className="text-se-primary hover:underline" href={ ( window.sefcData?.orderUrl || '' ) + r.se_order_id }>
												#{ r.se_order_id }
											</a>
										) : (
											'—'
										) }
										{ r.apply_error && <div className="max-w-[220px] text-[11px] text-se-subtitle">{ r.apply_error }</div> }
									</TD>
								</>
							) }
						</TR>
					) ) }
				</tbody>
			</Table>
			<div className="flex items-center justify-end gap-2 px-5 py-3">
				<Button size="xs" preset="outline" disabled={ page <= 1 } onClick={ () => setPage( ( p ) => p - 1 ) }>
					{ __( 'Previous', 'storeengine-freemius-connector' ) }
				</Button>
				<Button size="xs" preset="outline" disabled={ page >= pages } onClick={ () => setPage( ( p ) => p + 1 ) }>
					{ __( 'Next', 'storeengine-freemius-connector' ) }
				</Button>
			</div>
		</Card>
	);
};

const Review = ( { status, refresh, goTo } ) => {
	const [ options, setOptions ] = useState( { customers: true, purchases: true, payments: true, link: false } );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ drill, setDrill ] = useState( null );

	const review = status?.review || {};
	const imp = status?.import || {};
	const s = status?.summary || {};
	const reviewed = ! review.running && !! review.finished_at;

	const counts = {
		customers: s.customers?.new || 0,
		purchases: s.purchases?.new || 0,
		payments: ( s.payments?.new || 0 ) + ( s.refunds?.new || 0 ),
		link: s.purchases?.linkable || 0,
	};
	const selectedTotal = Object.keys( options ).reduce( ( n, k ) => n + ( options[ k ] ? counts[ k ] : 0 ), 0 );

	const run = async ( key, fn ) => {
		setBusy( key );
		setError( '' );
		try {
			await fn();
			await refresh();
		} catch ( e ) {
			setError( errorMessage( e ) );
		}
		setBusy( '' );
	};

	const [ confirming, setConfirming ] = useState( false );

	const accept = () => {
		setConfirming( false );
		run( 'import', () => api.startImport( options ) );
	};

	const CountLine = ( { kind, review: r, value, tone, onClick, children } ) => {
		if ( ! value ) {
			return null;
		}
		const action = onClick || ( r ? () => setDrill( { kind, review: r } ) : null );
		return action ? (
			<button
				type="button"
				onClick={ action }
				className={ cx( 'block w-full cursor-pointer border-0 bg-transparent p-0 text-left text-xs hover:underline', tone || 'text-se-subtitle' ) }
			>
				{ children }
			</button>
		) : (
			<div className={ cx( 'text-xs', tone || 'text-se-subtitle' ) }>{ children }</div>
		);
	};

	return (
		<div className="flex flex-col gap-6">
			<Card>
				<SectionHeader
					title={ __( 'Review what’s new', 'storeengine-freemius-connector' ) }
					description={ __(
						'Before anything is imported, every fetched item is checked against your store. Items already in StoreEngine — including anything StoreEngine’s old Freemius import created — are skipped. Nothing is created until you accept.',
						'storeengine-freemius-connector'
					) }
					actions={
						<Button preset="outline" isLoading={ 'review' === busy } disabled={ review.running || imp.running || status?.fetch?.running } onClick={ () => run( 'review', api.startReview ) }>
							{ reviewed ? __( 'Check again', 'storeengine-freemius-connector' ) : __( 'Check what’s new', 'storeengine-freemius-connector' ) }
						</Button>
					}
				/>

				<InlineNotice type="error" onClose={ () => setError( '' ) }>
					{ error || review.error || imp.error }
				</InlineNotice>

				{ status?.fetch?.running && (
					<InlineNotice type="info">{ __( 'Fetching from Freemius… the check starts automatically when it finishes.', 'storeengine-freemius-connector' ) }</InlineNotice>
				) }

				{ review.running && (
					<div className="flex flex-col gap-2">
						<div className="text-sm">
							{ sprintf(
								/* translators: %s: phase name. */
								__( 'Checking %s…', 'storeengine-freemius-connector' ),
								{ users: __( 'customers', 'storeengine-freemius-connector' ), records: __( 'purchases', 'storeengine-freemius-connector' ), payments: __( 'payments', 'storeengine-freemius-connector' ) }[ review.phase ] || review.phase
							) }
						</div>
						<Bar value={ [ 'users', 'records', 'payments' ].indexOf( review.phase ) } max={ 3 } />
					</div>
				) }

				{ ! review.running && ! review.finished_at && ! status?.fetch?.running && (
					<InlineNotice type="info">
						{ status?.counts?.all
							? __( 'Not checked yet. Click “Check what’s new”.', 'storeengine-freemius-connector' )
							: __( 'Fetch your Freemius data first.', 'storeengine-freemius-connector' ) }
					</InlineNotice>
				) }

				{ reviewed && (
					<div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
						{ KINDS.map( ( k ) => {
							const c = s[ k.key ] || {};
							return (
								<div key={ k.key } className="flex flex-col gap-1 rounded-se border border-se-border bg-white px-4 py-3">
									<div className="text-xs font-medium uppercase tracking-wide text-se-subtitle">{ k.label }</div>
									<button
										type="button"
										className="w-fit cursor-pointer border-0 bg-transparent p-0 text-left text-2xl font-semibold text-se-text hover:underline"
										onClick={ () => setDrill( { kind: k.key, review: 'new' } ) }
									>
										{ c.new || 0 } <span className="text-sm font-normal text-se-subtitle">{ __( 'new', 'storeengine-freemius-connector' ) }</span>
									</button>
									<CountLine kind={ k.key } review="exists" value={ c.exists }>
										{ sprintf(
											/* translators: %d: count. */
											__( '%d already in StoreEngine — skipped', 'storeengine-freemius-connector' ),
											c.exists
										) }
									</CountLine>
									<CountLine kind={ k.key } review="linked" value={ c.linked }>
										{ sprintf(
											/* translators: %d: count. */
											__( '%d linked by this connector', 'storeengine-freemius-connector' ),
											c.linked
										) }
									</CountLine>
									<CountLine kind={ k.key } value={ c.unmapped } tone="text-amber-700" onClick={ () => goTo( 'map' ) }>
										{ sprintf(
											/* translators: %d: count. */
											__( '%d not mapped — map the plan to import', 'storeengine-freemius-connector' ),
											c.unmapped
										) }
									</CountLine>
									<CountLine kind={ k.key } value={ c.unassigned }>
										{ sprintf(
											/* translators: %d: count. */
											__( '%d unassigned licenses (no customer) — skipped', 'storeengine-freemius-connector' ),
											c.unassigned
										) }
									</CountLine>
									<CountLine kind={ k.key } value={ c.shared_key } tone="text-amber-700">
										{ sprintf(
											/* translators: %d: count. */
											__( '%d licenses share a Freemius bundle key — the bundle keeps it, its other products get new keys', 'storeengine-freemius-connector' ),
											c.shared_key
										) }
									</CountLine>
									<CountLine
										kind={ k.key }
										value={ c.reissued }
										tone="text-amber-700"
										onClick={ () => {
											const url = new URL( window.location.href );
											url.searchParams.set( 'tab', 'customers' );
											url.searchParams.set( 'key_reissued', '1' );
											window.location.href = url.toString();
										} }
									>
										{ sprintf(
											/* translators: %d: count. */
											__( '%d bundled licenses got a new key — tell these customers (list & CSV)', 'storeengine-freemius-connector' ),
											c.reissued
										) }
									</CountLine>
									<CountLine kind={ k.key } value={ c.excluded }>
										{ sprintf(
											/* translators: %d: count. */
											__( '%d excluded by status (Connect settings)', 'storeengine-freemius-connector' ),
											c.excluded
										) }
									</CountLine>
									<div className="mt-auto pt-1 text-[11px] text-se-subtitle">{ k.hint }</div>
								</div>
							);
						} ) }
					</div>
				) }
			</Card>

			{ drill && <ItemList kind={ drill.kind } review={ drill.review } onClose={ () => setDrill( null ) } /> }

			{ reviewed && ! imp.running && (
				<Card>
					<SectionHeader
						title={ __( 'Accept & import', 'storeengine-freemius-connector' ) }
						description={ __( 'Choose what to bring in. It runs in the background in small chunks, so you can leave this page.', 'storeengine-freemius-connector' ) }
					/>
					<div className="flex flex-col gap-3">
						<Checkbox
							checked={ options.customers }
							onChange={ ( on ) => setOptions( ( o ) => ( { ...o, customers: on } ) ) }
							label={ sprintf(
								/* translators: %d: count. */
								__( 'New customers (%d)', 'storeengine-freemius-connector' ),
								counts.customers
							) }
						/>
						<Checkbox
							checked={ options.purchases }
							disabled={ ! status?.dependencies_met }
							onChange={ ( on ) => setOptions( ( o ) => ( { ...o, purchases: on } ) ) }
							label={ sprintf(
								/* translators: %d: count. */
								__( 'New subscriptions & licenses (%d) — billed by Freemius, kept in sync', 'storeengine-freemius-connector' ),
								counts.purchases
							) }
						/>
						<Checkbox
							checked={ options.payments }
							disabled={ ! status?.dependencies_met }
							onChange={ ( on ) => setOptions( ( o ) => ( { ...o, payments: on } ) ) }
							label={ sprintf(
								/* translators: %d: count. */
								__( 'Payment history: new orders and refunds (%d)', 'storeengine-freemius-connector' ),
								counts.payments
							) }
						/>
						<div>
							<Checkbox
								checked={ options.link }
								disabled={ ! status?.dependencies_met || ! counts.link }
								onChange={ ( on ) => setOptions( ( o ) => ( { ...o, link: on } ) ) }
								label={ sprintf(
									/* translators: %d: count. */
									__( 'Link already-imported subscriptions to Freemius billing (%d)', 'storeengine-freemius-connector' ),
									counts.link
								) }
							/>
							<p className="m-0 ml-7 mt-1 max-w-3xl text-xs text-se-subtitle">
								{ __( 'Subscriptions created earlier (for example by StoreEngine’s old Freemius import) are switched to “Billed via Freemius”, so StoreEngine stops putting them on hold and keeps them in sync. Nothing new is created for them.', 'storeengine-freemius-connector' ) }
							</p>
						</div>

						{ imp.finished_at && imp.phases?.length > 0 && (
							<InlineNotice type={ imp.errors ? 'warning' : 'success' }>
								{ sprintf(
									/* translators: 1: imported, 2: skipped, 3: errors. */
									__( 'Last import: %1$d imported, %2$d skipped, %3$d with errors.', 'storeengine-freemius-connector' ),
									imp.imported,
									imp.skipped,
									imp.errors
								) }
								{ imp.errors > 0 && ' ' + __( 'Each item’s error is shown in the Customers tab and in the payment lists above.', 'storeengine-freemius-connector' ) }
							</InlineNotice>
						) }

						{ ! confirming ? (
							<div>
								<Button isLoading={ 'import' === busy } disabled={ ! selectedTotal || ! status?.dependencies_met } onClick={ () => setConfirming( true ) }>
									{ sprintf(
										/* translators: %d: number of items. */
										__( 'Accept & import %d item(s)', 'storeengine-freemius-connector' ),
										selectedTotal
									) }
								</Button>
							</div>
						) : (
							<div className="flex flex-col gap-3 rounded-se border border-se-primary bg-se-primary-light p-4" role="alertdialog" aria-live="polite">
								<p className="m-0 text-sm">
									{ sprintf(
										/* translators: %d: number of items. */
										__( 'Import %d new item(s) into StoreEngine? It runs in the background, chunk by chunk. Nothing already in StoreEngine is created again, and no emails are sent to customers.', 'storeengine-freemius-connector' ),
										selectedTotal
									) }
								</p>
								<div className="flex gap-2">
									<Button onClick={ accept }>{ __( 'Yes, import', 'storeengine-freemius-connector' ) }</Button>
									<Button preset="outline" onClick={ () => setConfirming( false ) }>
										{ __( 'Cancel', 'storeengine-freemius-connector' ) }
									</Button>
								</div>
							</div>
						) }
					</div>
				</Card>
			) }

			{ imp.running && (
				<Card>
					<SectionHeader
						title={ __( 'Importing…', 'storeengine-freemius-connector' ) }
						description={ __( 'Runs chunk by chunk in the background. You can leave this page.', 'storeengine-freemius-connector' ) }
						actions={
							<Button preset="outline-danger" isLoading={ 'cancel' === busy } onClick={ () => run( 'cancel', api.cancelImport ) }>
								{ __( 'Stop', 'storeengine-freemius-connector' ) }
							</Button>
						}
					/>
					<div className="flex flex-col gap-4">
						{ ( imp.phases || [] ).map( ( phase, i ) => (
							<div key={ phase } className={ cx( 'flex flex-col gap-1.5', i > imp.phase_index && 'opacity-50' ) }>
								<div className="flex justify-between text-sm">
									<span>{ PHASE_LABELS[ phase ] || phase }</span>
									<span className="text-se-subtitle">
										{ imp.done?.[ phase ] || 0 } / { imp.totals?.[ phase ] || 0 }
									</span>
								</div>
								<Bar value={ imp.done?.[ phase ] || 0 } max={ imp.totals?.[ phase ] || 0 } />
							</div>
						) ) }
						<div className="text-xs text-se-subtitle">
							{ sprintf(
								/* translators: 1: imported, 2: skipped, 3: errors. */
								__( '%1$d imported · %2$d skipped · %3$d errors', 'storeengine-freemius-connector' ),
								imp.imported,
								imp.skipped,
								imp.errors
							) }
						</div>
					</div>
				</Card>
			) }
		</div>
	);
};

export default Review;
