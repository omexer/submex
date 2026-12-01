import { useEffect, useRef } from '@wordpress/element';
import { cn } from '../../lib/utils';

/**
 * A small modal: overlay, focus moved in on open and back on close, Escape and the
 * overlay cancel. Not the native <dialog>, which the admin's test DOM does not support.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Function} props.onClose
 * @param {string}   props.title
 * @param {*}        props.children  Body.
 * @param {*}        props.footer    Buttons.
 * @param {string}   props.className
 */
export function Dialog( {
	open,
	onClose,
	title,
	children,
	footer,
	className,
} ) {
	const panel = useRef( null );
	const opener = useRef( null );

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}

		opener.current = panel.current?.ownerDocument.activeElement;
		const first = panel.current?.querySelector(
			'input, button, [href], select, textarea'
		);
		( first || panel.current )?.focus();

		const onKey = ( event ) => {
			if ( event.key === 'Escape' ) {
				onClose();
			}
		};
		panel.current?.ownerDocument.addEventListener( 'keydown', onKey );

		const doc = panel.current?.ownerDocument;
		return () => {
			doc?.removeEventListener( 'keydown', onKey );
			opener.current?.focus?.();
		};
	}, [ open, onClose ] );

	if ( ! open ) {
		return null;
	}

	return (
		<div className="sb-fixed sb-inset-0 sb-z-[100000] sb-flex sb-items-center sb-justify-center sb-p-4">
			<div
				className="sb-absolute sb-inset-0 sb-bg-black/50"
				aria-hidden="true"
				onClick={ onClose }
			/>
			<div
				ref={ panel }
				role="dialog"
				aria-modal="true"
				aria-label={ title }
				tabIndex={ -1 }
				className={ cn(
					'sb-relative sb-w-full sb-max-w-lg sb-rounded-lg sb-border sb-bg-background sb-p-6 sb-shadow-lg',
					className
				) }
			>
				<h2 className="sb-text-lg sb-font-semibold">{ title }</h2>
				<div className="sb-mt-3 sb-text-sm sb-text-muted-foreground">
					{ children }
				</div>
				{ footer ? (
					<div className="sb-mt-6 sb-flex sb-flex-wrap sb-justify-end sb-gap-2">
						{ footer }
					</div>
				) : null }
			</div>
		</div>
	);
}
