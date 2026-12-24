# Connect a Threads profile

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/threads`.

With this connection, the box publishes the posts you approve to your Threads profile.

Open Threads: https://developers.facebook.com/apps

## What you need

- A Threads profile and a Meta developer account.

## Steps

1. Open Meta for Developers. Open your app, or make one with the Threads use case.
2. Open the Threads use case. Add threads_basic and threads_content_publish.
3. Open Settings of the Threads use case. Paste the return address from the setup page of this box as a valid OAuth redirect URI and save.
4. Choose Add or Remove Threads Test Users. Add your Threads name as a Threads Tester.
5. Open the settings of your Threads account. Under Website permissions, accept the invitation.
6. Copy the Threads app ID and the Threads app secret into the setup page of this box. The secret goes to the vault.
7. Choose Sign in. Allow every permission. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Write a post on the page Posts and approve it. It goes to your Threads profile.

## When it does not work

- Meta refuses the request: use the Threads app ID and the Threads app secret, not the App ID and the App secret of the Meta app.
- Meta refuses the sign-in: accept the tester invitation, and compare the return address letter by letter.
- Other people do not see your post: the app is not published. In your app at Meta, choose Publish in the left menu. Meta asks for a privacy policy, a data deletion address and a picture first.

Go to the setup on this box: `/connections/services/threads/setup`
