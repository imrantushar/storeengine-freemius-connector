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
				groups.set( r.fs_plan_id, { id: r.fs_plan_id, name: r.plan_name, rows: [] } );
			}
			groups.get( r.fs_plan_id ).rows.push( r );
		} );
		return [ ...groups.values() ];
	}, [ rows ] );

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
		setDraft( ( d ) => {
			const next = { ...d };
			plan.rows.forEach( ( r ) => {
				next[ r.key ] = { product_id: productId, price_id: byKey[ r.key ]?.price_id || null };
			} );
			return next;
		} );
		const missing = plan.rows.filter( ( r ) => ! byKey[ r.key ] ).length;
		if ( missing ) {
			setNotice( {
				type: 'warning',
				text: sprintf(
					/* translators: %d: number of rows. */
					__( '%d pricing row(s) have no price with the same billing interval on that product. Pick one by hand or add the price to the product.', 'storeengine-freemius-connector' ),
					missing
				),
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
						'Freemius plans rarely match your StoreEngine products one to one. Choose the product for each plan; the price with the same billing interval, site limit and amount is suggested for every package customers bought.',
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

			{ plans.map( ( plan ) => (
				<Card key={ plan.id } className="p-0">
					<div className="flex flex-wrap items-center justify-between gap-3 border-b border-se-border px-6 py-4">
						<div>
							<div className="text-base font-semibold text-se-text">
								{ plan.name || `#${ plan.id }` }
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
								const options = d.product_id ? prices[ d.product_id ] || [] : [];
								return (
									<TR key={ r.key }>
										<TD>
											<div className="font-medium">{ sitesLabel( r.licenses ) }</div>
											<div className="text-xs text-se-subtitle">
												{ cycleLabel( r.billing_cycle ) } · #{ r.fs_pricing_id }
											</div>
										</TD>
										<TD>{ money( r.fs_amount, r.currency ) }</TD>
										<TD>
											<div className="text-sm">
												{ sprintf(
													/* translators: %d: count. */
													__( '%d live', 'storeengine-freemius-connector' ),
													r.live
												) }
											</div>
											<div className="text-xs text-se-subtitle">
												{ sprintf(
													/* translators: 1: cancelled count, 2: expired count. */
													__( '%1$d cancelled · %2$d expired', 'storeengine-freemius-connector' ),
													r.cancelled,
													r.expired
												) }
											</div>
										</TD>
										<TD>
											<Select
												isClearable
												isDisabled={ ! d.product_id }
												placeholder={
													d.product_id
														? __( 'Choose a price…', 'storeengine-freemius-connector' )
														: __( 'Pick the plan’s product first', 'storeengine-freemius-connector' )
												}
												options={ options }
												value={ d.price_id || '' }
												onChange={ ( v ) =>
													setDraft( ( prev ) => ( {
														...prev,
														[ r.key ]: { ...prev[ r.key ], price_id: v ? Number( v ) : null },
													} ) )
												}
											/>
										</TD>
									</TR>
								);
							} ) }
						</tbody>
					</Table>
				</Card>
			) ) }
		</div>
	);
};

export default MapPlans;
