/* Guided setup for a connected service, one entry per service. Lane setup-recipes (W-0561): the steps live in
 * setupRecipes.json, which the server reads too (App\Services\Integrations\SetupRecipes). A new service gets a
 * wizard by adding its steps there and its words to c_personal.json (srp_<id>_...).
 * RECIPES holds the services of the connected services page. NODE_RECIPES holds the services of the node itself.
 * Step kinds: need | read | fields | sign_in | check | pick | sync | open | finish. */
import data from './setupRecipes.json';

export const RECIPES = data.services;
export const NODE_RECIPES = data.node;

/* Kinds whose title and body are shared by every recipe. */
export const COMMON_KINDS = ['need', 'fields', 'sign_in', 'check', 'pick', 'sync', 'finish'];
