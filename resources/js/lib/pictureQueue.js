/*
 * The pictures of the media library are read one after the other, a few at a time, and only those a person can see.
 * A browser reads six things of one address at a time. A folder of large pictures took all six, and a film that the
 * person started waited behind them (Voyager, 2026-12-31). While a film fills the screen no picture is read.
 * This file imports nothing, so a test reads it directly.
 */
export const AT_ONCE = 2;

export function pictureQueue({ make = () => new Image(), most = AT_ONCE } = {}) {
    const waiting = [], running = new Set();
    let held = false;
    function next() {
        while (!held && running.size < most && waiting.length) {
            const job = waiting.shift();
            const img = make();
            job.img = img;
            running.add(job);
            const over = good => () => { if (!running.delete(job)) return; job.done(good); next(); };
            img.onload = over(true);
            img.onerror = over(false);
            img.src = job.src;
        }
    }
    const drop = job => {
        const at = waiting.indexOf(job);
        if (at >= 0) waiting.splice(at, 1);
        // An empty address ends the reading.
        if (running.delete(job)) { job.img.onload = job.img.onerror = null; job.img.src = ''; next(); }
    };
    return {
        /** Asks for one picture. done(true) when it is there, done(false) when it cannot be read. Returns the way to call it off. */
        want(src, done) {
            const job = { src, done };
            waiting.push(job);
            next();
            return () => drop(job);
        },
        /** With true nothing more is read, and what is being read goes back to the front of the line. */
        hold(on) {
            held = on;
            if (!on) { next(); return; }
            for (const job of [...running].reverse()) { running.delete(job); job.img.onload = job.img.onerror = null; job.img.src = ''; waiting.unshift(job); }
        },
        count: () => ({ waiting: waiting.length, running: running.size }),
    };
}

/** The part of the page that scrolls around this element, or null for the page itself. A look ahead counts only from there. */
export function scrollerOf(node, style = n => getComputedStyle(n)) {
    for (let n = node?.parentElement; n; n = n.parentElement) if (/auto|scroll/.test(style(n).overflowY)) return n;
    return null;
}

/** The address of the small still picture of one file. */
export const stillSrc = path => `/workspace/media/picture?path=${encodeURIComponent(path)}`;
