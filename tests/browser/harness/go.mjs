// The fake node's one addition to the page: a test opens the next page inside the app, with no reload.
import { router } from '@inertiajs/vue3';

window.__go = (url) => new Promise((done) => { router.visit(url, { onFinish: () => done(true) }); });
