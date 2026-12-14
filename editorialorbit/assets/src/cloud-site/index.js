/**
 * EditorialOrbit › EditorialOrbit Cloud on a connected site (SCR-CLD-06, R612): the same
 * section as Settings › EditorialOrbit Cloud on a main site, on its own page, because a
 * connected site has no Settings screen. Connect, switch the relay (and pick "Collect from the
 * relay" behind a firewall), monitoring and the rest, or disconnect.
 */
import { mount } from '@editorialorbit/ui/wp';
import CloudSection from '../cloud/CloudSection';

mount( '#eo-cloud-site', <CloudSection /> );
