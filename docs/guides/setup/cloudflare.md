# Connect Cloudflare with an API token

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/cloudflare`.

With this token the box can read the state of your domain at Cloudflare.

Open Cloudflare: https://dash.cloudflare.com/profile/api-tokens

## What you need

- A Cloudflare account that manages your domain.

## Steps

1. Sign in at Cloudflare. Open your profile, then API Tokens.
2. Choose Create Token. The template Edit zone DNS is a good start.
3. Limit the token to your one domain. Give it no other permission.
4. Create the token and copy it. Cloudflare shows it one time.
5. On the setup page of this box, type your domain and paste the token. It goes to the vault. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

The assistant can tell you the state of your domain.

## When it does not work

- The check says that the domain is not found: type the domain as Cloudflare lists it, without www.
- The check says that the token is refused: make a new token for this one domain.

Go to the setup on this box: `/connections/services/cloudflare/setup`
