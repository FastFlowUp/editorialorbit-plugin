<?php
/**
 * The one email layout for the plugin's emails (notifications.md §5, R842).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Notifications;

use PHPMailer\PHPMailer\PHPMailer;

defined( 'ABSPATH' ) || exit;

/**
 * A 600px card on a soft canvas, Inter with system fallbacks, one violet button (bulletproof,
 * with a VML twin for Outlook), hairline dividers, a plain-text twin, dark mode
 * (`prefers-color-scheme` and Outlook.com's `[data-ogsc]`/`[data-ogsb]`) and every style inline.
 * The header is the site's initial on a violet tile and the site's name: no remote images and
 * no tracking (notifications.md §5). Same look as the cloud's TypeScript layout
 * (`cloud/db/src/mail/layout.ts`); keep the two in step.
 *
 * Content:
 * - `subject`, `preheader`, `heading` (strings), `eyebrow` ({text, tone}), `body` and `after`
 *   (blocks), `action` ({label, url}), `show_link` (write the address under the button),
 *   `footer` ({reason, links: [{label, url}]}).
 * - Blocks: `{p}`, `{note}`, `{facts: [{label, value}]}`, `{code, label}`, `{quote, label?}`,
 *   `{list: [{meta?, text}]}`, `{callout, title?}`. Text is plain; the layout escapes it.
 *
 * @phpstan-type Block array<string, mixed>
 * @phpstan-type Content array{subject: string, preheader?: string, heading: string, eyebrow?: array{text: string, tone?: string}, body?: list<Block>, action?: array{label: string, url: string}, show_link?: bool, after?: list<Block>, footer: array{reason: string, links?: list<array{label: string, url: string}>}}
 */
final class EmailLayout {

	private const SANS = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
	private const MONO = "'JetBrains Mono',ui-monospace,SFMono-Regular,Menlo,Consolas,monospace";

	private const CANVAS = '#F3F4F6';
	private const CARD   = '#FFFFFF';
	private const LINE   = '#E5E7EB';
	private const HAIR   = '#EEF0F3';
	private const PANEL  = '#F9FAFB';
	private const INK    = '#0F172A';
	private const BODY   = '#334155';
	private const MUTED  = '#566881';
	private const ACCENT = '#6D3FD6';

	/**
	 * Tones for the eyebrow pill: light text, dot, background; dark text, background.
	 *
	 * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	private const TONES = array(
		'neutral' => array( '#475569', '#848E9E', '#F1F3F6', '#CBD5E1', '#1C2433' ),
		'success' => array( '#0F7A4C', '#0F8A5C', '#E6F3EC', '#6EE7B0', '#0E2A20' ),
		'warning' => array( '#8A5710', '#B97A14', '#F8EFDC', '#F5C565', '#2E2310' ),
		'danger'  => array( '#B23A2E', '#C2402F', '#F9E9E6', '#F7A496', '#331A17' ),
		'accent'  => array( '#592FBC', '#6D3FD6', '#F5F1FE', '#C9B5FB', '#251C3F' ),
	);

	/**
	 * Render an email in the site's voice: subject, HTML and text.
	 *
	 * @param array  $content Content (see the class comment).
	 * @param string $site    Site name for the header (defaults to the blog name).
	 * @phpstan-param Content $content
	 * @return array{subject: string, html: string, text: string}
	 */
	public static function render( array $content, string $site = '' ): array {
		$site = '' !== $site ? $site : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$site = '' !== trim( $site ) ? $site : (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return array(
			'subject' => $content['subject'],
			'html'    => self::html( $content, $site ),
			'text'    => self::text( $content, $site ),
		);
	}

	/**
	 * Send a rendered email as HTML with its text alternative, from EditorialOrbit's sender
	 * (General, or Branding through `eorb_email_from`, EO-ADM-008).
	 *
	 * @param array $email The email.
	 * @phpstan-param array{to: string|list<string>, subject: string, html: string, text: string} $email
	 * @return bool Whether `wp_mail` accepted it.
	 */
	public static function send( array $email ): bool {
		$text     = $email['text'];
		$alt_body = static function ( $phpmailer ) use ( $text ): void {
			if ( $phpmailer instanceof PHPMailer ) {
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
		};

		add_action( 'phpmailer_init', $alt_body );
		try {
			$sent = EmailFrom::around( static fn() => wp_mail( $email['to'], $email['subject'], $email['html'], array( 'Content-Type: text/html; charset=UTF-8' ) ) );
		} finally {
			remove_action( 'phpmailer_init', $alt_body );
		}

		return $sent;
	}

	/**
	 * The HTML part.
	 *
	 * @param array  $c    Content.
	 * @param string $site Site name.
	 * @phpstan-param Content $c
	 */
	private static function html( array $c, string $site ): string {
		$lang    = str_replace( '_', '-', determine_locale() );
		$dir     = is_rtl() ? 'rtl' : 'ltr';
		$align   = is_rtl() ? 'right' : 'left';
		$sans    = self::SANS;
		$eyebrow = '';
		if ( isset( $c['eyebrow'] ) ) {
			$key     = isset( self::TONES[ $c['eyebrow']['tone'] ?? '' ] ) ? (string) $c['eyebrow']['tone'] : 'neutral';
			$tone    = self::TONES[ $key ];
			$eyebrow = '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="border-collapse:separate;margin:0 0 16px"><tr><td class="eo-tone-' . $key . '" style="background:' . $tone[2] . ';border-radius:999px;padding:5px 12px 5px 10px;font-family:' . $sans . ';font-size:12px;line-height:16px;font-weight:600;letter-spacing:0.02em;color:' . $tone[0] . ';white-space:nowrap">'
				. '<span style="color:' . $tone[1] . ';font-size:9px;line-height:16px;vertical-align:1px">&#9679;</span>&nbsp;&nbsp;' . esc_html( $c['eyebrow']['text'] ) . '</td></tr></table>';
		}

		$after = $c['after'] ?? array();
		$body  = implode( '', array_map( array( self::class, 'block_html' ), $c['body'] ?? array() ) );

		$action = '';
		$link   = '';
		if ( isset( $c['action'] ) && '' !== $c['action']['label'] && '' !== $c['action']['url'] ) {
			$action = self::button( $c['action']['label'], $c['action']['url'], empty( $c['show_link'] ) && array() === $after );
			if ( ! empty( $c['show_link'] ) ) {
				$link = '<p class="eo-muted" style="margin:0 0 24px;font-family:' . $sans . ';font-size:13px;line-height:20px;color:' . self::MUTED . '">' . esc_html__( 'Button not working? Paste this link into your browser:', 'editorialorbit' )
					. '<br><a class="eo-link" href="' . esc_url( $c['action']['url'] ) . '" style="color:' . self::ACCENT . ';word-break:break-all;text-decoration:underline">' . esc_html( $c['action']['url'] ) . '</a></p>';
			}
		}

		$after_html = '';
		if ( array() !== $after ) {
			$after_html = '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin-top:8px"><tr><td class="eo-rule" style="border-top:1px solid ' . self::LINE . ';padding-top:24px;font-size:0;line-height:0">&nbsp;</td></tr></table>'
				. implode( '', array_map( array( self::class, 'block_html' ), $after ) );
		}

		$links = '';
		if ( ! empty( $c['footer']['links'] ) ) {
			$parts = array();
			foreach ( $c['footer']['links'] as $l ) {
				$parts[] = '<a class="eo-muted" href="' . esc_url( $l['url'] ) . '" style="color:' . self::MUTED . ';text-decoration:underline">' . esc_html( $l['label'] ) . '</a>';
			}
			$links = '<p style="margin:0 0 8px;font-family:' . $sans . ';font-size:12px;line-height:18px">' . implode( '<span class="eo-muted" style="color:' . self::MUTED . '">&nbsp;&nbsp;·&nbsp;&nbsp;</span>', $parts ) . '</p>';
		}

		$initial = function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( trim( $site ), 0, 1 ) ) : strtoupper( substr( trim( $site ), 0, 1 ) );
		$brand   = '<table role="presentation" border="0" cellpadding="0" cellspacing="0"><tr>'
			. '<td valign="middle" width="28" height="28" align="center" bgcolor="' . self::ACCENT . '" style="width:28px;height:28px;border-radius:7px;background:' . self::ACCENT . ';font-family:' . $sans . ';font-size:14px;line-height:28px;font-weight:700;color:#FFFFFF;text-align:center" aria-hidden="true">' . esc_html( $initial ) . '</td>'
			. '<td valign="middle" class="eo-ink" style="padding-' . $align . ':10px;font-family:' . $sans . ';font-size:17px;line-height:28px;font-weight:600;letter-spacing:-0.01em;color:' . self::INK . '">' . esc_html( $site ) . '</td>'
			. '</tr></table>';

		/* translators: %s: site name. */
		$company = sprintf( __( 'Sent by %s with EditorialOrbit for WordPress', 'editorialorbit' ), $site );
		$fill    = str_repeat( '&#847;&zwnj;&nbsp;', 40 );
		$subject = esc_html( $c['subject'] );

		return '<!DOCTYPE html>' . "\n"
			. '<html lang="' . esc_attr( $lang ) . '" dir="' . $dir . '" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">' . "\n"
			. '<head>' . "\n" . '<meta charset="utf-8">' . "\n" . '<meta name="viewport" content="width=device-width,initial-scale=1">' . "\n" . '<meta http-equiv="X-UA-Compatible" content="IE=edge">' . "\n"
			. '<meta name="x-apple-disable-message-reformatting">' . "\n" . '<meta name="format-detection" content="telephone=no,date=no,address=no,email=no,url=no">' . "\n"
			. '<meta name="color-scheme" content="light dark">' . "\n" . '<meta name="supported-color-schemes" content="light dark">' . "\n"
			. '<title>' . $subject . '</title>' . "\n"
			. '<!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><style>td,p,a,span,strong{font-family:\'Segoe UI\',Arial,sans-serif!important}</style><![endif]-->' . "\n"
			. self::style() . "\n" . '</head>' . "\n"
			. '<body class="eo-canvas" style="margin:0;padding:0;width:100%;background:' . self::CANVAS . ';word-spacing:normal">' . "\n"
			. '<div style="display:none;max-height:0;max-width:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;opacity:0;color:' . self::CANVAS . '">' . esc_html( (string) ( $c['preheader'] ?? '' ) ) . $fill . '</div>' . "\n"
			. '<div role="article" aria-roledescription="email" aria-label="' . esc_attr( $c['subject'] ) . '" lang="' . esc_attr( $lang ) . '" class="eo-canvas" style="background:' . self::CANVAS . '">' . "\n"
			. '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" class="eo-canvas" style="background:' . self::CANVAS . '"><tr><td align="center" class="eo-shell" style="padding:40px 16px 48px">' . "\n"
			. '<!--[if mso]><table role="presentation" width="600" align="center" border="0" cellpadding="0" cellspacing="0"><tr><td><![endif]-->' . "\n"
			. '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto">' . "\n"
			. '<tr><td class="eo-head" style="padding:0 8px 24px;text-align:' . $align . '">' . $brand . '</td></tr>' . "\n"
			. '<tr><td>' . "\n"
			. '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" class="eo-card" style="border-collapse:separate;border-spacing:0;background:' . self::CARD . ';border:1px solid ' . self::LINE . ';border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,0.04),0 8px 24px -12px rgba(15,23,42,0.10)"><tr><td class="eo-card-pad" style="padding:44px 48px 28px;text-align:' . $align . '">' . "\n"
			. $eyebrow . '<h1 class="eo-ink eo-h1" style="margin:0 0 16px;font-family:' . $sans . ';font-size:26px;line-height:34px;font-weight:600;letter-spacing:-0.02em;color:' . self::INK . '">' . esc_html( $c['heading'] ) . '</h1>' . "\n"
			. $body . $action . $link . $after_html . "\n"
			. '</td></tr></table>' . "\n" . '</td></tr>' . "\n"
			. '<tr><td class="eo-foot" style="padding:28px 8px 0;text-align:' . $align . '">' . "\n"
			. '<p class="eo-muted" style="margin:0 0 8px;font-family:' . $sans . ';font-size:12px;line-height:18px;color:' . self::MUTED . '">' . esc_html( $c['footer']['reason'] ) . '</p>' . "\n"
			. $links . '<p class="eo-muted" style="margin:0;font-family:' . $sans . ';font-size:12px;line-height:18px;color:' . self::MUTED . '">' . esc_html( $company ) . '</p>' . "\n"
			. '</td></tr>' . "\n" . '</table>' . "\n"
			. '<!--[if mso]></td></tr></table><![endif]-->' . "\n"
			. '</td></tr></table>' . "\n" . '</div>' . "\n" . '</body>' . "\n" . '</html>' . "\n";
	}

	/**
	 * The plain-text part: the same content in reading order.
	 *
	 * @param array  $c    Content.
	 * @param string $site Site name.
	 * @phpstan-param Content $c
	 */
	private static function text( array $c, string $site ): string {
		$parts = array( $site, '' );
		if ( isset( $c['eyebrow'] ) ) {
			$parts[] = '[' . $c['eyebrow']['text'] . ']';
		}
		$parts[] = $c['heading'];
		$parts[] = '';
		foreach ( $c['body'] ?? array() as $block ) {
			$parts[] = self::block_text( $block );
			$parts[] = '';
		}
		if ( isset( $c['action'] ) && '' !== $c['action']['label'] && '' !== $c['action']['url'] ) {
			$parts[] = $c['action']['label'] . ': ' . $c['action']['url'];
			$parts[] = '';
		}
		foreach ( $c['after'] ?? array() as $block ) {
			$parts[] = self::block_text( $block );
			$parts[] = '';
		}
		$parts[] = '—';
		$parts[] = $c['footer']['reason'];
		foreach ( $c['footer']['links'] ?? array() as $l ) {
			$parts[] = $l['label'] . ': ' . $l['url'];
		}
		/* translators: %s: site name. */
		$parts[] = sprintf( __( 'Sent by %s with EditorialOrbit for WordPress', 'editorialorbit' ), $site );

		return implode( "\n", $parts ) . "\n";
	}

	/**
	 * One block as HTML.
	 *
	 * @param array $b Block.
	 * @phpstan-param Block $b
	 */
	private static function block_html( array $b ): string {
		$sans = self::SANS;
		if ( isset( $b['p'] ) ) {
			return '<p class="eo-body" style="margin:0 0 16px;font-family:' . $sans . ';font-size:16px;line-height:26px;color:' . self::BODY . '">' . esc_html( (string) $b['p'] ) . '</p>';
		}
		if ( isset( $b['note'] ) ) {
			return '<p class="eo-muted" style="margin:0 0 12px;font-family:' . $sans . ';font-size:14px;line-height:22px;color:' . self::MUTED . '">' . esc_html( (string) $b['note'] ) . '</p>';
		}
		if ( isset( $b['facts'] ) && is_array( $b['facts'] ) ) {
			$rows = '';
			$i    = 0;
			foreach ( $b['facts'] as $fact ) {
				$top   = $i++ > 0 ? 'border-top:1px solid ' . self::HAIR . ';' : '';
				$rows .= '<tr><td class="eo-muted eo-hair" valign="top" style="padding:12px 16px 12px 0;' . $top . 'font-family:' . $sans . ';font-size:13px;line-height:20px;color:' . self::MUTED . ';white-space:nowrap;width:1%">' . esc_html( (string) $fact['label'] ) . '</td>'
					. '<td class="eo-ink eo-hair" valign="top" style="padding:12px 0;' . $top . 'font-family:' . $sans . ';font-size:14px;line-height:20px;color:' . self::INK . ';font-weight:500;word-break:break-word">' . esc_html( (string) $fact['value'] ) . '</td></tr>';
			}
			return self::panel( '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0">' . $rows . '</table>', '4px 20px' );
		}
		if ( isset( $b['code'] ) ) {
			return self::panel(
				'<p class="eo-muted" style="margin:0 0 6px;font-family:' . $sans . ';font-size:12px;line-height:16px;letter-spacing:0.06em;text-transform:uppercase;color:' . self::MUTED . '">' . esc_html( (string) ( $b['label'] ?? '' ) ) . '</p>'
				. '<p class="eo-ink" style="margin:0;font-family:' . self::MONO . ';font-size:22px;line-height:30px;letter-spacing:0.08em;font-weight:600;color:' . self::INK . '">' . esc_html( (string) $b['code'] ) . '</p>',
				'18px 20px'
			);
		}
		if ( isset( $b['quote'] ) ) {
			$label = isset( $b['label'] ) ? '<p class="eo-muted" style="margin:0 0 8px;font-family:' . $sans . ';font-size:12px;line-height:16px;letter-spacing:0.06em;text-transform:uppercase;color:' . self::MUTED . '">' . esc_html( (string) $b['label'] ) . '</p>' : '';
			return $label . '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:0 0 20px"><tr><td class="eo-quote" style="border-left:3px solid ' . self::LINE . ';padding:2px 0 2px 16px;font-family:' . $sans . ';font-size:15px;line-height:24px;color:' . self::BODY . ';white-space:pre-wrap;word-break:break-word">' . esc_html( (string) $b['quote'] ) . '</td></tr></table>';
		}
		if ( isset( $b['list'] ) && is_array( $b['list'] ) ) {
			$rows = '';
			$i    = 0;
			foreach ( $b['list'] as $item ) {
				$top   = $i++ > 0 ? 'border-top:1px solid ' . self::HAIR . ';' : '';
				$meta  = isset( $item['meta'] ) && '' !== $item['meta'] ? '<p class="eo-muted" style="margin:0 0 2px;font-family:' . $sans . ';font-size:12px;line-height:18px;color:' . self::MUTED . '">' . esc_html( (string) $item['meta'] ) . '</p>' : '';
				$rows .= '<tr><td class="eo-hair" style="padding:12px 0;' . $top . '">' . $meta . '<p class="eo-body" style="margin:0;font-family:' . $sans . ';font-size:15px;line-height:22px;color:' . self::BODY . '">' . esc_html( (string) $item['text'] ) . '</p></td></tr>';
			}
			return self::panel( '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0">' . $rows . '</table>', '4px 20px' );
		}
		if ( isset( $b['callout'] ) ) {
			$title = isset( $b['title'] ) ? '<p class="eo-ink" style="margin:0 0 4px;font-family:' . $sans . ';font-size:14px;line-height:22px;font-weight:600;color:' . self::INK . '">' . esc_html( (string) $b['title'] ) . '</p>' : '';
			return self::panel( $title . '<p class="eo-muted" style="margin:0;font-family:' . $sans . ';font-size:14px;line-height:22px;color:' . self::MUTED . '">' . esc_html( (string) $b['callout'] ) . '</p>', '16px 20px' );
		}

		return '';
	}

	/**
	 * One block as text.
	 *
	 * @param array $b Block.
	 * @phpstan-param Block $b
	 */
	private static function block_text( array $b ): string {
		if ( isset( $b['p'] ) ) {
			return (string) $b['p'];
		}
		if ( isset( $b['note'] ) ) {
			return (string) $b['note'];
		}
		if ( isset( $b['facts'] ) && is_array( $b['facts'] ) ) {
			return implode( "\n", array_map( static fn( array $f ): string => $f['label'] . ': ' . $f['value'], $b['facts'] ) );
		}
		if ( isset( $b['code'] ) ) {
			return ( $b['label'] ?? '' ) . ': ' . $b['code'];
		}
		if ( isset( $b['quote'] ) ) {
			$lines = array_map( static fn( string $l ): string => '> ' . $l, explode( "\n", (string) $b['quote'] ) );
			return ( isset( $b['label'] ) ? $b['label'] . ":\n" : '' ) . implode( "\n", $lines );
		}
		if ( isset( $b['list'] ) && is_array( $b['list'] ) ) {
			return implode( "\n", array_map( static fn( array $i ): string => '- ' . ( isset( $i['meta'] ) && '' !== $i['meta'] ? $i['meta'] . ' · ' : '' ) . $i['text'], $b['list'] ) );
		}
		if ( isset( $b['callout'] ) ) {
			return ( isset( $b['title'] ) ? $b['title'] . "\n" : '' ) . $b['callout'];
		}

		return '';
	}

	/**
	 * A soft inset panel.
	 *
	 * @param string $inner   Inner HTML (already escaped).
	 * @param string $padding CSS padding.
	 */
	private static function panel( string $inner, string $padding ): string {
		return '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" class="eo-panel" style="border-collapse:separate;border-spacing:0;background:' . self::PANEL . ';border:1px solid ' . self::HAIR . ';border-radius:10px;margin:4px 0 20px"><tr><td style="padding:' . $padding . '">' . $inner . '</td></tr></table>';
	}

	/**
	 * The bulletproof button: a VML round rectangle for Outlook, a padded link for everyone else.
	 *
	 * @param string $label Label.
	 * @param string $url   Address.
	 * @param bool   $last  Nothing follows it in the card.
	 */
	private static function button( string $label, string $url, bool $last ): string {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $label ) : strlen( $label );
		$width  = (int) min( 520, max( 160, round( $length * 8.6 + 56 ) ) );

		return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" class="eo-btn-wrap" style="margin:8px 0 ' . ( $last ? 16 : 24 ) . 'px"><tr><td align="center" bgcolor="' . self::ACCENT . '" class="eo-btn-cell" style="border-radius:10px;background:' . self::ACCENT . '">'
			. '<!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="' . esc_url( $url ) . '" style="height:48px;v-text-anchor:middle;width:' . $width . 'px" arcsize="21%" stroke="f" fillcolor="' . self::ACCENT . '"><w:anchorlock/><center style="color:#ffffff;font-family:\'Segoe UI\',Arial,sans-serif;font-size:15px;font-weight:600">' . esc_html( $label ) . '</center></v:roundrect><![endif]-->'
			. '<!--[if !mso]><!--><a href="' . esc_url( $url ) . '" class="eo-btn" style="display:inline-block;padding:14px 28px;font-family:' . self::SANS . ';font-size:15px;line-height:20px;font-weight:600;color:#FFFFFF;text-decoration:none;border-radius:10px;mso-padding-alt:0">' . esc_html( $label ) . '</a><!--<![endif]-->'
			. '</td></tr></table>';
	}

	/**
	 * Mobile spacing and dark mode; everything else is inline.
	 */
	private static function style(): string {
		$tones = '';
		foreach ( self::TONES as $key => $t ) {
			$tones .= '.eo-tone-' . $key . '{color:' . $t[3] . '!important;background:' . $t[4] . '!important}' . "\n";
		}

		return '<style>' . "\n"
			. ':root{color-scheme:light dark;supported-color-schemes:light dark}' . "\n"
			. 'body{margin:0;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}' . "\n"
			. 'table{border-collapse:collapse}' . "\n"
			. 'a{color:' . self::ACCENT . '}' . "\n"
			. '.eo-btn:hover{background:#592FBC!important}' . "\n"
			. '@media (max-width:620px){' . "\n"
			. '.eo-shell{padding:16px 12px 32px!important}' . "\n"
			. '.eo-card-pad{padding:32px 24px 16px!important}' . "\n"
			. '.eo-head{padding:0 12px 20px!important}' . "\n"
			. '.eo-foot{padding:24px 12px 0!important}' . "\n"
			. '.eo-h1{font-size:22px!important;line-height:30px!important}' . "\n"
			. '.eo-btn-wrap{width:100%!important}' . "\n"
			. '.eo-btn{display:block!important;text-align:center!important}' . "\n"
			. '}' . "\n"
			. '@media (prefers-color-scheme:dark){' . "\n"
			. '.eo-canvas{background:#0B0F17!important}' . "\n"
			. '.eo-card{background:#131A26!important;border-color:#263041!important}' . "\n"
			. '.eo-panel{background:#0F1520!important;border-color:#212A3A!important}' . "\n"
			. '.eo-hair{border-color:#212A3A!important}' . "\n"
			. '.eo-rule{border-color:#263041!important}' . "\n"
			. '.eo-quote{border-color:#263041!important;color:#CBD5E1!important}' . "\n"
			. '.eo-ink{color:#F1F5F9!important}' . "\n"
			. '.eo-body{color:#CBD5E1!important}' . "\n"
			. '.eo-muted{color:#94A3B8!important}' . "\n"
			. '.eo-link{color:#BA9FF9!important}' . "\n"
			. $tones
			. '}' . "\n"
			. '[data-ogsc] .eo-ink{color:#F1F5F9!important}' . "\n"
			. '[data-ogsc] .eo-body,[data-ogsc] .eo-quote{color:#CBD5E1!important}' . "\n"
			. '[data-ogsc] .eo-muted{color:#94A3B8!important}' . "\n"
			. '[data-ogsc] .eo-link{color:#BA9FF9!important}' . "\n"
			. '[data-ogsb] .eo-canvas{background:#0B0F17!important}' . "\n"
			. '[data-ogsb] .eo-card{background:#131A26!important}' . "\n"
			. '[data-ogsb] .eo-panel{background:#0F1520!important}' . "\n"
			. '</style>';
	}
}
