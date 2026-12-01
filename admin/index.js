import { createRoot } from '@wordpress/element';
import FreemiusConnector from './page/ConnectorPage';
import './tailwind.css';

/**
 * Mount the connector app on its own top-level admin page
 * (Connector::render_page() prints #sefc-root).
 */
const mount = () => {
	const el = document.getElementById( 'sefc-root' );
	if ( el ) {
		createRoot( el ).render( <FreemiusConnector /> );
	}
};

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
