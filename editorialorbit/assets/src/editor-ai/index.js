/**
 * The ✦ AI panel in the Write tab (SCR-AI-01, M3-T24, M3-T26, M3-T28): registered into the
 * EditorialOrbit editor's panel slot (`window.editorialOrbit.write.registerPanel`), which shows
 * the ✦ AI button once a panel with the key `ai` exists. Loaded on the task page after
 * `editorialorbit-task`, only for people with `eorb_use_ai` while the AI module is on.
 */
import { Suspense, lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { IconAI, SkeletonText } from '@editorialorbit/ui';
import { DraftWithAi } from './DraftWithAi';
import { FeaturedSource } from './FeaturedSource';
import { ImageAltLine } from './ImageAlt';
import { GeoTips } from './GeoTips';
import './editor-ai.scss';

// Draft with AI in the brief form (EO-AI-003).
window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.brief = {
	...( window.editorialOrbit.brief || {} ),
	DraftWithAi,
};

const AiPanel = lazy( () =>
	import( /* webpackChunkName: "editor-ai-panel" */ './AiPanelChunk' )
);

const register = window.editorialOrbit?.write?.registerPanel;
if ( typeof register === 'function' ) {
	register( {
		key: 'ai',
		label: __( 'AI', 'editorialorbit' ),
		order: 20,
		render: ( props ) => (
			<Suspense
				fallback={
					<SkeletonText
						lines={ 6 }
						label={ __( 'Loading AI', 'editorialorbit' ) }
					/>
				}
			>
				<AiPanel { ...props } />
			</Suspense>
		),
	} );
}

// ✦ Get AI tips in the SEO panel's AI search readiness (EO-AI-012, M4-T38).
window.editorialOrbit.geoTips = GeoTips;

// ✦ Suggest alt text for the selected image (EO-AI-005, M3-T27).
const line = {
	key: 'ai-alt-text',
	order: 60,
	render: ( props ) =>
		props.editor ? <ImageAltLine { ...props } /> : null,
};
if ( typeof window.editorialOrbit?.write?.registerLine === 'function' ) {
	window.editorialOrbit.write.registerLine( line );
} else {
	window.editorialOrbit.write = window.editorialOrbit.write || {};
	window.editorialOrbit.write.lineQueue = [
		...( window.editorialOrbit.write.lineQueue || [] ),
		line,
	];
}

// AI suggestions in Choose featured image (EO-WF-041).
const featured = window.editorialOrbit?.featuredImage;
if ( typeof featured?.registerSource === 'function' ) {
	featured.registerSource( {
		key: 'ai',
		label: __( 'AI suggestions', 'editorialorbit' ),
		icon: IconAI,
		order: 30,
		Component: FeaturedSource,
	} );
}
