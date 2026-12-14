# EditorialOrbit plugin: source

The human-readable source of the [EditorialOrbit](https://wordpress.org/plugins/editorialorbit/) WordPress plugin: plan, write, approve and publish your editorial work inside WordPress.

This repository is published from our development repository on every release. Each release is one commit, tagged `v{version}`, matching the plugin version on wordpress.org.

## What's here

| Folder | What it is |
|---|---|
| `editorialorbit/` | The plugin. PHP in `src/`, JavaScript and SCSS source in `assets/src/`, compiled files in `build/` |
| `packages/ui/` | Orbit UI, the plugin's design system (React and TypeScript), compiled into `editorialorbit/build/orbit-ui*.js` |
| `packages/connector-core/` | Shared PHP for connecting sites, bundled into the plugin under `EditorialOrbit\Vendor\` |

## Build

Requirements: Node.js 26 or later with npm 11, PHP 8.1 or later and Composer 2.

```sh
npm ci
npm run build                 # Orbit UI first, then the plugin's JavaScript and CSS into editorialorbit/build/
cd editorialorbit
composer install --no-dev     # PHP dependencies, prefixed into vendor-prefixed/
```

The compiled JavaScript in `editorialorbit/build/` is produced by `@wordpress/scripts` (webpack) from `editorialorbit/assets/src/` and `packages/ui/src/`. WordPress's own React, components and data packages are used as externals, not bundled.

## Support and issues

Please use the [plugin's support forum on wordpress.org](https://wordpress.org/support/plugin/editorialorbit/) or [editorialorbit.com/support](https://editorialorbit.com/support). Pull requests aren't accepted here, because this repository is a published copy.

## License

GPL-3.0-or-later. See [LICENSE](LICENSE). Bundled third-party libraries keep their own GPL-compatible licenses, listed in `editorialorbit/readme.txt` under "Credits".
