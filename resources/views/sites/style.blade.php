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
    .site-quote { margin: 0; padding: .5rem 1rem; border-left: 4px solid var(--accent); }
    .site-quote cite { display: block; font-size: .9rem; opacity: .8; }
    .site-paging { display: flex; gap: 1rem; margin-top: 1rem; }
    @media (max-width: 40rem) { .site-profile { flex-direction: column; } }
</style>
