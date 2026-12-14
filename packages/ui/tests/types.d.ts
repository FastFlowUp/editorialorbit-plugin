// ESLint 8 (from @wordpress/scripts) ships no types; the lint test only needs lintText().
declare module 'eslint' {
	export class ESLint {
		constructor( options?: { cwd?: string } );
		lintText(
			code: string,
			options?: { filePath?: string }
		): Promise< Array< { messages: Array< { ruleId: string | null } > } > >;
	}
}
