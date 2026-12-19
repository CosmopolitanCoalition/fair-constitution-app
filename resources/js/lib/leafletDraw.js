/* The draw tools of the map editors (lane E1). leaflet-draw reads the global `L` when it loads and
   does not import Leaflet itself. A page opened by a full load (a plain link, a refresh, a typed
   address) loaded leaflet-draw BEFORE Leaflet: the builder put it in a file that did not ask for
   Leaflet, the load stopped with "L is not defined", and the app showed "The page could not be
   opened". This file is the one place that imports leaflet-draw. It imports Leaflet first, so the
   built file asks for Leaflet first. A page imports this file, never 'leaflet-draw' itself.
   The line that sets the global is what makes the built file ask for Leaflet: an import that is
   not used is dropped by the builder. */
import L from 'leaflet';
import 'leaflet-draw';

if (!globalThis.L) globalThis.L = L;

export default L;
