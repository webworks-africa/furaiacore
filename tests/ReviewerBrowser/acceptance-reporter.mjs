// Mandatory browser acceptance must not become green through skipped tests.
export default class AcceptanceReporter {
  #suite = null;
  onBegin(_config, suite) { this.#suite = suite; }
  onEnd(result) {
    const tests = this.#suite?.allTests() ?? [];
    if (tests.length === 0 || tests.some(test => test.expectedStatus !== 'passed' || test.results.length !== 1 || test.results[0].status !== 'passed')) {
      console.error('Reviewer browser acceptance requires one passing execution per test, with zero skips or expected failures.');
      return { status: 'failed' };
    }
    return { status: result.status };
  }
}
