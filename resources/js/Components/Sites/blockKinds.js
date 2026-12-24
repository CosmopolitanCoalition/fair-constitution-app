/* Lane sites (W-0748): the block kinds the site editor offers, each with the data of a new, empty block.
 * The server keeps the same list in App\Services\Sites\SiteBlocks. A lane that adds a kind adds one
 * entry here, one section in BlockForm.vue and the words c_personal.sit_kind_<kind>. */
export const BLOCK_KINDS = {
    heading: () => ({ text: '', level: 2 }),
    text: () => ({ source: '' }),
    picture: () => ({ file: '', alt: '', caption: '' }),
    pictures: () => ({ items: [] }),
    button: () => ({ label: '', href: '' }),
    columns: () => ({ left: { heading: '', source: '' }, right: { heading: '', source: '' } }),
    posts: () => ({ title: '', count: 5 }),
    media: () => ({ title: '' }),
    profile: () => ({ name: '', text: '', file: '' }),
    contact: () => ({ type: 'email', label: '', value: '' }),
    divider: () => ({}),
    // Lane long-posts (W-0749): a quote, and the blog of the owner's public articles.
    quote: () => ({ text: '', source: '' }),
    blog: () => ({ title: '', count: 10 }),
    // Wave V, lane 10: the calendar of the owner (W-1048), a form (W-1049), the video library by subject (W-1051).
    events: () => ({ title: '', calendar: '', count: 10 }),
    form: () => ({ title: '', intro: '', button: '', thanks: '', fields: [{ label: '', type: 'text', required: true, options: [] }] }),
    videos: () => ({ title: '', subjects: [] }),
    // Wave O, lane money: the pay buttons and public payment handles of the owner (W-0750).
    support: () => ({ title: '', text: '' }),
    // A donation with a goal bar and a chart of the gifts (W-1046).
    donate: () => ({ title: '', text: '', button: '', goal: '', from: '', until: '', chart: true }),
    // Wave O, lane sites (W-1050): the public counts of the toolkit requests by place.
    toolkitmap: () => ({ title: '', intro: '' }),
    // Lane follower-counts: the numbers of followers of the accounts the owner lets a site show.
    followers: () => ({ title: '', accounts: [] }),
};

/* A new block of one kind. The node gives it an id when the page is saved. */
export function newBlock(kind) {
    const make = BLOCK_KINDS[kind] || (() => ({}));
    return { id: null, kind, data: make() };
}

/* The words that name a kind. */
export const kindLabelKey = (kind) => `c_personal.sit_kind_${kind}`;
