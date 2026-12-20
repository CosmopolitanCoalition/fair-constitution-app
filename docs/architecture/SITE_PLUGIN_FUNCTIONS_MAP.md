# Site plugins of the WordPress sites: helper shortcodes and site operations mapped to the node (W-1051, W-1053)

Last changed: 2026-12-20.

Two tables. The first maps each shortcode of the helper plugin of the two sites to a node block
or page, or gives the reason it is dropped (W-1051). The second maps each site operation a plugin
does today to a node function, or names what is missing (W-1053). A missing function needs a new
row in the Work list. The desk adds rows; this document does not.

The plugin code was not read for these tables. The sites run on a WordPress box that this work
had no access to, and no copy of the plugin is in the repository. The first column is therefore
the function the Work row names, not the tag of the shortcode. The tag names are added when the
plugin folder is read.

## 1. Helper plugin shortcodes (W-1051)

| Shortcode (function) | Node | Where, or why it is dropped |
|---|---|---|
| Video player by subject, with saved settings | Block `videos` ("Videos by subject"). It plays the video library of the owner of the site, one group for each subject. For an organization a media library is a subject and its video files are the films, played on the page. For the community site the films of the node library are grouped by their subject, and each opens in the player of the node. | `app/Services/Sites/Blocks/VideosBlock.php`, `app/Services/Sites/SiteVideos.php`, `resources/views/sites/blocks/videos.blade.php`. Proof: `tests/Feature/SiteVideosTest.php`. |
| The saved settings of the player (the language of sound and captions a viewer chose) | Kept by the player of the node: on the node for a signed-in person, in the browser for a guest (W-0432). A film of the node library opens in that player from the block. | The page `/videos` (`resources/js/Pages/Learn/VideoLibrary.vue`, `resources/js/Components/Media/MultiTrackVideoPlayer.vue`). A public site page runs no script (`SitePublic::headers`, `script-src 'none'`), so it keeps no setting of a visitor. A file of an organization library plays with the controls of the browser. |
| Translation progress | Dropped as a block. The progress of a translation is on the node page of the content project, for the people who do the work. | `/workspace/content/<id>/translations` (`routes/web.php`, name `workspace.content.translations`). Reason: the figure is work status of one project. A public page is served from the published copy and would show an old figure. |
| Survey | Block `form` with fields of the kind "One of a list" and "Longer text". Each entry is kept for the owner, with a notice. | `app/Services/Sites/Blocks/FormBlock.php`, `app/Services/Sites/SiteForms.php` (W-1049). Not built: a page of totals for each answer. The owner reads the entries one by one. |
| Present date | Dropped. | Reason: a public page runs no script and is kept by caches, so a date written into the page is old at the next day. The calendar block shows each event with its own date (`app/Services/Sites/Blocks/EventsBlock.php`). |
| Date difference (days until, days since) | Dropped. | The same reason as the present date. The calendar block lists the next events in order, soonest first. |
| Member profile | Two parts. On a site: block `profile` (a name, a few lines, a picture the owner picks). On the node: the profile card of a person. | `app/Services/Sites/Blocks/ProfileBlock.php`; `/people/card` and `/settings/profile-card` (`routes/web.php`, name `profile-card.card`). |
| Member directory | Node page: the member list of an organization, for people who are signed in. Not a block of a public site. | `/organizations/<id>/members` (`routes/web.php`, name `bodies.organization.members`). Reason it is no public block: a list of members is personal data of other people. A page for members can link to the node page. |

## 2. Site operations the plugins do today (W-1053)

| Operation (plugin) | Node | Where, or what is missing |
|---|---|---|
| Purge of the edge cache when a page changes (the Cloudflare purge mu-plugin) | Built. An editor of the site picks one of their own Cloudflare connections. Each publish asks Cloudflare to drop its copies of every page of the site on the verified host names in the domain of the connection. A purge that fails never stops the publish; the editor shows the answer. | `app/Services/Sites/SiteEdgeCache.php` (`purge`, `urls`), `app/Jobs/Sites/PurgeSiteEdge.php`, `app/Services/Sites/Sites.php` (`publish`), `PUT /settings/sites/<id>/edge`. Proof: `tests/Feature/SiteEdgeCacheTest.php`. |
| Image shrinking (Smush) | Not built. An upload is checked for its type and its size limit and is kept as sent. | `app/Services/Sites/Sites.php` (`upload`), `app/Services/Feed/PostMedia.php` (`limits`). Missing: a smaller copy of a large picture, made at upload. Needs a new row. |
| Crawler rules for sign-in pages | Built in another form. A site has no sign-in page of its own: on the owner's host name every address of the app answers "not found". A page for members answers "For members" with the mark `noindex`. Each site serves its own `robots.txt` and sitemap; a site hidden from search answers `Disallow: /`. | `app/Http/Middleware/ServeSiteHost.php`; `resources/views/sites/members.blade.php` (the robots mark); `app/Services/Sites/SiteSearch.php` (`robots`). Proof: `tests/Feature/SitesTest.php`, `tests/Feature/SiteSearchTest.php`. |
| Avatars (Basic User Avatars) | Partly. A site shows a picture of its owner in the block `profile`. A person has no account picture on the node. | `app/Services/Sites/Blocks/ProfileBlock.php`. Missing: a picture a person sets for their own account, shown beside their name. Needs a new row. |
| Discord role for members (the Discord add-on of the membership plugin) | Not built. The node posts to a Discord channel for an owner who connected it. It does not give or take a Discord role when a membership starts or ends. | `app/Services/Publishing/Platforms/DiscordAdapter.php` (posting only). Missing: a link from a level of an organization to a role of a Discord server, with the role given at "accept" and taken at the end of the membership. Needs a new row, and a Discord application of the owner. |
| Analytics tag (Google Site Kit) | Built. The owner connects "Site analytics" with a measurement id. The tag loads on the public pages of that site only. | `app/Services/Sites/SiteAnalytics.php`. Proof: `tests/Feature/SitesTest.php` (`test_the_analytics_tag_appears_only_on_that_owners_public_pages_and_only_with_a_valid_id`). |
| Search Console figures and site verification (Google Site Kit) | Partly. A site has a sitemap, a robots file, a canonical address and structured data for each page. | `app/Services/Sites/SiteSearch.php` (W-1035). Missing: the verification mark of a search service on the front page, and the search figures inside the editor. Needs a new row if the owner wants the figures on the node. |
