# Connect a Google account

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/google`.

The box copies your calendar, contacts and Gmail inbox. It reads them and never changes them.

Open Google: https://console.developers.google.com/auth/clients

## What you need

- A Google account.
- A computer or a phone with a browser. Some pages of the Google console are easier on a computer.

## Steps

1. Open the Google Cloud console and sign in. Make a project, or pick one you have. A project is free.
2. Open APIs and services, then Library. Turn on Google Calendar API, People API and Gmail API.
3. Open the consent screen of the project. Give the app a name you will know, and your email address. Add yourself as a test user.
4. Open Credentials and make an OAuth client. Choose Web application as its type.
5. Copy the return address from the setup page of this box. Paste it in Google as an authorized redirect address, then save.
6. Copy the Client ID and the Client secret from Google into the setup page of this box. Google shows the full secret only one time. The secret goes to the vault.
7. On the setup page, choose Sign in to Google. Say yes to the permissions. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Your calendar, contacts and mail show on this box within half an hour.

## When it does not work

- Google says that the redirect address does not match: copy the return address again, with no space at its end.
- Google says that the app is not verified: this is your own app. Choose the advanced link and go on.
- The sign-in ends after seven days: Google does this while the app is in testing. Press Publish app at Google.

Go to the setup on this box: `/connections/services/google/setup`
