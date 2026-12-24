# Connect Cloudflare with an API token

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/cloudflare`.

With this token the box clears the old copies of your site at Cloudflare when you publish.

Open Cloudflare: https://dash.cloudflare.com/profile/api-tokens

## What you need

- A Cloudflare account that manages your domain.

## Steps

1. Sign in at Cloudflare. Open the profile icon, then Settings, User settings, API credentials, API tokens.
2. Press Create token. Choose Start from scratch and a zone policy.
3. Limit the token to your one domain. Give it two permissions: Zone Read and Cache Purge. Give it no other permission.
4. Create the token and copy it. Cloudflare shows it one time.
5. On the setup page of this box, type your domain and paste the token. It goes to the vault. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Open the editor of your site and choose this connection in the card Edge cache. Then each publish clears the old copies.

## When it does not work

- The site still shows an old page after you publish: read the domain on the setup page again. The check does not test it. Type the domain as Cloudflare lists it, without www.
- The check says that the token is refused: make a new token under your user, not under the account.

Go to the setup on this box: `/connections/services/cloudflare/setup`
