/**
 * The light "EditorialOrbit" admin colour scheme (EO-CORE-014).
 *
 * A stylesheet-only entry: webpack writes build/admin-scheme.css and admin-scheme-rtl.css,
 * which Core/Admin/ColorScheme.php registers with wp_admin_css_color(). The script this
 * entry also produces is never enqueued.
 */
import './admin-scheme.scss';
