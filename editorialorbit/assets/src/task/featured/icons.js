/**
 * Turn and flip icons for Edit image, drawn like Lucide's (16 px, 1.75 stroke) because the
 * Orbit UI icon set has none. IconButton passes `size`, `strokeWidth` and `className`.
 */

/**
 * @param {Object} props
 * @param {number} [props.size]        Pixels.
 * @param {number} [props.strokeWidth] Stroke.
 * @param {string} [props.className]   Class.
 * @param {Object} props.children      Paths.
 */
function Svg( { size = 16, strokeWidth = 1.75, className, children } ) {
	return (
		<svg
			xmlns="http://www.w3.org/2000/svg"
			width={ size }
			height={ size }
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeWidth={ strokeWidth }
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
			focusable="false"
			className={ className }
		>
			{ children }
		</svg>
	);
}

export const IconRotateLeft = ( props ) => (
	<Svg { ...props }>
		<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
		<path d="M3 3v5h5" />
	</Svg>
);

export const IconRotateRight = ( props ) => (
	<Svg { ...props }>
		<path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8" />
		<path d="M21 3v5h-5" />
	</Svg>
);

export const IconFlipHorizontal = ( props ) => (
	<Svg { ...props }>
		<path d="m3 7 5 5-5 5V7" />
		<path d="m21 7-5 5 5 5V7" />
		<path d="M12 20v2" />
		<path d="M12 14v2" />
		<path d="M12 8v2" />
		<path d="M12 2v2" />
	</Svg>
);

export const IconFlipVertical = ( props ) => (
	<Svg { ...props }>
		<path d="m17 3-5 5-5-5h10" />
		<path d="m17 21-5-5-5 5h10" />
		<path d="M4 12H2" />
		<path d="M10 12H8" />
		<path d="M16 12h-2" />
		<path d="M22 12h-2" />
	</Svg>
);
