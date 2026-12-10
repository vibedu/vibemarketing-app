"use strict";
/*
 * Characterization tests for the money/date core of the Vibe Marketing app.
 * These exercise the REAL helpers lifted from index.html (see extract.js), so a
 * change to the billing maths that breaks an invariant fails here.
 *
 * Run: node --test   (or: npm test)
 */
const test = require("node:test");
const assert = require("node:assert/strict");
const { loadCalc, NAMES } = require("./extract.js");

const C = loadCalc();

test("every expected helper was found in index.html", () => {
  for (const n of NAMES) assert.equal(typeof C[n], "function", n + " should be a function");
  assert.equal(C.OUT_RATE_DEFAULT, 15);
});

test("r2 rounds to paise and kills float noise", () => {
  assert.equal(C.r2(0.1), 0.1);
  assert.equal(C.r2(3492.7200000000003), 3492.72);
  assert.equal(C.r2(100), 100);
  assert.equal(C.r2("abc"), 0);
  assert.equal(C.r2(null), 0);
});

test("advanceRate: blank/invalid is 0, otherwise clamped 0..100", () => {
  assert.equal(C.advanceRate({ advancePct: "" }), 0);
  assert.equal(C.advanceRate({ advancePct: null }), 0);
  assert.equal(C.advanceRate({ advancePct: undefined }), 0);
  assert.equal(C.advanceRate({ advancePct: "oops" }), 0);
  assert.equal(C.advanceRate({}), 0);
  assert.equal(C.advanceRate({ advancePct: "50" }), 50);
  assert.equal(C.advanceRate({ advancePct: 50 }), 50);
  assert.equal(C.advanceRate({ advancePct: 150 }), 100);
  assert.equal(C.advanceRate({ advancePct: -5 }), 0);
  assert.equal(C.advanceRate({ advancePct: 0 }), 0);
});

test("spanDays is inclusive and rejects reversed/missing ranges", () => {
  assert.equal(C.spanDays("2026-01-01", "2026-01-10"), 10);
  assert.equal(C.spanDays("2026-01-01", "2026-01-01"), 1);
  assert.equal(C.spanDays("2026-01-10", "2026-01-01"), 0); // reversed
  assert.equal(C.spanDays("", "2026-01-10"), 0);
  assert.equal(C.spanDays("2026-01-01", ""), 0);
});

test("addDays handles forward, backward and month/year rollover", () => {
  assert.equal(C.addDays("2026-01-01", 5), "2026-01-06");
  assert.equal(C.addDays("2026-01-06", -5), "2026-01-01");
  assert.equal(C.addDays("2026-01-31", 1), "2026-02-01");
  assert.equal(C.addDays("2026-12-31", 1), "2027-01-01");
  assert.equal(C.addDays("2026-03-01", -1), "2026-02-28");
});

test("orderMath: intra-state GST splits into equal CGST/SGST", () => {
  const m = C.orderMath({ vehicles: 2, rate: 100, dayWise: true, days: 10, gst: true, advancePct: 50 });
  assert.equal(m.days, 10);
  assert.equal(m.base, 2000);
  assert.equal(m.sub, 2000);
  assert.equal(m.gst, 360);
  assert.equal(m.cgst, 180);
  assert.equal(m.sgst, 180);
  assert.equal(m.igst, 0);
  assert.equal(m.inter, false);
  assert.equal(m.total, 2360);
  assert.equal(m.advance, 1180);
});

test("orderMath: inter-state GST is a single IGST line", () => {
  const m = C.orderMath({ vehicles: 2, rate: 100, dayWise: true, days: 10, gst: true, igst: true });
  assert.equal(m.inter, true);
  assert.equal(m.cgst, 0);
  assert.equal(m.sgst, 0);
  assert.equal(m.igst, 360);
  assert.equal(m.gst, 360);
  assert.equal(m.total, 2360);
});

test("orderMath: no GST means no tax", () => {
  const m = C.orderMath({ vehicles: 1, rate: 1000, dayWise: true, days: 1, gst: false });
  assert.equal(m.sub, 1000);
  assert.equal(m.gst, 0);
  assert.equal(m.total, 1000);
});

test("orderMath: discount comes off the taxable base (GST on the net)", () => {
  const m = C.orderMath({ vehicles: 1, rate: 1000, dayWise: true, days: 1, discount: 200, gst: true, advancePct: "" });
  assert.equal(m.discount, 200);
  assert.equal(m.sub, 800);
  assert.equal(m.gst, 144); // 18% of 800
  assert.equal(m.total, 944);
  assert.equal(m.advance, 0); // blank advancePct
});

test("orderMath: a discount never drives the bill below zero", () => {
  const m = C.orderMath({ vehicles: 1, rate: 1000, dayWise: true, days: 1, discount: 5000, gst: true });
  assert.equal(m.discount, 1000);
  assert.equal(m.sub, 0);
  assert.equal(m.gst, 0);
  assert.equal(m.total, 0);
});

test("orderMath: outstation falls back to the standing rate, else to its own rate", () => {
  const def = C.orderMath({ vehicles: 1, rate: 0, dayWise: true, days: 1, outKm: 10, gst: false });
  assert.equal(def.outRate, 15); // OUT_RATE_DEFAULT
  assert.equal(def.outstation, 150);
  assert.equal(def.total, 150);

  const own = C.orderMath({ vehicles: 1, rate: 0, dayWise: true, days: 1, outKm: 10, outRate: 20, gst: false });
  assert.equal(own.outRate, 20);
  assert.equal(own.outstation, 200);

  const none = C.orderMath({ vehicles: 1, rate: 100, dayWise: true, days: 1, outKm: 0, gst: false });
  assert.equal(none.outstation, 0);
});

test("orderMath: tax carried to the paisa, only the grand total rounds (Round Off)", () => {
  const m = C.orderMath({ vehicles: 1, rate: 105, dayWise: true, days: 1, gst: true });
  assert.equal(m.sub, 105);
  assert.equal(m.gst, 18.9); // 18% of 105
  assert.equal(m.total, 124); // round(123.9)
  assert.equal(m.roundOff, 0.1); // 124 - 123.9
});

test("orderMath: a dated (non-day-wise) campaign takes its day count from the dates", () => {
  const m = C.orderMath({ vehicles: 1, rate: 10, start: "2026-01-01", end: "2026-01-05", gst: false });
  assert.equal(m.days, 5);
  assert.equal(m.base, 50);
  assert.equal(m.total, 50);
});

test("effectiveWindow: dated campaign keeps its dates; day-wise gets a real window", () => {
  assert.deepEqual(
    C.effectiveWindow({ start: "2026-01-01", end: "2026-01-10" }),
    { start: "2026-01-01", end: "2026-01-10" }
  );
  // day-wise: window is [start, start + (days-1)]
  assert.deepEqual(
    C.effectiveWindow({ dayWise: true, days: 3, start: "2026-01-01" }),
    { start: "2026-01-01", end: "2026-01-03" }
  );
});
