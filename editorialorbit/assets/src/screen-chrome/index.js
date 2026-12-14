/**
 * The frame around every EditorialOrbit screen inside wp-admin (R855).
 *
 * A stylesheet-only entry: AssetLoader::enqueue_screen() enqueues build/screen-chrome.css
 * on our screens only. It styles wp-admin's own parts around the `.eo-root` mount (the page
 * padding, the Help tab, the footer), so its rules are unlayered and scoped to
 * `body.editorialorbit-screen`. The script it also produces is never enqueued.
 */
import './screen-chrome.scss';
