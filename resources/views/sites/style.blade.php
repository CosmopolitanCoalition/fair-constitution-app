{{-- Lane sites (W-0748): the fixed style of every public site page. No style text comes from an owner. --}}
<style nonce="{{ $nonce }}">
    :root { --accent: {{ $accent }}; }
    * { box-sizing: border-box; }
    body.site { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; line-height: 1.6; font-size: 1.05rem; }
    .site--light { background: #ffffff; color: #1b0d1b; }
    .site--dark { background: #1b0d1b; color: #f6eef6; }
    .site a { color: var(--accent); }
    .site--dark a { color: #eed28f; }
    .site-preview { margin: 0; padding: .5rem 1rem; background: #fbeccb; color: #3a2710; text-align: center; }
    .site-head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; justify-content: space-between; padding: 1rem 1.25rem; border-bottom: 4px solid var(--accent); }
    .site-name { font-size: 1.4rem; font-weight: 700; text-decoration: none; }
    .site-menu { display: flex; flex-wrap: wrap; gap: .25rem 1rem; list-style: none; margin: 0; padding: 0; }
    .site-menu a { text-decoration: none; padding: .25rem 0; }
    .site-menu a[aria-current="page"] { font-weight: 700; text-decoration: underline; }
    .site-main { max-width: 52rem; margin: 0 auto; padding: 1.5rem 1.25rem 3rem; }
    .site-block { margin: 0 0 1.5rem; }
    .site-block img { max-width: 100%; height: auto; display: block; border-radius: 6px; }
    .site-figure { margin: 0; }
    .site-figure figcaption { font-size: .9rem; opacity: .8; margin-top: .25rem; }
    .site-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(10rem, 1fr)); gap: .75rem; }
    .site-grid img { width: 100%; aspect-ratio: 1 / 1; object-fit: cover; }
    .site-columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: 1.5rem; }
    .site-button { display: inline-block; padding: .6rem 1.2rem; border-radius: 6px; background: var(--accent); color: #ffffff !important; text-decoration: none; font-weight: 600; }
    .site-posts { list-style: none; padding: 0; margin: 0; }
    .site-posts li { padding: .75rem 0; border-bottom: 1px solid rgba(128, 128, 128, .3); }
    .site-posts time { font-size: .85rem; opacity: .75; }
    .site-profile { display: flex; gap: 1rem; align-items: flex-start; }
    .site-profile img { width: 7rem; height: 7rem; object-fit: cover; border-radius: 50%; }
    .site-contact span { font-weight: 600; }
    .site-divider { border: 0; border-top: 1px solid rgba(128, 128, 128, .4); }
    .site-quote { margin: 0; padding: .5rem 1rem; border-inline-start: 4px solid var(--accent); }
    .site-quote cite { display: block; font-size: .9rem; opacity: .8; }
    .site-paging { display: flex; gap: 1rem; margin-top: 1rem; }
    .site-month { margin: 1rem 0 .25rem; font-size: 1.1rem; }
    .site-events { list-style: none; padding: 0; margin: 0; }
    .site-events li { display: grid; gap: .1rem; padding: .6rem 0; border-bottom: 1px solid rgba(128, 128, 128, .3); }
    .site-events time, .site-event-place { font-size: .9rem; opacity: .8; }
    .site-event-when { font-weight: 600; }
    .site-event-members { font-size: .85rem; font-weight: 600; }
    .site-form { display: grid; gap: .9rem; max-width: 32rem; }
    .site-form label { display: grid; gap: .25rem; font-weight: 600; }
    .site-form input, .site-form textarea, .site-form select { font: inherit; padding: .5rem; border: 1px solid rgba(128, 128, 128, .6); border-radius: 6px; background: transparent; color: inherit; }
    .site-form button { font: inherit; justify-self: start; padding: .6rem 1.2rem; border: 0; border-radius: 6px; background: var(--accent); color: #ffffff; font-weight: 600; cursor: pointer; }
    .site-form-trap { position: absolute; left: -200vw; width: 1px; height: 1px; overflow: hidden; }
    .site-toolkit-map { display: block; width: 100%; max-width: 45rem; height: auto; margin-block: 1rem; }
    .site-toolkit-counts { border-collapse: collapse; margin-block: 1rem; }
    .site-toolkit-counts caption { text-align: start; font-weight: 600; padding-block-end: .4rem; }
    .site-toolkit-counts th, .site-toolkit-counts td { text-align: start; padding-block: .3rem; padding-inline-end: .9rem; }
    .site-toolkit-counts meter { width: 9rem; }
    .site-toolkit-hide { position: absolute; left: -200vw; }
    .site-form-note { padding: .6rem .9rem; border-inline-start: 4px solid var(--accent); }
    .site-support { list-style: none; padding: 0; margin: 0 0 1rem; display: grid; gap: .75rem; }
    .site-support li { display: flex; flex-wrap: wrap; gap: .25rem .9rem; align-items: center; overflow-wrap: anywhere; }
    .site-bar { display: block; }
    .site-bar-track { fill: rgba(128, 128, 128, .3); }
    .site-bar-fill { fill: var(--accent); }
    .site--dark .site-bar-fill { fill: #eed28f; }
    .site-goal { margin: .25rem 0 .75rem; }
    .site-goal-text { margin-bottom: 0; font-weight: 600; }
    .site-amounts { display: flex; flex-wrap: wrap; gap: .6rem; }
    .site-gifts { width: 100%; border-collapse: collapse; margin-top: 1rem; }
    .site-gifts caption { text-align: start; font-weight: 600; }
    .site-gifts th { text-align: start; font-weight: 400; white-space: nowrap; }
    .site-gifts thead th { font-size: .85rem; opacity: .8; }
    .site-gifts th, .site-gifts td { padding: .2rem .5rem .2rem 0; }
    .site-gifts tbody td:nth-child(2) { width: 60%; }
    .site-gifts thead th:last-child, .site-gift-amount { text-align: end; white-space: nowrap; }
    .site-videos { display: grid; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: 1rem; list-style: none; padding: 0; margin: 0; }
    .site-videos video, .site-videos img { width: 100%; border-radius: 6px; background: #000000; }
    @media (max-width: 40rem) { .site-profile { flex-direction: column; } }
</style>
