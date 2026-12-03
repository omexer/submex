/**
 * Where other plugins fill Submex screens, through the wp.hooks every plugin on the page shares.
 */
import { addFilter, applyFilters, removeFilter } from '@wordpress/hooks';

export const retentionHooks = Object.freeze( {
	offersTab: 'submex.retention.offersTab',
	reasonStats: 'submex.retention.reasonStats',
	messageTypes: 'submex.retention.messageTypes',
} );

/**
 * `cards`: extra cards at the top of the Overview, e.g. a migration in progress. The filter
 * gets an array and returns it with `{ key, render, order }` items added; `render( { data } )`
 * returns the card and `order` (default 10) sorts them.
 */
export const dashboardHooks = Object.freeze( {
	cards: 'submex.dashboard.cards',
} );

export { addFilter, applyFilters, removeFilter };
