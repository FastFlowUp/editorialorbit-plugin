/*
 * The two-step code field, Copy and the backup codes step (SCR-AUTH-05, SCR-AUTH-06).
 *
 * @covers TC-AUTH-016
 * @covers TC-AUTH-017
 */
import { backupCodesText, codeDigits, enhanceMethods } from '../methods';

describe( 'two-step pages', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		jest.useRealTimers();
	} );

	it( 'reads digits from pasted codes', () => {
		expect( codeDigits( '123 456' ) ).toBe( '123456' );
		expect( codeDigits( '12-34-56' ) ).toBe( '123456' );
	} );

	it( 'submits 300 ms after the sixth digit, and a key cancels it', () => {
		jest.useFakeTimers();
		document.body.innerHTML =
			'<form><input id="c" data-eo-autosubmit="6"></form>';
		const form = document.querySelector( 'form' );
		form.requestSubmit = jest.fn();
		enhanceMethods( { copied: 'Copied' } );
		const input = document.getElementById( 'c' );

		input.value = '123 456';
		input.dispatchEvent( new window.Event( 'input' ) );
		jest.advanceTimersByTime( 299 );
		expect( form.requestSubmit ).not.toHaveBeenCalled();
		jest.advanceTimersByTime( 1 );
		expect( form.requestSubmit ).toHaveBeenCalledTimes( 1 );

		input.dispatchEvent( new window.Event( 'input' ) );
		input.dispatchEvent(
			new window.KeyboardEvent( 'keydown', { key: 'x' } )
		);
		jest.advanceTimersByTime( 500 );
		expect( form.requestSubmit ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps Done disabled until the codes are saved', () => {
		document.body.innerHTML = `<div data-eo-backup-codes data-eo-site="Lumen">
			<ol class="eo-login__codes"><li><code>abcde-fghjk</code></li></ol>
			<input type="checkbox" data-eo-codes-saved>
			<a href="/wp-admin/" data-eo-codes-done>Done</a>
		</div>`;
		enhanceMethods( { copied: 'Copied' } );
		const done = document.querySelector( '[data-eo-codes-done]' );
		const saved = document.querySelector( '[data-eo-codes-saved]' );
		expect( done.getAttribute( 'aria-disabled' ) ).toBe( 'true' );

		const click = new window.MouseEvent( 'click', { cancelable: true } );
		done.dispatchEvent( click );
		expect( click.defaultPrevented ).toBe( true );

		saved.checked = true;
		saved.dispatchEvent( new window.Event( 'change' ) );
		expect( done.getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		expect( backupCodesText( 'Lumen', [ 'abcde-fghjk' ] ) ).toBe(
			'Lumen backup codes\n\nabcde-fghjk\n'
		);
	} );
} );
