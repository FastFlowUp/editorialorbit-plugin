# Widget

| | |
|---|---|
| Import | `import { Widget } from '@editorialorbit/ui'` |

## Variants and sizes
| Variant | Use |
|---|---|
| `plain` (default) | Most places |
| `loud` | Rarely |

| Size | Box |
|---|---|
| `sm` | 28px |

## States
| State | Look | Behaviour |
|---|---|---|
| Default | As the variant | — |
| Hover | Darker | — |
| Error | Not applicable: no error | — |

## Props
| Prop | Type | Default | Notes |
|---|---|---|---|
| `variant` | `'plain' \| 'loud'` | `'plain'` | |
| `items` | `{ value; label; disabled? }[]` | — | |
| `className` | `string` | — | |

`WidgetGroup` (`value: string[]`, `onChange`) wraps several.
