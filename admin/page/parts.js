import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { cx } from '@Components/ui';

export const STATUS_META = {
	active: {
		label: __( 'Active', 'storeengine-freemius-connector' ),
		cls: 'bg-emerald-50 text-emerald-700 border-emerald-200',
	},
	trial: {
		label: __( 'Trial', 'storeengine-freemius-connector' ),
		cls: 'bg-sky-50 text-sky-700 border-sky-200',
	},
	past_due: {
		label: __( 'Past due', 'storeengine-freemius-connector' ),
		cls: 'bg-amber-50 text-amber-700 border-amber-200',
	},
	cancelled: {
		label: __( 'Cancelled', 'storeengine-freemius-connector' ),
		cls: 'bg-rose-50 text-rose-700 border-rose-200',
	},
	expired: {
		label: __( 'Expired', 'storeengine-freemius-connector' ),
		cls: 'bg-gray-100 text-gray-600 border-gray-200',
	},
	lifetime: {
		label: __( 'Lifetime', 'storeengine-freemius-connector' ),
		cls: 'bg-violet-50 text-violet-700 border-violet-200',
	},
	non_renewing: {
		label: __( 'Non-renewing', 'storeengine-freemius-connector' ),
		cls: 'bg-orange-50 text-orange-700 border-orange-200',
	},
	replaced: {
		label: __( 'Replaced', 'storeengine-freemius-connector' ),
		cls: 'bg-gray-50 text-gray-500 border-gray-200',
	},
};

export const APPLY_META = {
	pending: {
		label: __( 'Not applied', 'storeengine-freemius-connector' ),
		cls: 'bg-gray-50 text-gray-600 border-gray-200',
	},
	applied: {
		label: __( 'In StoreEngine', 'storeengine-freemius-connector' ),
		cls: 'bg-emerald-50 text-emerald-700 border-emerald-200',
	},
	skipped: {
		label: __( 'Skipped', 'storeengine-freemius-connector' ),
		cls: 'bg-amber-50 text-amber-700 border-amber-200',
	},
	error: {
		label: __( 'Error', 'storeengine-freemius-connector' ),
		cls: 'bg-rose-50 text-rose-700 border-rose-200',
	},
};

export const Pill = ( { meta, value, title } ) => {
	const m = meta[ value ] || { label: value || '—', cls: '' };
	return (
		<span
			title={ title }
			className={ cx(
				'inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
				m.cls
			) }
		>
			{ m.label }
		</span>
	);
};

export const cycleLabel = ( cycle ) => {
	const c = Number( cycle );
	if ( 0 === c ) {
		return __( 'Lifetime', 'storeengine-freemius-connector' );
	}
	if ( 1 === c ) {
		return __( 'Monthly', 'storeengine-freemius-connector' );
	}
	if ( 12 === c ) {
		return __( 'Annual', 'storeengine-freemius-connector' );
	}
	/* translators: %d: number of months. */
	return sprintf( __( 'Every %d months', 'storeengine-freemius-connector' ), c );
};

export const sitesLabel = ( n ) => {
	if ( null === n || undefined === n || 0 === Number( n ) ) {
		return __( 'Unlimited sites', 'storeengine-freemius-connector' );
	}
	/* translators: %d: number of sites. */
	return sprintf( __( '%d site(s)', 'storeengine-freemius-connector' ), Number( n ) );
};

export const money = ( amount, currency ) => {
	if ( null === amount || undefined === amount ) {
		return '—';
	}
	try {
		return new Intl.NumberFormat( undefined, {
			style: 'currency',
			currency: ( currency || 'USD' ).toUpperCase(),
		} ).format( amount );
	} catch ( e ) {
		return `${ amount } ${ currency || '' }`;
	}
};

export const shortDate = ( value ) => {
	if ( ! value ) {
		return '—';
	}
	const d = new Date( value.replace( ' ', 'T' ) + 'Z' );
	return Number.isNaN( d.getTime() )
		? value
		: d.toLocaleDateString( undefined, {
				year: 'numeric',
				month: 'short',
				day: 'numeric',
		  } );
};

export const InlineNotice = ( { type = 'info', children, onClose } ) => {
	if ( ! children ) {
		return null;
	}
	const cls = {
		info: 'bg-sky-50 border-sky-200 text-sky-800',
		success: 'bg-emerald-50 border-emerald-200 text-emerald-800',
		warning: 'bg-amber-50 border-amber-200 text-amber-800',
		error: 'bg-rose-50 border-rose-200 text-rose-800',
	}[ type ];
	return (
		<div
			role={ 'error' === type ? 'alert' : 'status' }
			className={ cx(
				'flex items-start justify-between gap-3 rounded-se border px-4 py-3 text-sm',
				cls
			) }
		>
			<div>{ children }</div>
			{ onClose && (
				<button
					type="button"
					className="opacity-60 hover:opacity-100"
					aria-label={ __( 'Dismiss', 'storeengine-freemius-connector' ) }
					onClick={ onClose }
				>
					✕
				</button>
			) }
		</div>
	);
};

export const StatCard = ( { label, value, hint } ) => (
	<div className="rounded-se border border-se-border bg-white px-4 py-3">
		<div className="text-xs font-medium uppercase tracking-wide text-se-subtitle">
			{ label }
		</div>
		<div className="mt-1 text-2xl font-semibold text-se-text">
			{ value }
		</div>
		{ hint && <div className="mt-0.5 text-xs text-se-subtitle">{ hint }</div> }
	</div>
);

export const SectionHeader = ( { title, description, actions } ) => (
	<div className="mb-4 flex flex-wrap items-start justify-between gap-3">
		<div>
			<h2 className="m-0 text-base font-semibold text-se-text">{ title }</h2>
			{ description && (
				<p className="m-0 mt-1 max-w-3xl text-sm text-se-subtitle">
					{ description }
				</p>
			) }
		</div>
		{ actions && <div className="flex flex-wrap gap-2">{ actions }</div> }
	</div>
);
