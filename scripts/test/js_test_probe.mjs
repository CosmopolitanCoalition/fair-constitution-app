/* Loaded into each test file's process by run_js_tests.mjs. At the end of the process it writes one
   line with the peak memory of the process, so the runner knows what each file needs (W-0995). */
import { writeSync } from 'node:fs';

process.on('exit', () => {
    try {
        writeSync(2, '\n@@js-test-probe ' + JSON.stringify({ mb: Math.round(process.resourceUsage().maxRSS / 1024) }) + '\n');
    } catch { /* a closed pipe: the runner counts the file with no memory figure */ }
});
