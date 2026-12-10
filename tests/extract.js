"use strict";
/*
 * Pull the pure money/date helpers out of index.html and make them callable from
 * Node, WITHOUT changing the shipped app.
 *
 * Why this way: the app is a single file (index.html, in-browser Babel, no build
 * step), and several of these helpers are used on nearly every screen. Moving them
 * into a separate <script> the page loads would make the whole live app depend on
 * that asset loading in the right order (plus a service-worker precache bump) — a
 * white-screen risk for a money app that is already in production. OUT_RATE_DEFAULT
 * is also a mutable, settings-driven global, which makes a clean physical extract
 * fiddly. So instead we read the real source, lift the exact helper definitions,
 * and exercise THEM. If someone changes orderMath in index.html, these tests run
 * against the new code and catch a regression; if a helper is renamed or removed,
 * extraction throws loudly rather than passing silently.
 */
const fs = require("fs");
const path = require("path");

const INDEX = path.join(__dirname, "..", "index.html");

// Lift a single `const <name> = <initializer>;` from the source, brace/paren/string
// aware so braces or semicolons inside bodies, strings or comments don't fool it.
function grab(src, name) {
  const marker = "const " + name + " =";
  const at = src.indexOf(marker);
  if (at === -1) throw new Error("extract.js: could not find `" + marker + "` in index.html — did it get renamed?");
  let i = src.indexOf("=", at) + 1;
  let depth = 0;
  let str = null;       // current quote char while inside a string
  let line = false;     // inside a // comment
  let block = false;    // inside a /* */ comment
  for (; i < src.length; i++) {
    const c = src[i], n = src[i + 1], p = src[i - 1];
    if (line) { if (c === "\n") line = false; continue; }
    if (block) { if (c === "*" && n === "/") { block = false; i++; } continue; }
    if (str) { if (c === str && p !== "\\") str = null; continue; }
    if (c === '"' || c === "'" || c === "`") { str = c; continue; }
    if (c === "/" && n === "/") { line = true; i++; continue; }
    if (c === "/" && n === "*") { block = true; i++; continue; }
    if (c === "(" || c === "[" || c === "{") depth++;
    else if (c === ")" || c === "]" || c === "}") depth--;
    else if (c === ";" && depth === 0) break;
  }
  if (i >= src.length) throw new Error("extract.js: ran off the end extracting `" + name + "`");
  return src.slice(at, i + 1); // includes the trailing ;
}

// The money/date core and its dependency closure, in a safe declaration order.
const NAMES = [
  "pad2", "localDay", "today", "inr", "dmy", "daysTo",
  "spanDays", "addDays", "advanceRate", "r2", "orderMath", "effectiveWindow",
];

function loadCalc() {
  const src = fs.readFileSync(INDEX, "utf8");
  const parts = NAMES.map((n) => grab(src, n));
  // OUT_RATE_DEFAULT is a mutable settings-driven global in the app; seed its
  // default (15) so orderMath's outstation fallback behaves as it does on a fresh
  // install. Tests that care about a specific rate pass o.outRate explicitly.
  const body =
    '"use strict";\n' +
    "var OUT_RATE_DEFAULT = 15;\n" +
    parts.join("\n") +
    "\nreturn { " + NAMES.join(", ") + ", OUT_RATE_DEFAULT };\n";
  // eslint-disable-next-line no-new-func
  return new Function(body)();
}

module.exports = { loadCalc, NAMES, grab };
