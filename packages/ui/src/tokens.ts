/* eslint-disable */
/**
 * Orbit UI design tokens 3.4.0.
 *
 * Generated from packages/ui/tokens/tokens.json by packages/ui/scripts/build-tokens.mjs. Do not edit: change tokens.json and run `npm run tokens`.
 */

export const tokensVersion = '3.4.0';

/** Every token with its literal value, by token path (tokens.json). */
export const tokens = {
	color: {
		violet: {
			'50': '#F5F1FE',
			'100': '#EAE2FD',
			'200': '#D6C6FB',
			'300': '#BA9FF9',
			'400': '#A88BFA',
			'500': '#8B5CF6',
			'600': '#6D3FD6',
			'700': '#592FBC',
			'800': '#4A2999',
			'900': '#3A1F7A',
			'950': '#261353',
		},
		page: '#F7F8FA',
		surface: '#FFFFFF',
		'surface-2': '#F3F4F6',
		'surface-weekend': '#FAFBFC',
		level: {
			canvas: '#F7F8FA',
			raised: '#FFFFFF',
			floating: '#FFFFFF',
		},
		line: '#E5E7EB',
		'line-control': '#DADCE2',
		'line-input': '#848E9E',
		'line-strong': '#848E9E',
		'line-field': '#D0D5DD',
		'line-field-hover': '#A9B1BD',
		ink: '#0F172A',
		'ink-2': '#566881',
		'ink-3': '#5F6E85',
		'ink-menu': '#334155',
		accent: '#6D3FD6',
		'accent-hover': '#592FBC',
		'accent-pressed': '#4A2999',
		'accent-tint': '#F5F1FE',
		'accent-tint-strong': '#EAE2FD',
		glow: 'rgba(109,63,214,.10)',
		'glow-soft': 'rgba(139,92,246,.06)',
		'on-accent': '#FFFFFF',
		danger: '#B23A2E',
		'danger-hover': '#962F25',
		'on-danger': '#FFFFFF',
		bubble: '#C8372B',
		scrim: 'rgba(15,23,42,.20)',
		skeleton: '#EEF0F3',
		'skeleton-highlight': '#F7F8FA',
		focus: '#6D3FD6',
		'focus-halo': 'rgba(109,63,214,.16)',
		'focus-filled': '#9B7BF2',
		toast: '#0F172A',
		'toast-link': '#C4B5FD',
		status: {
			draft: {
				text: '#4B5565',
				bg: '#F1F3F5',
				dot: '#7F8A9C',
			},
			'in-review': {
				text: '#8A5710',
				bg: '#F8EFDC',
				dot: '#B97A14',
			},
			'needs-changes': {
				text: '#B23A2E',
				bg: '#F9E9E6',
				dot: '#C2402F',
			},
			approved: {
				text: '#1B5E9E',
				bg: '#E7F0FA',
				dot: '#2F80D0',
			},
			scheduled: {
				text: '#3E5579',
				bg: '#ECF0F6',
				dot: '#5E7396',
			},
			published: {
				text: '#0F7A4C',
				bg: '#E6F3EC',
				dot: '#0F8A5C',
			},
		},
		flag: {
			overdue: {
				text: '#B23A2E',
				bg: '#FFFFFF',
				glyph: '!',
				border: '#F0C2BB',
			},
			'at-risk': {
				text: '#8A5710',
				bg: '#F8EFDC',
				glyph: '⚑',
			},
			'off-track': {
				text: '#B23A2E',
				bg: '#F9E9E6',
				glyph: '⚑',
			},
			'not-scheduled': {
				text: '#4B5565',
				bg: '#FFFFFF',
				glyph: '○',
				border: '#848E9E',
			},
			'changed-on-site': {
				text: '#8A5710',
				bg: '#F8EFDC',
				glyph: '⇄',
			},
			'couldnt-publish': {
				text: '#B23A2E',
				bg: '#FFFFFF',
				glyph: '⟳',
				border: '#F0C2BB',
			},
			expired: {
				text: '#B23A2E',
				bg: '#FFFFFF',
				glyph: '✕',
				border: '#F0C2BB',
			},
			ai: {
				text: '#592FBC',
				bg: '#F5F1FE',
				glyph: '✦',
				border: '#D6C6FB',
			},
		},
		notice: {
			info: {
				bg: '#F2F5F9',
				border: '#D9E1EC',
				icon: '#4A6285',
				text: '#0F172A',
			},
			success: {
				bg: '#EEF7F2',
				border: '#CDE7D8',
				icon: '#0F7A4C',
				text: '#0F172A',
			},
			warning: {
				bg: '#FBF5E8',
				border: '#F1DFB6',
				icon: '#A86B0E',
				text: '#0F172A',
			},
			error: {
				bg: '#FBEFED',
				border: '#F2CDC7',
				icon: '#B23A2E',
				text: '#0F172A',
				'banner-text': '#7A2219',
			},
		},
		campaign: {
			violet: '#6D3FD6',
			blue: '#2F62C8',
			sky: '#1E7FB8',
			rose: '#C2417F',
			red: '#C8372B',
			green: '#0F8A5C',
			amber: '#B97510',
			slate: '#64748B',
		},
		chart: {
			series: {
				'1': '#6D3FD6',
				'2': '#0F8A5C',
				'3': '#A86B0E',
				'4': '#E2647A',
				'5': '#64748B',
				'6': '#3593D8',
			},
			comparison: '#98A2B3',
			column: '#BA9FF9',
			grid: '#EEF0F3',
			baseline: '#E5E7EB',
			up: '#0F7A4C',
			down: '#B23A2E',
		},
		avatar: {
			blue: {
				bg: '#E7EFFA',
				text: '#1D5A9A',
			},
			violet: {
				bg: '#EFE9FD',
				text: '#5A30BD',
			},
			mint: {
				bg: '#E6F3EC',
				text: '#0F6B45',
			},
			amber: {
				bg: '#F8EFDC',
				text: '#80500D',
			},
			rose: {
				bg: '#FBE9F1',
				text: '#9C2F62',
			},
			sky: {
				bg: '#E6F3FA',
				text: '#17607F',
			},
			orange: {
				bg: '#FCEDE3',
				text: '#9A4512',
			},
			slate: {
				bg: '#F1F3F5',
				text: '#4B5565',
			},
		},
		illustration: {
			line: '#6D3FD6',
			tint: '#EAE2FD',
			muted: '#CBD2DC',
			paper: '#FFFFFF',
		},
		'tint-sky': '#E3F2FF',
		'tint-sky-ink': '#0A5FB4',
		'tint-mint': '#DCF7E4',
		'tint-mint-ink': '#17733A',
		'tint-lilac': '#ECEBFF',
		'tint-lilac-ink': '#4A4EE8',
		'tint-pink': '#FFE6F0',
		'tint-pink-ink': '#B8175A',
		'tint-peach': '#FFECD9',
		'tint-peach-ink': '#A84D08',
		'tint-yellow': '#FFF6BF',
		'tint-yellow-ink': '#7A5D00',
		'tint-lime': '#ECFCB4',
		'tint-lime-ink': '#3F6200',
		'tint-teal': '#D6F7F1',
		'tint-teal-ink': '#0D7466',
	},
	font: {
		family: {
			sans: '"Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
			mono: '"JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
		},
		weight: {
			regular: 400,
			medium: 500,
			semibold: 600,
			bold: 700,
		},
		size: {
			'2xs': '11px',
			xs: '12px',
			sm: '13px',
			md: '14px',
			base: '15px',
			lg: '16px',
			xl: '18px',
			'xl-modal': '20px',
			'2xl': '30px',
			display: '32px',
			stat: '30px',
			editor: '17px',
			'editor-h2': '24px',
			'editor-h3': '20px',
			'editor-title': '40px',
		},
		lineHeight: {
			tight: 1.15,
			heading: 1.2,
			snug: 1.35,
			normal: 1.5,
			body: 1.6,
			editor: 1.75,
		},
		letterSpacing: {
			eyebrow: '0.06em',
			tight: '-0.018em',
			display: '-0.032em',
			stat: '-0.03em',
			none: '0',
		},
		feature: {
			numeric: 'tabular-nums',
			inter: '"cv11" 1, "ss01" 1',
		},
	},
	text: {
		eyebrow: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '12px',
			fontWeight: 500,
			lineHeight: 1.5,
			letterSpacing: '0.06em',
			textTransform: 'uppercase',
			color: '#5F6E85',
		},
		label: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '13px',
			fontWeight: 500,
			lineHeight: 1.5,
			color: '#566881',
		},
		'section-title': {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '16px',
			fontWeight: 600,
			lineHeight: 1.35,
			letterSpacing: '-0.018em',
			color: '#0F172A',
		},
		sm: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '13px',
			fontWeight: 400,
			lineHeight: 1.5,
			color: '#566881',
			fontVariantNumeric: 'tabular-nums',
		},
		md: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '14px',
			fontWeight: 400,
			lineHeight: 1.5,
			fontVariantNumeric: 'tabular-nums',
		},
		base: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '15px',
			fontWeight: 400,
			lineHeight: 1.6,
			fontVariantNumeric: 'tabular-nums',
		},
		lg: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '16px',
			fontWeight: 600,
			lineHeight: 1.35,
			letterSpacing: '-0.018em',
		},
		xl: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '18px',
			fontWeight: 600,
			lineHeight: 1.35,
			letterSpacing: '-0.018em',
		},
		'xl-modal': {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '20px',
			fontWeight: 600,
			lineHeight: 1.35,
			letterSpacing: '-0.018em',
		},
		'2xl': {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '30px',
			fontWeight: 700,
			lineHeight: 1.2,
			letterSpacing: '-0.032em',
		},
		display: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '32px',
			fontWeight: 600,
			lineHeight: 1.15,
			letterSpacing: '-0.032em',
		},
		stat: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '30px',
			fontWeight: 600,
			lineHeight: 1.15,
			letterSpacing: '-0.03em',
			fontVariantNumeric: 'tabular-nums',
		},
		mono: {
			fontFamily: {
				'0': 'JetBrains Mono',
				'1': 'ui-monospace',
				'2': 'SFMono-Regular',
				'3': 'Menlo',
				'4': 'Consolas',
				'5': 'monospace',
			},
			fontSize: '13px',
			fontWeight: 400,
			lineHeight: 1.5,
		},
		editor: {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '17px',
			fontWeight: 400,
			lineHeight: 1.75,
		},
		'editor-h2': {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '24px',
			fontWeight: 600,
			lineHeight: 1.35,
			letterSpacing: '-0.018em',
		},
		'editor-h3': {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '20px',
			fontWeight: 600,
			lineHeight: 1.35,
			letterSpacing: '-0.018em',
		},
		'editor-title': {
			fontFamily: {
				'0': 'Inter',
				'1': '-apple-system',
				'2': 'BlinkMacSystemFont',
				'3': 'Segoe UI',
				'4': 'Roboto',
				'5': 'Helvetica Neue',
				'6': 'Arial',
				'7': 'sans-serif',
			},
			fontSize: '40px',
			fontWeight: 700,
			lineHeight: 1.15,
			letterSpacing: '-0.032em',
		},
	},
	space: {
		'0': '0px',
		'1': '4px',
		'2': '8px',
		'3': '12px',
		'4': '16px',
		'5': '20px',
		'6': '24px',
		'8': '32px',
		'10': '40px',
		'12': '48px',
		'16': '64px',
		'0-5': '2px',
	},
	size: {
		control: {
			sm: '32px',
			md: '36px',
			lg: '40px',
		},
		icon: {
			sm: '14px',
			md: '16px',
			lg: '18px',
		},
		avatar: {
			xs: '18px',
			sm: '24px',
			md: '28px',
			lg: '32px',
		},
		'target-min': '24px',
		row: {
			min: '48px',
			table: '48px',
			'table-compact': '40px',
			list: '60px',
			'list-lg': '72px',
		},
		pill: '22px',
		layout: {
			'form-max': '1280px',
			'settings-body-max': '960px',
			'editor-measure': '720px',
			drawer: '480px',
			'drawer-wide': '520px',
			notifications: '416px',
			dialog: '560px',
			'dialog-wide': '600px',
			command: '640px',
			'side-nav': '232px',
			rail: '360px',
			'filter-panel': '288px',
			'menu-min': '220px',
		},
	},
	radius: {
		xs: '6px',
		sm: '8px',
		md: '12px',
		tray: '10px',
		lg: '14px',
		xl: '16px',
		pill: '999px',
	},
	border: {
		width: {
			hairline: '1px',
			control: '1.5px',
			focus: '2px',
		},
	},
	shadow: {
		'1': '0 0 0 1px rgba(15,23,42,.06), 0 1px 2px rgba(15,23,42,.04), 0 4px 10px -4px rgba(15,23,42,.06), 0 14px 28px -16px rgba(15,23,42,.10)',
		'2': '0 0 0 1px rgba(15,23,42,.06), 0 4px 10px -2px rgba(15,23,42,.07), 0 16px 32px -8px rgba(15,23,42,.12)',
		none: 'none',
		raised: '0 0 0 1px rgba(15,23,42,.06), 0 1px 2px rgba(15,23,42,.04), 0 4px 10px -4px rgba(15,23,42,.06), 0 14px 28px -16px rgba(15,23,42,.10)',
		'raised-hover': '0 0 0 1px rgba(15,23,42,.08), 0 2px 4px rgba(15,23,42,.05), 0 10px 20px -6px rgba(15,23,42,.10), 0 24px 40px -20px rgba(15,23,42,.16)',
		floating: '0 0 0 1px rgba(15,23,42,.06), 0 4px 10px -2px rgba(15,23,42,.07), 0 16px 32px -8px rgba(15,23,42,.12)',
		overlay: '0 0 0 1px rgba(15,23,42,.05), 0 12px 24px -6px rgba(15,23,42,.09), 0 32px 64px -16px rgba(15,23,42,.20)',
		drag: '0 0 0 1px rgba(109,63,214,.18), 0 16px 32px -8px rgba(15,23,42,.22), 0 6px 12px -4px rgba(15,23,42,.10)',
		segment: '0 1px 2px rgba(15,23,42,.08), 0 0 0 1px rgba(15,23,42,.04)',
		control: '0 1px 2px rgba(15,23,42,.05)',
		track: '0 0 0 1px rgba(15,23,42,.07), 0 1px 2px rgba(15,23,42,.05)',
		tile: 'inset 0 1px 0 rgba(255,255,255,.28), inset 0 0 0 1px rgba(38,19,83,.12), 0 1px 2px rgba(58,31,122,.28), 0 8px 18px -6px rgba(109,63,214,.5)',
		illustration: 'drop-shadow(0 14px 22px rgba(109,63,214,.16)) drop-shadow(0 2px 4px rgba(15,23,42,.06))',
		focus: '0 0 0 1px #6D3FD6, 0 0 0 4px rgba(109,63,214,.16)',
		'focus-filled': '0 0 0 2px #9B7BF2, 0 0 0 5px rgba(109,63,214,.12)',
		primary: '0 1px 2px rgba(58,31,122,.24), inset 0 1px 0 rgba(255,255,255,.12)',
		'primary-hover': '0 3px 8px -2px rgba(58,31,122,.32), inset 0 1px 0 rgba(255,255,255,.12)',
		'primary-glow': '0 4px 12px -6px rgba(109,63,214,.55)',
		'primary-glow-hover': '0 8px 18px -8px rgba(109,63,214,.6)',
		pressed: 'inset 0 1px 2px rgba(15,23,42,.12)',
		'ring-white': '0 0 0 2px #FFFFFF',
	},
	focus: {
		width: '2px',
		offset: '2px',
		color: '#6D3FD6',
	},
	motion: {
		duration: {
			instant: '0ms',
			fast: '120ms',
			base: '180ms',
			moderate: '240ms',
			slow: '300ms',
			celebrate: '480ms',
			shimmer: '1600ms',
		},
		easing: {
			standard: 'cubic-bezier(.2,0,0,1)',
			enter: 'cubic-bezier(.05,.7,.1,1)',
			exit: 'cubic-bezier(.3,0,.8,.15)',
			spring: 'cubic-bezier(.34,1.56,.64,1)',
			linear: 'linear',
		},
		delay: {
			tooltip: '500ms',
			spinner: '300ms',
			toast: '5000ms',
			undo: '8000ms',
			stagger: '30ms',
			skeleton: '150ms',
			'skeleton-min': '400ms',
		},
		distance: {
			popover: '4px',
			toast: '8px',
			dialog: '8px',
			lift: '2px',
		},
		scale: {
			dialog: 0.98,
			press: 0.98,
		},
	},
	z: {
		base: 0,
		raised: 1,
		sticky: 20,
		drawer: 100000,
		dialog: 100010,
		popover: 100020,
		toast: 100030,
		tooltip: 100040,
	},
	breakpoint: {
		sm: '600px',
		md: '782px',
		lg: '960px',
		xl: '1280px',
		'2xl': '1440px',
	},
} as const;

/** Every token path in tokens.json. */
export type TokenPath =
	| 'color.violet.50'
	| 'color.violet.100'
	| 'color.violet.200'
	| 'color.violet.300'
	| 'color.violet.400'
	| 'color.violet.500'
	| 'color.violet.600'
	| 'color.violet.700'
	| 'color.violet.800'
	| 'color.violet.900'
	| 'color.violet.950'
	| 'color.page'
	| 'color.surface'
	| 'color.surface-2'
	| 'color.surface-weekend'
	| 'color.level.canvas'
	| 'color.level.raised'
	| 'color.level.floating'
	| 'color.line'
	| 'color.line-control'
	| 'color.line-input'
	| 'color.line-strong'
	| 'color.line-field'
	| 'color.line-field-hover'
	| 'color.ink'
	| 'color.ink-2'
	| 'color.ink-3'
	| 'color.ink-menu'
	| 'color.accent'
	| 'color.accent-hover'
	| 'color.accent-pressed'
	| 'color.accent-tint'
	| 'color.accent-tint-strong'
	| 'color.glow'
	| 'color.glow-soft'
	| 'color.on-accent'
	| 'color.danger'
	| 'color.danger-hover'
	| 'color.on-danger'
	| 'color.bubble'
	| 'color.scrim'
	| 'color.skeleton'
	| 'color.skeleton-highlight'
	| 'color.focus'
	| 'color.focus-halo'
	| 'color.focus-filled'
	| 'color.toast'
	| 'color.toast-link'
	| 'color.status.draft.text'
	| 'color.status.draft.bg'
	| 'color.status.draft.dot'
	| 'color.status.in-review.text'
	| 'color.status.in-review.bg'
	| 'color.status.in-review.dot'
	| 'color.status.needs-changes.text'
	| 'color.status.needs-changes.bg'
	| 'color.status.needs-changes.dot'
	| 'color.status.approved.text'
	| 'color.status.approved.bg'
	| 'color.status.approved.dot'
	| 'color.status.scheduled.text'
	| 'color.status.scheduled.bg'
	| 'color.status.scheduled.dot'
	| 'color.status.published.text'
	| 'color.status.published.bg'
	| 'color.status.published.dot'
	| 'color.flag.overdue.text'
	| 'color.flag.overdue.bg'
	| 'color.flag.overdue.glyph'
	| 'color.flag.overdue.border'
	| 'color.flag.at-risk.text'
	| 'color.flag.at-risk.bg'
	| 'color.flag.at-risk.glyph'
	| 'color.flag.off-track.text'
	| 'color.flag.off-track.bg'
	| 'color.flag.off-track.glyph'
	| 'color.flag.not-scheduled.text'
	| 'color.flag.not-scheduled.bg'
	| 'color.flag.not-scheduled.glyph'
	| 'color.flag.not-scheduled.border'
	| 'color.flag.changed-on-site.text'
	| 'color.flag.changed-on-site.bg'
	| 'color.flag.changed-on-site.glyph'
	| 'color.flag.couldnt-publish.text'
	| 'color.flag.couldnt-publish.bg'
	| 'color.flag.couldnt-publish.glyph'
	| 'color.flag.couldnt-publish.border'
	| 'color.flag.expired.text'
	| 'color.flag.expired.bg'
	| 'color.flag.expired.glyph'
	| 'color.flag.expired.border'
	| 'color.flag.ai.text'
	| 'color.flag.ai.bg'
	| 'color.flag.ai.glyph'
	| 'color.flag.ai.border'
	| 'color.notice.info.bg'
	| 'color.notice.info.border'
	| 'color.notice.info.icon'
	| 'color.notice.info.text'
	| 'color.notice.success.bg'
	| 'color.notice.success.border'
	| 'color.notice.success.icon'
	| 'color.notice.success.text'
	| 'color.notice.warning.bg'
	| 'color.notice.warning.border'
	| 'color.notice.warning.icon'
	| 'color.notice.warning.text'
	| 'color.notice.error.bg'
	| 'color.notice.error.border'
	| 'color.notice.error.icon'
	| 'color.notice.error.text'
	| 'color.notice.error.banner-text'
	| 'color.campaign.violet'
	| 'color.campaign.blue'
	| 'color.campaign.sky'
	| 'color.campaign.rose'
	| 'color.campaign.red'
	| 'color.campaign.green'
	| 'color.campaign.amber'
	| 'color.campaign.slate'
	| 'color.chart.series.1'
	| 'color.chart.series.2'
	| 'color.chart.series.3'
	| 'color.chart.series.4'
	| 'color.chart.series.5'
	| 'color.chart.series.6'
	| 'color.chart.comparison'
	| 'color.chart.column'
	| 'color.chart.grid'
	| 'color.chart.baseline'
	| 'color.chart.up'
	| 'color.chart.down'
	| 'color.avatar.blue.bg'
	| 'color.avatar.blue.text'
	| 'color.avatar.violet.bg'
	| 'color.avatar.violet.text'
	| 'color.avatar.mint.bg'
	| 'color.avatar.mint.text'
	| 'color.avatar.amber.bg'
	| 'color.avatar.amber.text'
	| 'color.avatar.rose.bg'
	| 'color.avatar.rose.text'
	| 'color.avatar.sky.bg'
	| 'color.avatar.sky.text'
	| 'color.avatar.orange.bg'
	| 'color.avatar.orange.text'
	| 'color.avatar.slate.bg'
	| 'color.avatar.slate.text'
	| 'color.illustration.line'
	| 'color.illustration.tint'
	| 'color.illustration.muted'
	| 'color.illustration.paper'
	| 'color.tint-sky'
	| 'color.tint-sky-ink'
	| 'color.tint-mint'
	| 'color.tint-mint-ink'
	| 'color.tint-lilac'
	| 'color.tint-lilac-ink'
	| 'color.tint-pink'
	| 'color.tint-pink-ink'
	| 'color.tint-peach'
	| 'color.tint-peach-ink'
	| 'color.tint-yellow'
	| 'color.tint-yellow-ink'
	| 'color.tint-lime'
	| 'color.tint-lime-ink'
	| 'color.tint-teal'
	| 'color.tint-teal-ink'
	| 'font.family.sans'
	| 'font.family.mono'
	| 'font.weight.regular'
	| 'font.weight.medium'
	| 'font.weight.semibold'
	| 'font.weight.bold'
	| 'font.size.2xs'
	| 'font.size.xs'
	| 'font.size.sm'
	| 'font.size.md'
	| 'font.size.base'
	| 'font.size.lg'
	| 'font.size.xl'
	| 'font.size.xl-modal'
	| 'font.size.2xl'
	| 'font.size.display'
	| 'font.size.stat'
	| 'font.size.editor'
	| 'font.size.editor-h2'
	| 'font.size.editor-h3'
	| 'font.size.editor-title'
	| 'font.lineHeight.tight'
	| 'font.lineHeight.heading'
	| 'font.lineHeight.snug'
	| 'font.lineHeight.normal'
	| 'font.lineHeight.body'
	| 'font.lineHeight.editor'
	| 'font.letterSpacing.eyebrow'
	| 'font.letterSpacing.tight'
	| 'font.letterSpacing.display'
	| 'font.letterSpacing.stat'
	| 'font.letterSpacing.none'
	| 'font.feature.numeric'
	| 'font.feature.inter'
	| 'text.eyebrow'
	| 'text.label'
	| 'text.section-title'
	| 'text.sm'
	| 'text.md'
	| 'text.base'
	| 'text.lg'
	| 'text.xl'
	| 'text.xl-modal'
	| 'text.2xl'
	| 'text.display'
	| 'text.stat'
	| 'text.mono'
	| 'text.editor'
	| 'text.editor-h2'
	| 'text.editor-h3'
	| 'text.editor-title'
	| 'space.0'
	| 'space.1'
	| 'space.2'
	| 'space.3'
	| 'space.4'
	| 'space.5'
	| 'space.6'
	| 'space.8'
	| 'space.10'
	| 'space.12'
	| 'space.16'
	| 'space.0-5'
	| 'size.control.sm'
	| 'size.control.md'
	| 'size.control.lg'
	| 'size.icon.sm'
	| 'size.icon.md'
	| 'size.icon.lg'
	| 'size.avatar.xs'
	| 'size.avatar.sm'
	| 'size.avatar.md'
	| 'size.avatar.lg'
	| 'size.target-min'
	| 'size.row.min'
	| 'size.row.table'
	| 'size.row.table-compact'
	| 'size.row.list'
	| 'size.row.list-lg'
	| 'size.pill'
	| 'size.layout.form-max'
	| 'size.layout.settings-body-max'
	| 'size.layout.editor-measure'
	| 'size.layout.drawer'
	| 'size.layout.drawer-wide'
	| 'size.layout.notifications'
	| 'size.layout.dialog'
	| 'size.layout.dialog-wide'
	| 'size.layout.command'
	| 'size.layout.side-nav'
	| 'size.layout.rail'
	| 'size.layout.filter-panel'
	| 'size.layout.menu-min'
	| 'radius.xs'
	| 'radius.sm'
	| 'radius.md'
	| 'radius.tray'
	| 'radius.lg'
	| 'radius.xl'
	| 'radius.pill'
	| 'border.width.hairline'
	| 'border.width.control'
	| 'border.width.focus'
	| 'shadow.1'
	| 'shadow.2'
	| 'shadow.none'
	| 'shadow.raised'
	| 'shadow.raised-hover'
	| 'shadow.floating'
	| 'shadow.overlay'
	| 'shadow.drag'
	| 'shadow.segment'
	| 'shadow.control'
	| 'shadow.track'
	| 'shadow.tile'
	| 'shadow.illustration'
	| 'shadow.focus'
	| 'shadow.focus-filled'
	| 'shadow.primary'
	| 'shadow.primary-hover'
	| 'shadow.primary-glow'
	| 'shadow.primary-glow-hover'
	| 'shadow.pressed'
	| 'shadow.ring-white'
	| 'focus.width'
	| 'focus.offset'
	| 'focus.color'
	| 'motion.duration.instant'
	| 'motion.duration.fast'
	| 'motion.duration.base'
	| 'motion.duration.moderate'
	| 'motion.duration.slow'
	| 'motion.duration.celebrate'
	| 'motion.duration.shimmer'
	| 'motion.easing.standard'
	| 'motion.easing.enter'
	| 'motion.easing.exit'
	| 'motion.easing.spring'
	| 'motion.easing.linear'
	| 'motion.delay.tooltip'
	| 'motion.delay.spinner'
	| 'motion.delay.toast'
	| 'motion.delay.undo'
	| 'motion.delay.stagger'
	| 'motion.delay.skeleton'
	| 'motion.delay.skeleton-min'
	| 'motion.distance.popover'
	| 'motion.distance.toast'
	| 'motion.distance.dialog'
	| 'motion.distance.lift'
	| 'motion.scale.dialog'
	| 'motion.scale.press'
	| 'z.base'
	| 'z.raised'
	| 'z.sticky'
	| 'z.drawer'
	| 'z.dialog'
	| 'z.popover'
	| 'z.toast'
	| 'z.tooltip'
	| 'breakpoint.sm'
	| 'breakpoint.md'
	| 'breakpoint.lg'
	| 'breakpoint.xl'
	| 'breakpoint.2xl';

/** The CSS custom property name of a token: `color.ink-3` → `--eo-color-ink-3`. */
export function cssVarName( path: TokenPath ): string {
	return `--eo-${ path
		.split( '.' )
		.map( ( part ) => part.replace( /([a-z0-9])([A-Z])/g, '$1-$2' ).toLowerCase() )
		.join( '-' ) }`;
}

/** `var(--eo-…)` for a token, for inline styles. */
export function cssVar( path: TokenPath ): string {
	return `var(${ cssVarName( path ) })`;
}

export type StatusSlug = 'draft' | 'in-review' | 'needs-changes' | 'approved' | 'scheduled' | 'published';
export type FlagSlug = 'overdue' | 'at-risk' | 'off-track' | 'not-scheduled' | 'changed-on-site' | 'couldnt-publish' | 'expired' | 'ai';
export type CampaignColorName = 'violet' | 'blue' | 'sky' | 'rose' | 'red' | 'green' | 'amber' | 'slate';
export type AvatarTintName = 'blue' | 'violet' | 'mint' | 'amber' | 'rose' | 'sky' | 'orange' | 'slate';

export interface StatusStyle {
	slug: StatusSlug;
	text: string;
	bg: string;
	dot: string;
	vars: { text: string; bg: string; dot: string };
}

export interface FlagStyle {
	slug: FlagSlug;
	text: string;
	bg: string;
	glyph: string;
	border?: string;
	vars: { text: string; bg: string; border?: string };
}

export const statusSlugs: readonly StatusSlug[] = [ 'draft', 'in-review', 'needs-changes', 'approved', 'scheduled', 'published' ];
export const flagSlugs: readonly FlagSlug[] = [ 'overdue', 'at-risk', 'off-track', 'not-scheduled', 'changed-on-site', 'couldnt-publish', 'expired', 'ai' ];

/** The fixed style of a built-in status (tokens.md §2.2), or undefined for an unknown slug. */
export function statusStyle( slug: string ): StatusStyle | undefined {
	if ( ! ( statusSlugs as readonly string[] ).includes( slug ) ) {
		return undefined;
	}
	const s = slug as StatusSlug;
	const t = tokens.color.status[ s ];
	return {
		slug: s,
		text: t.text,
		bg: t.bg,
		dot: t.dot,
		vars: {
			text: `var(--eo-color-status-${ s }-text)`,
			bg: `var(--eo-color-status-${ s }-bg)`,
			dot: `var(--eo-color-status-${ s }-dot)`,
		},
	};
}

/** The style of a flag pill (tokens.md §2.2), or undefined for an unknown slug. */
export function flagStyle( slug: string ): FlagStyle | undefined {
	if ( ! ( flagSlugs as readonly string[] ).includes( slug ) ) {
		return undefined;
	}
	const f = slug as FlagSlug;
	const t: { text: string; bg: string; glyph: string; border?: string } = tokens.color.flag[ f ];
	return {
		slug: f,
		text: t.text,
		bg: t.bg,
		glyph: t.glyph,
		...( t.border ? { border: t.border } : {} ),
		vars: {
			text: `var(--eo-color-flag-${ f }-text)`,
			bg: `var(--eo-color-flag-${ f }-bg)`,
			...( t.border ? { border: `var(--eo-color-flag-${ f }-border)` } : {} ),
		},
	};
}

/** The campaign palette in picker order (tokens.md §2.4). */
export const campaignColors: ReadonlyArray< { name: CampaignColorName; value: string } > = [
	{ name: 'violet', value: '#6D3FD6' },
	{ name: 'blue', value: '#2F62C8' },
	{ name: 'sky', value: '#1E7FB8' },
	{ name: 'rose', value: '#C2417F' },
	{ name: 'red', value: '#C8372B' },
	{ name: 'green', value: '#0F8A5C' },
	{ name: 'amber', value: '#B97510' },
	{ name: 'slate', value: '#64748B' },
];

/** Chart series colours in their fixed order; a 7th series folds into "Other" (tokens.md §2.5). */
export const chartSeries: readonly string[] = [ '#6D3FD6', '#0F8A5C', '#A86B0E', '#E2647A', '#64748B', '#3593D8' ];

/** Avatar tints, picked by a stable hash of the user ID (EO-DS-008). */
export const avatarTints: ReadonlyArray< { name: AvatarTintName; bg: string; text: string } > = [
	{ name: 'blue', bg: '#E7EFFA', text: '#1D5A9A' },
	{ name: 'violet', bg: '#EFE9FD', text: '#5A30BD' },
	{ name: 'mint', bg: '#E6F3EC', text: '#0F6B45' },
	{ name: 'amber', bg: '#F8EFDC', text: '#80500D' },
	{ name: 'rose', bg: '#FBE9F1', text: '#9C2F62' },
	{ name: 'sky', bg: '#E6F3FA', text: '#17607F' },
	{ name: 'orange', bg: '#FCEDE3', text: '#9A4512' },
	{ name: 'slate', bg: '#F1F3F5', text: '#4B5565' },
];

/** Breakpoints in px, for useMediaQuery (CSS variables can't be used in @media). */
export const breakpoints = {
	'sm': 600,
	'md': 782,
	'lg': 960,
	'xl': 1280,
	'2xl': 1440,
} as const;
