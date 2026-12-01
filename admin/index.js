import { addFilter } from '@wordpress/hooks';
import { createElement } from '@wordpress/element';
import FreemiusConnector from './page/ConnectorPage';
import './tailwind.css';

/**
 * Register the Freemius Connector page into StoreEngine's admin app.
 *
 * StoreEngine's BackendDashboard exposes the `storeengine.admin.pages` filter
 * (route key → render fn); the key matches the `?page=` slug the PHP side adds
 * to the StoreEngine menu (Connector::PAGE_SLUG).
 */
addFilter(
	'storeengine.admin.pages',
	'storeengine-freemius-connector/page',
	( pages ) => ( {
		...pages,
		'storeengine-freemius-connector': () => createElement( FreemiusConnector ),
	} )
);
