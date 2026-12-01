import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Select, Table, THead, TH, TR, TD } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice, SectionHeader, cycleLabel, money, sitesLabel } from './parts';

/**
 * Map each Freemius plan × pricing × billing cycle to a StoreEngine price.
 * Pick a product per Freemius plan and the best-matching prices are
 * suggested (same interval, then same site limit and amount); every row can
 * still be changed before saving.
 */
const MapPlans = ( { refresh, goTo } ) => {
	const [ rows, setRows ] = useState( null );
	const [ draft, setDraft ] = useState( {} );
	const [ productOptions, setProductOptions ] = useState( [] );
	const [ prices, setPrices ] = useState( {} );
	const [ searching, setSearching ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	// Rows where the suggestion wasn't certain — the admin must choose.
	const [ needsChoice, setNeedsChoice ] = useState( {} );
	const searchTimer = useRef();

	const loadPrices = useCallback( async ( productId ) => {
		if ( ! productId ) {
			return [];
		}
		const list = await api.prices( productId );
		setPrices( ( p ) => ( { ...p, [ productId ]: list } ) );
		return list;
	}, [] );

	const mergeProducts = ( list ) =>
		setProductOptions( ( prev ) => {
			const byId = new Map( prev.map( ( o ) => [ o.value, o ] ) );
			list.forEach( ( o ) => byId.set( o.value, o ) );
			return [ ...byId.values() ];
		} );

	const load = useCallback( async () => {
		try {
			const data = await api.map();
			setRows( data );
			const initial = {};
			data.forEach( ( r ) => {
				initial[ r.key ] = { product_id: r.product_id, price_id: r.price_id };
			} );
			setDraft( initial );

			const productIds = [ ...new Set( data.map( ( r ) => r.product_id ).filter( Boolean ) ) ];
			mergeProducts(
				data
					.filter( ( r ) => r.product_id )
					.map( ( r ) => ( { value: r.product_id, label: r.product_name || `#${ r.product_id }` } ) )
			);
			productIds.forEach( loadPrices );
			mergeProducts( await api.products( '' ) );
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
			setRows( [] );
		}
	}, [ loadPrices ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const onSearch = ( q ) => {
		clearTimeout( searchTimer.current );
		searchTimer.current = setTimeout( async () => {
			setSearching( true );
			try {
				mergeProducts( await api.products( q ) );
			} finally {
				setSearching( false );
			}
		}, 300 );
	};

	const plans = useMemo( () => {
		const groups = new Map();
		( rows || [] ).forEach( ( r ) => {
			if ( ! groups.has( r.fs_plan_id ) ) {
				groups.set( r.fs_plan_id, {
					id: r.fs_plan_id,
					name: r.plan_name,
					deleted: false,
					productId: r.fs_product_id,
					productTitle: r.product_title,
					rows: [],
				} );
			}
			const g = groups.get( r.fs_plan_id );
			g.rows.push( r );
			g.name = g.name || r.plan_name;
			g.deleted = g.deleted || r.plan_deleted;
		} );
		return [ ...groups.values() ];
	}, [ rows ] );

	// Freemius product → its plans, so a "Lifetime" plan is never ambiguous.
	const products = useMemo( () => {
		const byId = new Map();
		plans.forEach( ( plan ) => {
			if ( ! byId.has( plan.productId ) ) {
				byId.set( plan.productId, { id: plan.productId, title: plan.productTitle, plans: [] } );
			}
			byId.get( plan.productId ).plans.push( plan );
		} );
		return [ ...byId.values() ].sort( ( a, b ) => ( a.title || '' ).localeCompare( b.title || '' ) );
	}, [ plans ] );

	const planProduct = ( plan ) => {
		const ids = [ ...new Set( plan.rows.map( ( r ) => draft[ r.key ]?.product_id ).filter( Boolean ) ) ];
		return 1 === ids.length ? ids[ 0 ] : '';
	};

	const choosePlanProduct = async ( plan, productId ) => {
		setNotice( null );
		if ( ! productId ) {
			setDraft( ( d ) => {
				const next = { ...d };
				plan.rows.forEach( ( r ) => ( next[ r.key ] = { product_id: null, price_id: null } ) );
				return next;
			} );
			return;
		}
		await loadPrices( productId );
		const suggestions = await api.suggest( productId, plan.id );
		const byKey = Object.fromEntries( suggestions.map( ( s ) => [ s.key, s ] ) );
		// Only fill in confident matches; leave the rest for the admin.
		setDraft( ( d ) => {
			const next = { ...d };
			plan.rows.forEach( ( r ) => {
				const sug = byKey[ r.key ];
				next[ r.key ] = { product_id: productId, price_id: sug?.confident ? sug.price_id : null };
			} );
			return next;
		} );
		setNeedsChoice( ( prev ) => {
			const next = { ...prev };
			plan.rows.forEach( ( r ) => {
				const sug = byKey[ r.key ];
				next[ r.key ] = ! sug ? 'none' : sug.confident ? false : 'unsure';
			} );
			return next;
		} );
		const none = plan.rows.filter( ( r ) => ! byKey[ r.key ] ).length;
		const unsure = plan.rows.filter( ( r ) => byKey[ r.key ] && ! byKey[ r.key ].confident ).length;
		if ( none || unsure ) {
			setNotice( {
				type: 'warning',
				text: [
					unsure
						? sprintf(
								/* translators: %d: number of rows. */
								__( '%d package(s) need you to choose the price: several prices fit, or nothing but the billing interval matches.', 'storeengine-freemius-connector' ),
								unsure
						  )
						: '',
					none
						? sprintf(
								/* translators: %d: number of rows. */
								__( '%d package(s) have no price with the same billing interval on that product — add one to the product, then pick it.', 'storeengine-freemius-connector' ),
								none
						  )
						: '',
				]
					.filter( Boolean )
					.join( ' ' ),
			} );
		}
	};

	const changed = ( rows || [] ).filter(
		( r ) =>
			( draft[ r.key ]?.product_id || null ) !== ( r.product_id || null ) ||
			( draft[ r.key ]?.price_id || null ) !== ( r.price_id || null )
	);

	const save = async () => {
		setSaving( true );
		setNotice( null );
		try {
			const res = await api.saveMap(
				changed.map( ( r ) => ( {
					fs_product_id: r.fs_product_id,
					fs_plan_id: r.fs_plan_id,
					fs_pricing_id: r.fs_pricing_id,
					billing_cycle: r.billing_cycle,
					product_id: draft[ r.key ]?.product_id || 0,
					price_id: draft[ r.key ]?.price_id || 0,
				} ) )
			);
			setRows( res.rows );
			setNotice( {
				type: 'success',
				/* translators: %d: number of mappings. */
				text: sprintf( __( '%d mapping(s) saved. Customers on those plans now point to the chosen prices.', 'storeengine-freemius-connector' ), res.saved ),
			} );
			refresh();
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setSaving( false );
	};

	if ( null === rows ) {
		return <div className="text-sm text-se-subtitle">{ __( 'Loading…', 'storeengine-freemius-connector' ) }</div>;
	}

	if ( ! rows.length ) {
		return (
			<Card>
				<InlineNotice type="info">
					{ __( 'Nothing to map yet. Fetch your Freemius data first.', 'storeengine-freemius-connector' ) }{ ' ' }
					<button type="button" className="underline" onClick={ () => goTo( 'fetch' ) }>
						{ __( 'Go to Fetch', 'storeengine-freemius-connector' ) }
					</button>
				</InlineNotice>
			</Card>
		);
	}

	const unmapped = rows.filter( ( r ) => ! draft[ r.key ]?.price_id ).length;

	return (
		<div className="flex flex-col gap-6">
			<Card>
				<SectionHeader
					title={ __( 'Map Freemius plans to StoreEngine prices', 'storeengine-freemius-connector' ) }
					description={ __(
						'Freemius plans rarely match your StoreEngine products one to one. Choose the product for each plan: a price is filled in only when it clearly matches (same billing interval and site limit, plus the same amount or the plan’s name in the price name). Check every row before saving.',
						'storeengine-freemius-connector'
					) }
					actions={
						<Button isLoading={ saving } disabled={ ! changed.length } onClick={ save }>
							{ changed.length
								? sprintf(
										/* translators: %d: number of changes. */
										__( 'Save %d change(s)', 'storeengine-freemius-connector' ),
										changed.length
								  )
								: __( 'Saved', 'storeengine-freemius-connector' ) }
						</Button>
					}
				/>
				<InlineNotice type={ notice?.type } onClose={ () => setNotice( null ) }>
					{ notice?.text }
				</InlineNotice>
				{ unmapped > 0 && ! notice && (
					<InlineNotice type="warning">
						{ sprintf(
							/* translators: %d: number of packages. */
							__( '%d package(s) are not mapped yet. Their customers stay in the list but cannot be created in StoreEngine.', 'storeengine-freemius-connector' ),
							unmapped
						) }
					</InlineNotice>
				) }
			</Card>

			{ products.map( ( product ) => (
				<section key={ product.id } className="flex flex-col gap-4">
					<div className="flex items-baseline gap-2 border-0 border-b border-solid border-se-border pb-2">
						<h3 className="m-0 text-base font-semibold text-se-text">
							{ product.title || sprintf(
								/* translators: %d: Freemius product id. */
								__( 'Freemius product #%d', 'storeengine-freemius-connector' ),
								product.id
							) }
						</h3>
						<span className="text-xs text-se-subtitle">
							{ sprintf(
								/* translators: 1: product id, 2: number of plans. */
								__( '#%1$d · %2$d plan(s)', 'storeengine-freemius-connector' ),
								product.id,
								product.plans.length
							) }
						</span>
					</div>
			{ product.plans.map( ( plan ) => (
				<Card key={ plan.id } className="p-0">
					<div className="flex flex-wrap items-center justify-between gap-3 border-b border-se-border px-6 py-4">
						<div>
							<div className="flex items-center gap-2 text-base font-semibold text-se-text">
								{ plan.name || sprintf(
									/* translators: %d: Freemius plan id. */
									__( 'Plan #%d', 'storeengine-freemius-connector' ),
									plan.id
								) }
								{ plan.deleted && (
									<span
										className="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700"
										title={ __( 'This plan or its pricing no longer exists in Freemius, but customers still hold licenses on it. Site limits come from their licenses.', 'storeengine-freemius-connector' ) }
									>
										{ __( 'Deleted in Freemius', 'storeengine-freemius-connector' ) }
									</span>
								) }
							</div>
							<div className="text-xs text-se-subtitle">
								{ sprintf(
									/* translators: 1: Freemius plan id, 2: number of customers. */
									__( 'Freemius plan #%1$d · %2$d purchase(s)', 'storeengine-freemius-connector' ),
									plan.id,
									plan.rows.reduce( ( n, r ) => n + r.total, 0 )
								) }
							</div>
						</div>
						<div className="w-full sm:w-80">
							<Select
								isClearable
								isLoading={ searching }
								placeholder={ __( 'StoreEngine product…', 'storeengine-freemius-connector' ) }
								options={ productOptions }
								value={ planProduct( plan ) }
								onInputChange={ onSearch }
								onChange={ ( v ) => choosePlanProduct( plan, v ? Number( v ) : 0 ) }
							/>
						</div>
					</div>
					<Table>
						<THead>
							<tr>
								<TH>{ __( 'Freemius package', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Freemius price', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Customers', 'storeengine-freemius-connector' ) }</TH>
								<TH className="w-[40%]">{ __( 'StoreEngine price', 'storeengine-freemius-connector' ) }</TH>
							</tr>
						</THead>
						<tbody>
							{ plan.rows.map( ( r ) => {
								const d = draft[ r.key ] || {};
								// A row can be added after the plan's product was chosen (e.g. a
								// payment-only package): fall back to the plan's product.
								const rowProduct = d.product_id || planProduct( plan ) || null;
								const options = rowProduct ? prices[ rowProduct ] || [] : [];
								const flag = needsChoice[ r.key ];
								return (
									<TR key={ r.key }>
										<TD>
											<div className="font-medium">{ sitesLabel( r.licenses ) }</div>
											<div className="text-xs text-se-subtitle">
												{ r.plan_only
													? __( 'Bundled license — no Freemius pricing', 'storeengine-freemius-connector' )
													: `${ cycleLabel( r.billing_cycle ) } · #${ r.fs_pricing_id }` }
											</div>
										</TD>
										<TD>
											{ null === r.fs_amount ? (
												<span className="text-se-subtitle" title={ __( 'Freemius has no price for this billing cycle on this pricing (e.g. licenses issued by a deal or by hand).', 'storeengine-freemius-connector' ) }>
													{ __( 'No list price', 'storeengine-freemius-connector' ) }
												</span>
											) : (
												money( r.fs_amount, r.currency )
											) }
										</TD>
										<TD>
											{ r.payments_only ? (
												<div className="text-sm" title={ __( 'No current purchase uses this package (e.g. the license was upgraded later), but past payments do. Map it so those payments can be imported.', 'storeengine-freemius-connector' ) }>
													{ __( 'Payment history only', 'storeengine-freemius-connector' ) }
												</div>
											) : (
											<div className="text-sm">
												{ sprintf(
													/* translators: %d: count. */
													__( '%d live', 'storeengine-freemius-connector' ),
													r.live
												) }
											</div>
											) }
											<div className="text-xs text-se-subtitle">
												{ sprintf(
													/* translators: 1: cancelled count, 2: expired count. */
													__( '%1$d cancelled · %2$d expired', 'storeengine-freemius-connector' ),
													r.cancelled,
													r.expired
												) }
												{ r.payments > 0 && ` · ${ sprintf(
													/* translators: %d: count. */
													__( '%d payment(s)', 'storeengine-freemius-connector' ),
													r.payments
												) }` }
											</div>
										</TD>
										<TD>
											<Select
												isClearable
												isDisabled={ ! rowProduct }
												placeholder={
													rowProduct
														? __( 'Choose a price…', 'storeengine-freemius-connector' )
														: __( 'Pick the plan’s product first', 'storeengine-freemius-connector' )
												}
												options={ options }
												value={ d.price_id || '' }
												onChange={ ( v ) => {
													setDraft( ( prev ) => ( {
														...prev,
														[ r.key ]: { product_id: rowProduct, price_id: v ? Number( v ) : null },
													} ) );
													setNeedsChoice( ( prev ) => ( { ...prev, [ r.key ]: false } ) );
												} }
											/>
											{ flag && ! d.price_id && (
												<div className="mt-1 text-[11px] text-amber-700">
													{ 'none' === flag
														? __( 'No price with this billing interval on the product.', 'storeengine-freemius-connector' )
														: __( 'Choose the price — no certain match.', 'storeengine-freemius-connector' ) }
												</div>
											) }
										</TD>
									</TR>
								);
							} ) }
						</tbody>
					</Table>
				</Card>
			) ) }
				</section>
			) ) }
		</div>
	);
};

export default MapPlans;
