import { test } from 'node:test';
import assert from 'node:assert/strict';
import { sleptFor } from '../src/utils/wake-watch.js';

test('a check that comes on time is not sleep', () => {
  assert.equal(sleptFor(1_000_000, 1_010_000), 0);
});

test('a busy event loop that delays a check by half a minute is not sleep', () => {
  assert.equal(sleptFor(1_000_000, 1_040_000), 0);
});

test('a check that comes an hour late reports how long the computer slept', () => {
  assert.equal(sleptFor(1_000_000, 1_000_000 + 3_600_000), 3_600_000);
});

test('the first check has nothing to compare with', () => {
  assert.equal(sleptFor(0, 5_000_000), 0);
});

test('a clock set back does not count as sleep', () => {
  assert.equal(sleptFor(5_000_000, 1_000_000), 0);
});
