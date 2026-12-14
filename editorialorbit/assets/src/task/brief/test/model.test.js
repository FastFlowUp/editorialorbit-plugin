/*
 * The Brief panel's rules (M1-T47): the form values and what is sent, the checks before
 * sending, the server's field errors, what the panel shows and the history.
 *
 * @covers TC-BRF-001 (unit part) the form has every template section and the reference links.
 * @covers TC-BRF-001d (unit part) an empty objective is refused before sending.
 * @covers TC-BRF-001e (unit part) a link that isn't a URL is refused with "Enter a valid URL"
 *         and the summary links to the field.
 * @covers TC-BRF-001f (unit part) only http and https links pass.
 * @covers TC-BRF-001g (unit part) 10,001 characters and 21 links are refused.
 * @covers TC-BRF-002 (unit part) filled sections show in template order, empty ones hidden.
 * @covers TC-BRF-002d (unit part) the length meter reads "860 / 1,200 words".
 * @covers TC-BRF-003d (unit part) answers to removed sections show under Other.
 * @covers TC-BRF-007 (unit part) a history entry lists the changed sections with previous
 *         and new values.
 */
import {
	briefsOn,
	errorSummary,
	fieldId,
	filledSections,
	formValues,
	isWebUrl,
	needsSeen,
	noBrief,
	otherSections,
	sectionLabel,
	serverErrors,
	toPayload,
	validate,
	wordMeter,
} from '../model';
import {
	changesSummary,
	historyEntry,
	textDiff,
	valueText,
} from '../history-model';

const TEMPLATE = {
	key: 'standard',
	name: 'Standard brief',
	sections: [
		{ key: 'objective', label: 'Objective', required: true },
		{ key: 'audience', label: 'Audience', required: false },
		{ key: 'key_messages', label: 'Key messages', required: false },
		{ key: 'target_word_count', label: 'Target word count' },
		{ key: 'notes', label: 'Notes' },
	],
};

const brief = ( extra = {} ) => ( {
	id: 3,
	task_id: 9,
	template: TEMPLATE,
	sections: { objective: 'Explain tiers', target_word_count: 1200 },
	links: [ { url: 'https://example.com/a', label: 'Notes' } ],
	other_sections: {},
	version: 2,
	seen_version: 1,
	updated_since_start: true,
	can_edit: true,
	can_delete: true,
	...extra,
} );

describe( 'brief model', () => {
	it( 'knows when the Briefs module is on from the task shape', () => {
		expect( briefsOn( { id: 1, brief_summary: null } ) ).toBe( true );
		expect( briefsOn( { id: 1 } ) ).toBe( false );
		expect( briefsOn( null ) ).toBe( false );
	} );

	it( 'reads the no-brief answer with its template and edit right', () => {
		expect(
			noBrief( {
				code: 'eorb_no_brief',
				data: { status: 404, template: TEMPLATE, can_edit: true },
			} )
		).toEqual( { template: TEMPLATE, canEdit: true } );
		expect( noBrief( { code: 'eorb_not_found' } ) ).toBeNull();
	} );

	it( 'starts the form with every template section and one link row', () => {
		expect( formValues( TEMPLATE, null ) ).toEqual( {
			sections: {
				objective: '',
				audience: '',
				key_messages: '',
				target_word_count: '',
				notes: '',
			},
			links: [ { url: '', label: '' } ],
		} );
		const values = formValues( TEMPLATE, brief() );
		expect( values.sections.objective ).toBe( 'Explain tiers' );
		expect( values.sections.target_word_count ).toBe( '1200' );
		expect( values.links ).toEqual( [
			{ url: 'https://example.com/a', label: 'Notes' },
		] );
	} );

	it( 'sends every section, a number for the word count and filled links only', () => {
		expect(
			toPayload( {
				sections: {
					objective: '  Explain tiers ',
					audience: '',
					target_word_count: '900',
				},
				links: [
					{ url: ' https://example.com ', label: '' },
					{ url: '', label: '' },
				],
			} )
		).toEqual( {
			sections: {
				objective: 'Explain tiers',
				audience: '',
				target_word_count: 900,
			},
			links: [ { url: 'https://example.com', label: '' } ],
		} );
	} );

	it( 'refuses an empty objective and links that are not web URLs', () => {
		const errors = validate( {
			sections: { objective: ' ', notes: 'x' },
			links: [
				{ url: 'benchmarks page', label: 'Benchmarks' },
				{ url: 'javascript:alert(1)', label: '' },
				{ url: 'ftp://x', label: '' },
				{ url: 'https://ok.example', label: '' },
				{ url: '', label: '' },
			],
		} );
		expect( errors ).toEqual( {
			'sections.objective': 'Add the objective.',
			'links.0.url': 'Enter a valid URL.',
			'links.1.url': 'Enter a valid URL.',
			'links.2.url': 'Enter a valid URL.',
		} );
		expect( isWebUrl( 'http://example.com/x' ) ).toBe( true );
		expect( isWebUrl( 'https://' ) ).toBe( false );
	} );

	it( 'refuses 10,001 characters, 21 links and a word count that is not whole', () => {
		const links = Array.from( { length: 21 }, ( _, i ) => ( {
			url: `https://example.com/${ i }`,
			label: '',
		} ) );
		const errors = validate( {
			sections: {
				objective: 'x'.repeat( 10001 ),
				target_word_count: '12.5',
			},
			links,
		} );
		expect( Object.keys( errors ).sort() ).toEqual( [
			'links',
			'sections.objective',
			'sections.target_word_count',
		] );
		expect(
			validate( {
				sections: { objective: 'x'.repeat( 10000 ) },
				links: links.slice( 0, 20 ),
			} )
		).toEqual( {} );
	} );

	it( 'maps server field errors back to the form rows', () => {
		const values = {
			sections: {},
			links: [
				{ url: '', label: '' },
				{ url: 'http://bad host', label: '' },
			],
		};
		expect(
			serverErrors(
				{
					code: 'rest_invalid_param',
					data: {
						params: {
							'sections.objective': 'Add the objective.',
							'links.0.url': 'Enter a valid URL.',
						},
					},
				},
				values
			)
		).toEqual( {
			'sections.objective': 'Add the objective.',
			'links.1.url': 'Enter a valid URL.',
		} );
		expect( serverErrors( { code: 'eorb_conflict' }, values ) ).toEqual(
			{}
		);
	} );

	it( 'lists errors in form order with links to the fields', () => {
		expect(
			errorSummary(
				{
					'links.0.url': 'Enter a valid URL.',
					'sections.objective': 'Add the objective.',
				},
				TEMPLATE
			)
		).toEqual( [
			{
				fieldId: fieldId( 'sections.objective' ),
				message: 'Add the objective.',
			},
			{ fieldId: 'eo-brief-links-0-url', message: 'Enter a valid URL.' },
		] );
	} );

	it( 'shows filled sections in template order and hides empty ones', () => {
		expect( filledSections( brief() ) ).toEqual( [
			{ key: 'objective', label: 'Objective', value: 'Explain tiers' },
			{
				key: 'target_word_count',
				label: 'Target word count',
				value: '1,200 words',
			},
		] );
	} );

	it( 'shows answers to removed sections under Other', () => {
		expect(
			otherSections(
				brief( {
					other_sections: { custom_legal_notes: 'Check claims' },
				} )
			)
		).toEqual( [
			{
				key: 'custom_legal_notes',
				label: 'Legal notes',
				value: 'Check claims',
			},
		] );
		expect( sectionLabel( 'key_messages', null ) ).toBe( 'Key messages' );
	} );

	it( 'measures the draft against the target word count', () => {
		expect( wordMeter( brief(), 860 ) ).toEqual( {
			value: 860,
			max: 1200,
			over: false,
			text: '860 / 1,200 words',
		} );
		expect( wordMeter( brief( { sections: {} } ), 860 ) ).toBeNull();
	} );

	it( 'marks a newer version seen once', () => {
		expect( needsSeen( brief() ) ).toBe( true );
		expect( needsSeen( brief( { seen_version: 2 } ) ) ).toBe( false );
	} );
} );

describe( 'brief history', () => {
	it( 'lists changed sections with previous and new values', () => {
		const entry = historyEntry(
			{
				id: 11,
				action: 'brief.updated',
				label: 'Edited the brief',
				actor: { id: 2, name: 'Maya Chen' },
				before: { audience: 'Leads', links: [] },
				after: {
					audience: 'Heads of analytics',
					links: [ { url: 'https://x.test', label: 'Data' } ],
				},
				meta: { changed_sections: [ 'audience', 'links' ], version: 3 },
				created_at: '2026-12-04T10:00:00Z',
			},
			TEMPLATE
		);
		expect( entry.version ).toBe( 3 );
		expect( entry.changes ).toEqual( [
			{
				key: 'audience',
				label: 'Audience',
				before: 'Leads',
				after: 'Heads of analytics',
			},
			{
				key: 'links',
				label: 'Reference links',
				before: '',
				after: 'Data — https://x.test',
			},
		] );
		expect( changesSummary( entry.changes ) ).toBe(
			'Changed Audience and Reference links'
		);
	} );

	it( 'shows a new brief as added sections', () => {
		const entry = historyEntry(
			{
				id: 10,
				action: 'brief.created',
				after: {
					sections: { objective: 'Explain tiers' },
					links: [],
				},
			},
			TEMPLATE
		);
		expect( entry.changes ).toEqual( [
			{
				key: 'objective',
				label: 'Objective',
				before: '',
				after: 'Explain tiers',
			},
		] );
	} );

	it( 'diffs words', () => {
		expect( textDiff( 'Heads of sales', 'Heads of analytics' ) ).toEqual( [
			{ op: 'equal', text: 'Heads of ' },
			{ op: 'delete', text: 'sales' },
			{ op: 'insert', text: 'analytics' },
		] );
		expect( valueText( 1200 ) ).toBe( '1200' );
		expect( valueText( null ) ).toBe( '' );
	} );
} );
