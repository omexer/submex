/**
 * The Add-ons route: optional features, each a card with an on/off switch.
 *
 * Switching off asks first when the add-on gives a warning (e.g. licensing: customers'
 * sites stop validating). Add-on actions such as "delete all data" ask for a typed phrase.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Badge,
	Button,
	Card,
	Dialog,
	Input,
	Skeleton,
	Switch,
} from '@submex/ui';
import { registerRoute } from '@submex/shell';

export const GRID =
	'sb-grid sb-gap-4 sb-grid-cols-1 sm:sb-grid-cols-2 lg:sb-grid-cols-3';

function Heading() {
	return (
		<div className="sb-mb-6">
			<h2 className="sb-text-2xl sb-font-semibold sb-tracking-tight">
				{ __( 'Add-ons', 'submex' ) }
			</h2>
			<p className="sb-mt-1 sb-text-sm sb-text-muted-foreground">
				{ __(
					'Optional features. An add-on that is off loads nothing; turning it off keeps its data.',
					'submex'
				) }
			</p>
		</div>
	);
}

function Icon( { name, icon } ) {
	const [ broken, setBroken ] = useState( false );

	return (
		<span
			className="sb-grid sb-h-10 sb-w-10 sb-shrink-0 sb-place-items-center sb-overflow-hidden sb-rounded-md sb-bg-accent sb-font-semibold sb-text-primary"
			aria-hidden="true"
		>
			{ icon && ! broken ? (
				<img
					src={ icon }
					alt=""
					width="40"
					height="40"
					onError={ () => setBroken( true ) }
				/>
			) : (
				( name || '?' ).slice( 0, 1 ).toUpperCase()
			) }
		</span>
	);
}

function errorText( error ) {
	return error?.message || __( 'That did not work. Try again.', 'submex' );
}

/**
 * @param {Object}   props
 * @param {Object}   props.addon
 * @param {Function} props.onChange Receives the updated add-on.
 */
export function AddonCard( { addon, onChange } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ confirmOff, setConfirmOff ] = useState( false );
	const [ action, setAction ] = useState( null );
	const [ phrase, setPhrase ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );

	const save = ( enabled ) => {
		setBusy( true );
		setError( '' );
		setNotice( '' );
		return apiFetch( {
			path: `/submex/v1/addons/${ addon.id }`,
			method: 'POST',
			data: { enabled },
		} )
			.then( ( response ) => onChange( response.addon ) )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => {
				setBusy( false );
				setConfirmOff( false );
			} );
	};

	const toggle = ( checked ) => {
		if ( ! checked && addon.disable_warning ) {
			setConfirmOff( true );
			return;
		}
		save( checked );
	};

	const runAction = () => {
		setBusy( true );
		setError( '' );
		return apiFetch( {
			path: `/submex/v1/addons/${ addon.id }/actions/${ action.id }`,
			method: 'POST',
			data: { confirm: phrase },
		} )
			.then( ( response ) => {
				setNotice( response.message );
				if ( response.addon ) {
					onChange( response.addon );
				}
				setAction( null );
			} )
			.catch( ( e ) => setError( errorText( e ) ) )
			.finally( () => setBusy( false ) );
	};

	const openAction = ( item ) => {
		setPhrase( '' );
		setError( '' );
		setAction( item );
	};

	const closeOff = useCallback( () => setConfirmOff( false ), [] );
	const closeAction = useCallback( () => setAction( null ), [] );
	const switchId = `submex-addon-${ addon.id }`;

	let badge = <Badge variant="secondary">{ __( 'Off', 'submex' ) }</Badge>;
	if ( addon.locked ) {
		badge = (
			<Badge variant="outline">
				{ __( 'Requires Submex Pro', 'submex' ) }
			</Badge>
		);
	} else if ( addon.enabled ) {
		badge = <Badge variant="success">{ __( 'On', 'submex' ) }</Badge>;
	}

	const actions = ( addon.actions || [] ).filter( ( a ) => a.available );

	return (
		<Card
			className="sb-flex sb-flex-col sb-gap-3 sb-p-5"
			data-addon={ addon.id }
		>
			<div className="sb-flex sb-items-start sb-gap-3">
				<Icon name={ addon.name } icon={ addon.icon } />
				<div className="sb-min-w-0 sb-flex-1">
					<h3 className="sb-text-sm sb-font-medium">
						<label htmlFor={ switchId }>{ addon.name }</label>
					</h3>
					{ addon.status ? (
						<p className="sb-text-xs sb-text-muted-foreground">
							{ addon.status }
						</p>
					) : null }
				</div>
				<Switch
					id={ switchId }
					checked={ addon.enabled }
					disabled={ addon.locked || busy }
					onCheckedChange={ toggle }
				/>
			</div>
			<p className="sb-text-sm sb-text-muted-foreground">
				{ addon.description }
			</p>
			<div className="sb-mt-auto sb-flex sb-flex-wrap sb-items-center sb-justify-between sb-gap-2">
				{ badge }
				<span className="sb-flex sb-flex-wrap sb-gap-2">
					{ addon.settings_url ? (
						<Button asChild variant="outline" size="sm">
							<a href={ addon.settings_url }>
								{ __( 'Settings', 'submex' ) }
							</a>
						</Button>
					) : null }
					{ actions.map( ( item ) => (
						<Button
							key={ item.id }
							variant="destructive"
							size="sm"
							disabled={ busy }
							onClick={ () => openAction( item ) }
						>
							{ item.label }
						</Button>
					) ) }
				</span>
			</div>
			{ notice ? (
				<p className="sb-text-xs sb-text-success" role="status">
					{ notice }
				</p>
			) : null }
			{ error && ! action ? (
				<p className="sb-text-xs sb-text-destructive" role="alert">
					{ error }
				</p>
			) : null }

			<Dialog
				open={ confirmOff }
				onClose={ closeOff }
				title={ __( 'Turn this add-on off?', 'submex' ) }
				footer={
					<>
						<Button variant="outline" onClick={ closeOff }>
							{ __( 'Keep it on', 'submex' ) }
						</Button>
						<Button
							variant="destructive"
							disabled={ busy }
							onClick={ () => save( false ) }
						>
							{ __( 'Turn off', 'submex' ) }
						</Button>
					</>
				}
			>
				<p>{ addon.disable_warning }</p>
			</Dialog>

			<Dialog
				open={ !! action }
				onClose={ closeAction }
				title={ action?.label || '' }
				footer={
					<>
						<Button variant="outline" onClick={ closeAction }>
							{ __( 'Cancel', 'submex' ) }
						</Button>
						<Button
							variant="destructive"
							disabled={
								busy ||
								( !! action?.confirm &&
									phrase.trim() !== action.confirm )
							}
							onClick={ runAction }
						>
							{ action?.label }
						</Button>
					</>
				}
			>
				{ action?.description ? <p>{ action.description }</p> : null }
				{ action?.confirm ? (
					<div className="sb-mt-3">
						<label
							htmlFor={ `${ switchId }-confirm` }
							className="sb-mb-1 sb-block"
						>
							{ __( 'Type this to confirm:', 'submex' ) }{ ' ' }
							<code>{ action.confirm }</code>
						</label>
						<Input
							id={ `${ switchId }-confirm` }
							value={ phrase }
							onChange={ ( event ) =>
								setPhrase( event.target.value )
							}
							autoComplete="off"
						/>
					</div>
				) : null }
				{ error && action ? (
					<p
						className="sb-mt-2 sb-text-xs sb-text-destructive"
						role="alert"
					>
						{ error }
					</p>
				) : null }
			</Dialog>
		</Card>
	);
}

export function Addons( { onFail } ) {
	const [ addons, setAddons ] = useState( null );

	useEffect( () => {
		apiFetch( { path: '/submex/v1/addons' } )
			.then( ( data ) => setAddons( data.addons ) )
			.catch( () => onFail() );
		// Loaded once: onFail is a new closure on every render.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const replace = ( updated ) =>
		setAddons( ( list ) =>
			list.map( ( a ) => ( a.id === updated.id ? updated : a ) )
		);

	if ( ! addons ) {
		return (
			<div>
				<Heading />
				<div className={ GRID }>
					<Skeleton className="sb-h-40" />
					<Skeleton className="sb-h-40" />
					<Skeleton className="sb-h-40" />
				</div>
			</div>
		);
	}

	return (
		<div>
			<Heading />
			<div className={ GRID }>
				{ addons.map( ( addon ) => (
					<AddonCard
						key={ addon.id }
						addon={ addon }
						onChange={ replace }
					/>
				) ) }
			</div>
		</div>
	);
}

registerRoute( {
	page: 'submex-addons',
	title: __( 'Add-ons', 'submex' ),
	render: ( ctx ) => <Addons onFail={ ctx.fail } />,
} );
