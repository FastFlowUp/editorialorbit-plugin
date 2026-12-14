/**
 * Lists each entry's lazy chunks in its `.asset.php` (R253).
 *
 * Tabs, panels and dialogs load on demand as their own chunks (task-details.js,
 * comments-thread.js…). WordPress loads translations per script file, so the
 * strings in a chunk would stay in English. This plugin adds
 * `'chunks' => array( 'task-details.js', … )` to `<entry>.asset.php`: every JS
 * chunk the entry can load later, relative to the build folder. AssetLoader
 * reads it and merges each chunk's translation JSON into the entry's.
 *
 * Used by Free's and Pro's webpack configs.
 *
 * @see docs/03-architecture/codebase.md §5
 */
const NAME = 'EditorialOrbitChunkMap';

/**
 * JS files of every chunk an entry loads on demand, at any depth.
 *
 * @param {import('webpack').Entrypoint} entrypoint Entry point.
 * @return {string[]} Sorted file names, relative to the output folder.
 */
function lazyFiles( entrypoint ) {
	const files = new Set();
	for ( const chunk of entrypoint.chunks ) {
		for ( const lazy of chunk.getAllAsyncChunks() ) {
			for ( const file of lazy.files ) {
				// wp-scripts names chunks `[name].js?ver=[chunkhash]`.
				const name = file.split( '?' )[ 0 ];
				if ( name.endsWith( '.js' ) ) {
					files.add( name );
				}
			}
		}
	}
	return [ ...files ].sort();
}

/**
 * A single-quoted PHP string.
 *
 * @param {string} value Value.
 * @return {string} PHP literal.
 */
const phpString = ( value ) =>
	`'${ value.replace( /\\/g, '\\\\' ).replace( /'/g, "\\'" ) }'`;

class ChunkMapPlugin {
	apply( compiler ) {
		const { Compilation, sources } = compiler.webpack;
		compiler.hooks.thisCompilation.tap( NAME, ( compilation ) => {
			compilation.hooks.processAssets.tap(
				{
					name: NAME,
					// After DependencyExtractionWebpackPlugin writes the .asset.php files.
					stage: Compilation.PROCESS_ASSETS_STAGE_REPORT,
				},
				() => {
					for ( const [
						name,
						entrypoint,
					] of compilation.entrypoints ) {
						const assetName = `${ name }.asset.php`;
						const asset = compilation.getAsset( assetName );
						const files = lazyFiles( entrypoint );
						if ( ! asset || ! files.length ) {
							continue;
						}
						const source = asset.source.source().toString();
						const list = files
							.map( ( file ) => `\t\t${ phpString( file ) }` )
							.join( ',\n' );
						const updated = source.replace(
							/\s*\)\s*;\s*$/,
							`,\n\t'chunks' => array(\n${ list }\n\t)\n);\n`
						);
						if ( updated === source ) {
							compilation.errors.push(
								new Error(
									`${ NAME }: can't add chunks to ${ assetName }`
								)
							);
							continue;
						}
						compilation.updateAsset(
							assetName,
							new sources.RawSource( updated )
						);
					}
				}
			);
		} );
	}
}

module.exports = ChunkMapPlugin;
