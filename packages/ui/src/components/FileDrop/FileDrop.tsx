/**
 * FileDrop (components/file-drop.md): add files by dropping them or with the Choose
 * files button (dragging is never the only way, WCAG 2.5.7).
 *
 * Files are checked against `accept` and `maxSize` before `onFiles` gets them; each
 * rejected file shows an inline reason and the valid ones go on (EO-DS-004,
 * TC-DS-004j). The caller uploads and passes `items` back as rows with progress, an
 * error and Try again; start, finish and errors are announced.
 */
import { forwardRef, useEffect, useId, useRef, useState } from 'react';
import type { DragEvent, HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { IconClose, IconFile, IconUpload, iconDefaults } from '../../icons';
import {
	useAnnounce,
	useDateAdapter,
	useMessages,
} from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { ProgressBar } from '../../primitives/ProgressBar';
import './FileDrop.css';

export interface FileDropItem {
	id: string;
	name: string;
	/** Bytes. */
	size: number;
	/** 0–100 while uploading; omitted when done. */
	progress?: number;
	/** The reason it failed ("Couldn't upload. Try again."). */
	error?: string;
}

export interface FileDropProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	/** MIME types (`application/pdf`, `image/*`) or extensions (`.docx`). */
	accept?: string[];
	/** Bytes; checked before upload. */
	maxSize?: number;
	multiple?: boolean;
	/** Valid files only; the caller uploads. */
	onFiles?: ( files: File[] ) => void;
	/** Rows under the zone. */
	items?: FileDropItem[];
	onRemove?: ( id: string ) => void;
	onRetry?: ( id: string ) => void;
	variant?: 'zone' | 'button' | 'page-overlay';
	/** The rules line; built from `accept` and `maxSize` when omitted. */
	rules?: string;
	disabled?: boolean;
	/** `page-overlay`: the panel that files are dragged over. */
	children?: ReactNode;
	/** Appended to `eo-file-drop`; the ref is forwarded to the root. */
	className?: string;
}

const TYPE_NAMES: Record< string, string > = {
	'application/pdf': 'PDF',
	'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
		'DOCX',
	'application/msword': 'DOC',
	'image/png': 'PNG',
	'image/jpeg': 'JPG',
	'image/gif': 'GIF',
	'image/webp': 'WebP',
	'image/svg+xml': 'SVG',
	'text/csv': 'CSV',
	'text/plain': 'TXT',
};

/** "PDF", "DOCX", "Images" … for the rules line and errors. */
const typeName = ( type: string ): string => {
	if ( type.startsWith( '.' ) ) {
		return type.slice( 1 ).toUpperCase();
	}
	if ( type.endsWith( '/*' ) ) {
		const kind = type.slice( 0, -2 );
		return kind.charAt( 0 ).toUpperCase() + kind.slice( 1 );
	}
	return TYPE_NAMES[ type ] ?? type;
};

/** Whether `file` matches one of `accept` (MIME, wildcard or extension). */
export function fileMatches( file: File, accept: string[] ): boolean {
	if ( ! accept.length ) {
		return true;
	}
	const name = file.name.toLowerCase();
	const type = file.type.toLowerCase();
	return accept.some( ( rule ) => {
		const value = rule.trim().toLowerCase();
		if ( value.startsWith( '.' ) ) {
			return name.endsWith( value );
		}
		if ( value.endsWith( '/*' ) ) {
			return type.startsWith( value.slice( 0, -1 ) );
		}
		return type === value;
	} );
}

export const FileDrop = forwardRef< HTMLDivElement, FileDropProps >(
	function FileDrop(
		{
			accept = [],
			maxSize,
			multiple = true,
			onFiles,
			items = [],
			onRemove,
			onRetry,
			variant = 'zone',
			rules,
			disabled = false,
			children,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const { locale } = useDateAdapter();
		const inputRef = useRef< HTMLInputElement | null >( null );
		const rulesId = useId();
		const [ dragging, setDragging ] = useState( false );
		const [ rejected, setRejected ] = useState< string[] >( [] );
		const depth = useRef( 0 );

		const list = ( values: string[] ) => {
			try {
				return new Intl.ListFormat( locale, {
					type: 'disjunction',
				} ).format( values );
			} catch {
				return values.join( ', ' );
			}
		};
		const sizeText = ( bytes: number ) => {
			const megabytes = bytes / ( 1024 * 1024 );
			const [ value, unit ] =
				megabytes >= 1
					? [ megabytes, 'megabyte' ]
					: [ bytes / 1024, 'kilobyte' ];
			return new Intl.NumberFormat( locale, {
				style: 'unit',
				unit,
				unitDisplay: 'short',
				maximumFractionDigits: 1,
			} ).format( value );
		};
		const types = list( [ ...new Set( accept.map( typeName ) ) ] );
		let rulesText = rules;
		if ( rulesText === undefined && accept.length && maxSize ) {
			rulesText = formatMessage( messages.fileRules, {
				types,
				size: sizeText( maxSize ),
			} );
		} else if ( rulesText === undefined && maxSize ) {
			rulesText = formatMessage( messages.fileRulesSize, {
				size: sizeText( maxSize ),
			} );
		} else if ( rulesText === undefined && accept.length ) {
			rulesText = types;
		}

		const take = ( incoming: File[] ) => {
			if ( disabled ) {
				return;
			}
			const files = multiple ? incoming : incoming.slice( 0, 1 );
			const errors: string[] = [];
			const valid = files.filter( ( file ) => {
				if ( ! fileMatches( file, accept ) ) {
					errors.push(
						formatMessage( messages.fileWrongType, {
							name: file.name,
							types,
						} )
					);
					return false;
				}
				if ( maxSize && file.size > maxSize ) {
					errors.push(
						formatMessage( messages.fileTooLarge, {
							size: sizeText( maxSize ),
						} )
					);
					return false;
				}
				return true;
			} );
			setRejected( errors );
			errors.forEach( ( error ) => announce( error, 'assertive' ) );
			if ( valid.length ) {
				onFiles?.( valid );
			}
		};

		// Announce uploads starting, finishing and failing (file-drop.md).
		const seen = useRef( new Map< string, string >() );
		useEffect( () => {
			const next = new Map< string, string >();
			for ( const item of items ) {
				let state = 'done';
				if ( item.error ) {
					state = 'error';
				} else if (
					item.progress !== undefined &&
					item.progress < 100
				) {
					state = 'uploading';
				}
				const before = seen.current.get( item.id );
				if ( before !== state ) {
					if ( state === 'uploading' && ! before ) {
						announce(
							formatMessage( messages.fileUploading, {
								name: item.name,
							} ),
							'polite'
						);
					} else if ( state === 'done' && before === 'uploading' ) {
						announce(
							formatMessage( messages.fileUploaded, {
								name: item.name,
							} ),
							'polite'
						);
					} else if ( state === 'error' ) {
						announce(
							formatMessage( messages.fileFailed, {
								name: item.name,
							} ),
							'assertive'
						);
					}
				}
				next.set( item.id, state );
			}
			seen.current = next;
		}, [ items, announce, messages ] );

		const dragProps = {
			onDragEnter: ( event: DragEvent ) => {
				if (
					disabled ||
					! event.dataTransfer?.types?.includes( 'Files' )
				) {
					return;
				}
				event.preventDefault();
				depth.current += 1;
				setDragging( true );
			},
			onDragOver: ( event: DragEvent ) => {
				if ( ! disabled ) {
					event.preventDefault();
				}
			},
			onDragLeave: () => {
				depth.current = Math.max( 0, depth.current - 1 );
				if ( ! depth.current ) {
					setDragging( false );
				}
			},
			onDrop: ( event: DragEvent ) => {
				event.preventDefault();
				depth.current = 0;
				setDragging( false );
				take( Array.from( event.dataTransfer?.files ?? [] ) );
			},
		};

		const chooser = (
			<>
				<input
					ref={ inputRef }
					type="file"
					hidden
					multiple={ multiple }
					accept={ accept.join( ',' ) || undefined }
					disabled={ disabled }
					onChange={ ( event ) => {
						take( Array.from( event.target.files ?? [] ) );
						event.target.value = '';
					} }
				/>
				<Button
					size="sm"
					disabled={ disabled }
					aria-describedby={ rulesText ? rulesId : undefined }
					onClick={ () => inputRef.current?.click() }
				>
					{ multiple ? messages.chooseFiles : messages.chooseFile }
				</Button>
			</>
		);

		const rows = ( rejected.length > 0 || items.length > 0 ) && (
			<>
				{ rejected.length > 0 && (
					<ul className="eo-file-drop__errors" role="alert">
						{ rejected.map( ( error, index ) => (
							<li key={ index }>{ error }</li>
						) ) }
					</ul>
				) }
				{ items.length > 0 && (
					<ul className="eo-file-drop__rows">
						{ items.map( ( item ) => (
							<li
								key={ item.id }
								className="eo-file-drop__row"
								data-error={ item.error ? '' : undefined }
							>
								<IconFile
									{ ...iconDefaults }
									className="eo-file-drop__file-icon"
								/>
								<span className="eo-file-drop__name">
									{ item.name }
								</span>
								<span className="eo-file-drop__size">
									{ sizeText( item.size ) }
								</span>
								{ item.error && (
									<>
										<span className="eo-file-drop__error">
											{ item.error }
										</span>
										{ onRetry && (
											<Button
												size="sm"
												variant="tertiary"
												onClick={ () =>
													onRetry( item.id )
												}
											>
												{ messages.tryAgain }
											</Button>
										) }
									</>
								) }
								{ ! item.error &&
									item.progress !== undefined &&
									item.progress < 100 && (
										<ProgressBar
											value={ item.progress }
											max={ 100 }
											label={ item.name }
											className="eo-file-drop__progress"
										/>
									) }
								{ onRemove && (
									<IconButton
										icon={ IconClose }
										size="sm"
										label={ formatMessage(
											messages.removeItem,
											{
												label: item.name,
											}
										) }
										onClick={ () => onRemove( item.id ) }
									/>
								) }
							</li>
						) ) }
					</ul>
				) }
			</>
		);

		const rulesLine = rulesText && (
			<span id={ rulesId } className="eo-file-drop__rules">
				{ rulesText }
			</span>
		);

		if ( variant === 'button' ) {
			return (
				<div
					ref={ ref }
					className={ cx(
						'eo-file-drop',
						'eo-file-drop--button',
						className
					) }
					data-disabled={ disabled ? '' : undefined }
					{ ...rest }
				>
					<div className="eo-file-drop__inline">
						{ chooser }
						{ rulesLine }
					</div>
					{ rows }
				</div>
			);
		}

		if ( variant === 'page-overlay' ) {
			return (
				<div
					ref={ ref }
					className={ cx(
						'eo-file-drop',
						'eo-file-drop--page-overlay',
						className
					) }
					data-dragging={ dragging ? '' : undefined }
					data-disabled={ disabled ? '' : undefined }
					{ ...dragProps }
					{ ...rest }
				>
					{ children }
					<div className="eo-file-drop__inline">
						{ chooser }
						{ rulesLine }
					</div>
					{ rows }
					{ dragging && (
						<div
							className="eo-file-drop__overlay"
							aria-hidden="true"
						>
							<IconUpload { ...iconDefaults } size={ 18 } />
							{ messages.dropToAdd }
						</div>
					) }
				</div>
			);
		}

		return (
			<div
				ref={ ref }
				className={ cx(
					'eo-file-drop',
					'eo-file-drop--zone',
					className
				) }
				data-disabled={ disabled ? '' : undefined }
				{ ...rest }
			>
				<div
					className="eo-file-drop__zone"
					data-dragging={ dragging ? '' : undefined }
					{ ...dragProps }
				>
					<IconUpload
						{ ...iconDefaults }
						size={ 18 }
						className="eo-file-drop__icon"
					/>
					<span className="eo-file-drop__text">
						{ dragging && messages.dropToUpload }
						{ ! dragging &&
							( multiple
								? messages.dropFiles
								: messages.dropFile ) }
					</span>
					{ chooser }
					{ rulesLine }
				</div>
				{ rows }
			</div>
		);
	}
);
