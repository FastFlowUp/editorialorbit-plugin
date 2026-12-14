/*
 * Campaign brief helpers (M1-T107, EO-BRF-008).
 *
 * @covers TC-BRF-008d (unit part) a file that isn't a PDF or DOCX, or is over the site's
 *         upload size, is refused before uploading with SCR-PLAN-08's sentence.
 * @covers TC-BRF-008f (unit part) History words for `campaign.brief_updated`.
 */
import { mediaUrl } from '../api';
import {
	DOCX,
	PDF,
	campaignTemplates,
	describeBriefEntry,
	fileMessage,
	fileProblem,
	formatSize,
	isBriefFile,
	isDocx,
	isPdf,
	emptyFromCampaign,
	noBrief,
	sectionNames,
	sourceText,
} from '../model';

describe( 'files', () => {
	it( 'accepts PDF and DOCX by type or name', () => {
		expect( isBriefFile( { type: PDF, name: 'a' } ) ).toBe( true );
		expect( isBriefFile( { type: DOCX, name: 'a' } ) ).toBe( true );
		expect( isBriefFile( { type: '', name: 'Brief.DOCX' } ) ).toBe( true );
		expect( isBriefFile( { type: 'text/plain', name: 'notes.txt' } ) ).toBe(
			false
		);
	} );

	it( 'refuses wrong types and files over the upload size', () => {
		const max = 2 * 1024 * 1024;
		expect( fileMessage( max ) ).toBe(
			'This file can’t be used as a brief. Upload a PDF or DOCX under 2 MB.'
		);
		expect(
			fileProblem(
				{ type: PDF, name: 'a.pdf', size: 3 * 1024 * 1024 },
				max
			)
		).toBe( fileMessage( max ) );
		expect(
			fileProblem( { type: 'text/plain', name: 'a.txt', size: 10 }, max )
		).toBe( fileMessage( max ) );
		expect(
			fileProblem( { type: PDF, name: 'a.pdf', size: 10 }, max )
		).toBe( '' );
		expect( formatSize( 412 * 1024 ) ).toBe( '412 KB' );
		expect( formatSize( 20 * 1024 * 1024 ) ).toBe( '20 MB' );
	} );

	it( 'finds the media route next to the plugin route', () => {
		expect( mediaUrl( 'http://x.test/wp-json/editorialorbit/v1' ) ).toBe(
			'http://x.test/wp-json/wp/v2/media'
		);
		expect( mediaUrl( '/?rest_route=/editorialorbit/v1/' ) ).toBe(
			'/?rest_route=/wp/v2/media'
		);
	} );
} );

describe( 'briefs', () => {
	it( 'reads the no-brief answer', () => {
		expect(
			noBrief( {
				code: 'eorb_no_brief',
				data: { templates: [ { key: 'standard' } ], can_edit: true },
			} )
		).toEqual( { templates: [ { key: 'standard' } ], canEdit: true } );
		expect( noBrief( { code: 'eorb_not_found' } ) ).toBeNull();
	} );

	it( 'knows there is no brief from the campaign payload (R565)', () => {
		expect(
			emptyFromCampaign( {
				hasBrief: false,
				templates: [ { key: 'standard' } ],
				canEdit: true,
			} )
		).toEqual( { templates: [ { key: 'standard' } ], canEdit: true } );
		expect( emptyFromCampaign( { hasBrief: false } ) ).toEqual( {
			templates: [],
			canEdit: false,
		} );
		expect( emptyFromCampaign( { hasBrief: true } ) ).toBeNull();
		expect( emptyFromCampaign( { hasBrief: null } ) ).toBeNull();
		expect( emptyFromCampaign() ).toBeNull();
	} );

	it( 'offers campaign templates, then Standard brief, with shown sections in order', () => {
		const list = campaignTemplates( [
			{
				key: 'standard',
				name: 'Standard brief',
				target: 'task',
				sections: [
					{ key: 'objective', label: 'Objective', position: 0 },
				],
			},
			{ key: 'blog', name: 'Blog', target: 'task', sections: [] },
			{
				key: 'launch',
				name: 'Launch brief',
				target: 'campaign',
				sections: [
					{ key: 'audience', label: 'Audience', position: 2 },
					{
						key: 'notes',
						label: 'Notes',
						position: 3,
						enabled: false,
					},
					{ key: 'objective', label: 'Objective', position: 0 },
				],
			},
		] );
		expect( list.map( ( item ) => item.key ) ).toEqual( [
			'launch',
			'standard',
		] );
		expect( sectionNames( list[ 0 ] ) ).toBe( 'Objective · Audience' );
	} );

	it( 'names the source', () => {
		expect(
			sourceText( { source: 'template', template: { name: 'Launch' } } )
		).toBe( 'From the template “Launch”' );
		expect( sourceText( { source: 'written' } ) ).toBe( 'Written brief' );
		expect( sourceText( { source: 'upload' } ) ).toBe(
			'Uploaded document'
		);
		const pdf = { source: 'upload', document: { mime: PDF } };
		expect( isPdf( pdf ) ).toBe( true );
		expect( isDocx( pdf ) ).toBe( false );
		expect( isDocx( { source: 'upload', document: { mime: DOCX } } ) ).toBe(
			true
		);
	} );

	it( 'words History entries', () => {
		expect(
			describeBriefEntry( {
				action: 'campaign.brief_updated',
				before: null,
				after: { source: 'upload' },
				meta: {
					created: true,
					source: 'upload',
					filename: 'brief.pdf',
					version: 1,
				},
			} )
		).toEqual( {
			label: 'Added the campaign brief',
			detail: 'Uploaded brief.pdf · Version 1',
		} );
		expect(
			describeBriefEntry( {
				before: { source: 'upload' },
				after: { source: 'written' },
				meta: { source: 'written', version: 2 },
			} )
		).toEqual( {
			label: 'Replaced the campaign brief',
			detail: 'Written · Version 2',
		} );
		expect(
			describeBriefEntry( {
				before: { source: 'written' },
				meta: { source: 'written', version: 3 },
			} )
		).toEqual( { detail: 'Written · Version 3' } );
	} );
} );
