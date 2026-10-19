import test from 'node:test';
import assert from 'node:assert/strict';
import AcceptanceReporter from '../ReviewerBrowser/acceptance-reporter.mjs';
const report = (tests, status = 'passed') => {
  const reporter = new AcceptanceReporter();
  reporter.onBegin({}, { allTests: () => tests });
  return reporter.onEnd({ status }).status;
};
test('browser acceptance preserves actual success and failure status', () => {
  const executed = [{ expectedStatus: 'passed', results: [{ status: 'passed' }] }];
  assert.equal(report(executed), 'passed');
  for (const status of ['failed', 'interrupted', 'timedout']) assert.equal(report(executed, status), status);
});
test('browser acceptance rejects static and runtime skips even if runner would pass', () => {
  assert.equal(report([{ expectedStatus: 'skipped', results: [] }]), 'failed');
  assert.equal(report([{ expectedStatus: 'passed', results: [{ status: 'skipped' }] }]), 'failed');
  assert.equal(report([{ expectedStatus: 'failed', results: [{ status: 'failed' }] }]), 'failed');
  assert.equal(report([{ expectedStatus: 'passed', results: [] }]), 'failed');
  assert.equal(report([{ expectedStatus: 'passed', results: [{ status: 'failed' }, { status: 'passed' }] }]), 'failed');
});
test('browser acceptance rejects an empty suite', () => {
  assert.equal(report([]), 'failed');
});
