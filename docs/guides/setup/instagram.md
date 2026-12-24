# Connect an Instagram account

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/instagram`.

With this connection, the box publishes the pictures and videos you approve to your Instagram professional account.

Open Instagram: https://developers.facebook.com/apps

## What you need

- An Instagram professional account that is linked to a Facebook Page.
- A box that other computers can reach from the internet. Instagram gets the files from the box.

## Steps

1. Link the Instagram account to your Facebook Page. On Facebook, change to the Page and open Settings, then Linked accounts.
2. Open Meta for Developers. Open the app you use for Facebook Pages, or make one. Add the Instagram use case and choose API setup with Facebook Login.
3. Choose Add all required permissions. Look for instagram_basic, instagram_content_publish, pages_show_list, pages_read_engagement and business_management.
4. Choose Facebook Login for Business, then Settings. Paste the return address from the setup page of this box as a Redirect URI and save.
5. Choose App settings, then Basic. Copy the App ID and the App secret. Do not use the Instagram app secret.
6. On the setup page of this box, paste the App ID and the App secret. The secret goes to the vault.
7. Choose Sign in. A Facebook page opens. This is correct. Choose the Page and the Instagram account and allow every permission. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Write a post with a picture or a video on the page Posts and approve it. It goes to your Instagram account.

## When it does not work

- No Instagram account is found: make it a professional account, link it to your Page, and sign in again.
- A post is refused: each Instagram post needs at least one picture or video.
- Other people do not see your post: the app is not published. In your app at Meta, choose Publish in the left menu. Meta asks for a privacy policy, a data deletion address and a picture first.

Go to the setup on this box: `/connections/services/instagram/setup`
