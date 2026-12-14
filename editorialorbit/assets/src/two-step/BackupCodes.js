/**
 * Ten backup codes in a two-column monospace grid with Download as text, Copy and Print.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@editorialorbit/ui';
import { backupCodesFile, backupCodesFileName } from './utils';

/**
 * @param {Object}   props
 * @param {string[]} props.codes    Codes as shown (`xxxxx-xxxxx`).
 * @param {string}   props.siteName Site name.
 */
export function BackupCodes( { codes, siteName } ) {
	const [ copied, setCopied ] = useState( false );
	const text = backupCodesFile( siteName, codes );

	const download = () => {
		const url = window.URL.createObjectURL(
			new window.Blob( [ text ], { type: 'text/plain' } )
		);
		const link = document.createElement( 'a' );
		link.href = url;
		link.download = backupCodesFileName( siteName );
		document.body.appendChild( link );
		link.click();
		link.remove();
		window.setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
	};

	const print = () => {
		const frame = window.open( '', '_blank', 'width=480,height=640' );
		if ( ! frame ) {
			return;
		}
		const pre = frame.document.createElement( 'pre' );
		pre.style.font = '14px/1.6 ui-monospace, monospace';
		pre.textContent = text;
		frame.document.body.appendChild( pre );
		frame.focus();
		frame.print();
		frame.close();
	};

	return (
		<div className="eo-backup-codes">
			<p className="eo-backup-codes__lead">
				{ __(
					'Save these backup codes. Each one works once if you lose your phone.',
					'editorialorbit'
				) }
			</p>
			<ol
				className="eo-backup-codes__grid"
				aria-label={ __( 'Backup codes', 'editorialorbit' ) }
			>
				{ codes.map( ( code ) => (
					<li key={ code }>
						<code>{ code }</code>
					</li>
				) ) }
			</ol>
			<div className="eo-backup-codes__actions">
				<Button variant="secondary" size="sm" onClick={ download }>
					{ __( 'Download as text', 'editorialorbit' ) }
				</Button>
				<Button
					variant="secondary"
					size="sm"
					onClick={ () => {
						window.navigator.clipboard?.writeText(
							codes.join( '\n' )
						);
						setCopied( true );
						window.setTimeout( () => setCopied( false ), 2000 );
					} }
				>
					{ copied
						? __( 'Copied', 'editorialorbit' )
						: __( 'Copy', 'editorialorbit' ) }
				</Button>
				<Button variant="secondary" size="sm" onClick={ print }>
					{ __( 'Print', 'editorialorbit' ) }
				</Button>
			</div>
		</div>
	);
}
