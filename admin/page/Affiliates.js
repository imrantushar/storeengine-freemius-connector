import React, { useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Table, THead, TH, TR, TD } from '@Components/ui';
import { api, errorMessage } from './api';
import { InlineNotice, SectionHeader, money } from './parts';

/**
 * Freemius affiliates CSV (Freemius dashboard → Affiliates → Export) →
 * StoreEngine Affiliate addon. Upload, see what is new, then import chunk by
 * chunk. Existing affiliates are skipped.
 */
const Affiliates = () => {
	const fileRef = useRef();
	const [ preview, setPreview ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ progress, setProgress ] = useState( null );
	const [ notice, setNotice ] = useState( null );

	const upload = async () => {
		const file = fileRef.current?.files?.[ 0 ];
		if ( ! file ) {
			setNotice( { type: 'error', text: __( 'Choose the CSV file first.', 'storeengine-freemius-connector' ) } );
			return;
		}
		setBusy( 'upload' );
		setNotice( null );
		setProgress( null );
		try {
			setPreview( await api.affiliatesUpload( file ) );
		} catch ( e ) {
			setNotice( { type: 'error', text: errorMessage( e ) } );
		}
		setBusy( '' );
	};

	const runImport = async () => {
		setBusy( 'import' );
		setNotice( null );
		const totals = { imported: 0, skipped: 0, errors: [] };
		for ( let chunk = 0; chunk < preview.chunks; chunk++ ) {
			setProgress( { chunk, of: preview.chunks, ...totals } );
			try {
				// One chunk at a time, in order.
				// eslint-disable-next-line no-await-in-loop
				const res = await api.affiliatesImport( preview.token, chunk );
				totals.imported += res.imported;
				totals.skipped += res.skipped;
				totals.errors.push( ...res.errors );
			} catch ( e ) {
				totals.errors.push( errorMessage( e ) );
				break;
			}
		}
		setProgress( { chunk: preview.chunks, of: preview.chunks, ...totals } );
		setNotice( {
			type: totals.errors.length ? 'warning' : 'success',
			text: sprintf(
				/* translators: 1: imported, 2: skipped, 3: errors. */
				__( '%1$d affiliate(s) imported, %2$d skipped (already affiliates), %3$d error(s).', 'storeengine-freemius-connector' ),
				totals.imported,
				totals.skipped,
				totals.errors.length
			),
		} );
		setPreview( null );
		if ( fileRef.current ) {
			fileRef.current.value = '';
		}
		setBusy( '' );
	};

	return (
		<div className="flex flex-col gap-6">
			<Card>
				<SectionHeader
					title={ __( 'Import Freemius affiliates', 'storeengine-freemius-connector' ) }
					description={ __(
						'Upload the affiliates CSV exported from your Freemius dashboard. Each affiliate gets a StoreEngine affiliate account and referral link, with their Freemius balance carried over. People who are already affiliates are skipped.',
						'storeengine-freemius-connector'
					) }
				/>
				<div className="flex flex-wrap items-center gap-3">
					<input ref={ fileRef } type="file" accept=".csv,text/csv" className="text-sm" disabled={ !! busy } />
					<Button preset="outline" isLoading={ 'upload' === busy } disabled={ 'import' === busy } onClick={ upload }>
						{ __( 'Check file', 'storeengine-freemius-connector' ) }
					</Button>
				</div>
				<div className="mt-4">
					<InlineNotice type={ notice?.type } onClose={ () => setNotice( null ) }>
						{ notice?.text }
					</InlineNotice>
				</div>
				{ progress && 'import' === busy && (
					<div className="mt-4 flex flex-col gap-1.5">
						<div className="text-sm">
							{ sprintf(
								/* translators: 1: chunk, 2: total chunks. */
								__( 'Importing chunk %1$d of %2$d…', 'storeengine-freemius-connector' ),
								progress.chunk + 1,
								progress.of
							) }
						</div>
						<div className="h-2 w-full overflow-hidden rounded-full bg-se-bg">
							<div className="h-full rounded-full bg-se-primary transition-all" style={ { width: `${ ( progress.chunk / progress.of ) * 100 }%` } } />
						</div>
					</div>
				) }
				{ progress && progress.errors.length > 0 && 'import' !== busy && (
					<ul className="mt-3 max-h-40 overflow-auto text-xs text-rose-700">
						{ progress.errors.map( ( e, i ) => (
							<li key={ i }>{ e }</li>
						) ) }
					</ul>
				) }
			</Card>

			{ preview && (
				<Card className="p-0">
					<div className="flex flex-wrap items-center justify-between gap-3 border-b border-se-border px-6 py-4">
						<div className="text-sm">
							{ sprintf(
								/* translators: 1: new, 2: existing, 3: total. */
								__( '%1$d new · %2$d already affiliates (skipped) · %3$d rows', 'storeengine-freemius-connector' ),
								preview.new,
								preview.exists,
								preview.total
							) }
						</div>
						<Button isLoading={ 'import' === busy } disabled={ ! preview.new } onClick={ runImport }>
							{ sprintf(
								/* translators: %d: count. */
								__( 'Accept & import %d affiliate(s)', 'storeengine-freemius-connector' ),
								preview.new
							) }
						</Button>
					</div>
					<Table>
						<THead>
							<tr>
								<TH>{ __( 'Affiliate', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Freemius status', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'Balance', 'storeengine-freemius-connector' ) }</TH>
								<TH>{ __( 'In StoreEngine', 'storeengine-freemius-connector' ) }</TH>
							</tr>
						</THead>
						<tbody>
							{ preview.preview.map( ( r ) => (
								<TR key={ r.email }>
									<TD>
										<div className="font-medium">{ r.name || '—' }</div>
										<div className="text-xs text-se-subtitle">{ r.email }</div>
									</TD>
									<TD className="text-sm">{ r.status || '—' }</TD>
									<TD>{ money( r.balance, 'USD' ) }</TD>
									<TD className="text-xs">{ r.exists ? __( 'Already an affiliate — skipped', 'storeengine-freemius-connector' ) : __( 'New', 'storeengine-freemius-connector' ) }</TD>
								</TR>
							) ) }
						</tbody>
					</Table>
					{ preview.total > preview.preview.length && (
						<div className="px-6 py-3 text-xs text-se-subtitle">
							{ sprintf(
								/* translators: %d: count. */
								__( 'Showing the first %d rows.', 'storeengine-freemius-connector' ),
								preview.preview.length
							) }
						</div>
					) }
				</Card>
			) }
		</div>
	);
};

export default Affiliates;
