# scripts/test

- `run_js_tests.mjs`, `js_test_probe.mjs`: the JS test run (`npm test`).
- `wave_close_filter.txt`: the phpunit filter that every wave close runs (ballot secrecy, elections, navigation, the audit chain, the form lists, the rule mark, the schema rules, security, the text catalogues, the guided flows). The desk reads it at each close, adds the tests of the changed parts, and writes the time of the run into the file. `tests/js/waveCloseFilter.test.mjs` fails when a required word is removed.
