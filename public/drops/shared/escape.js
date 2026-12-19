/* =============================================================================
 * escape.js — the one HTML escaper every drop shares.
 * =============================================================================
 *
 * Classic script, loaded before every other drops script (shared/*.js and the
 * app's app.js), so pwEsc is a global by the time any of them runs. Each app
 * keeps its old local name as an alias (`const escapeHtml = pwEsc;`) so call
 * sites did not change.
 *
 * Escapes & < > " ' — safe in element text and in quoted attribute values
 * (either quote). Null-safe: null/undefined become "". It is NOT a JS-string
 * or URL escaper: build hrefs with encodeURIComponent first, then pwEsc.
 *
 * Do not name it escapeHtml here: chicken, lastcall and wall declare
 * `const escapeHtml` at top level, and a second global declaration of the
 * same name across classic scripts is a SyntaxError.
 */
function pwEsc(s) {
  return String(s ?? "").replace(/[&<>"']/g, (c) =>
    ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
}
