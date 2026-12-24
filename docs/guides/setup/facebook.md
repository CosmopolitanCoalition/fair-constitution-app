# Connect a Facebook Page

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/facebook`.

With this connection, the box publishes the posts you approve to your Page and sends a live room to it.

Open Facebook: https://developers.facebook.com/apps

## What you need

- A Facebook account that manages the Page.
- For live video, an account that is at least 60 days old and a Page with at least 100 followers.

## Steps

1. Open Meta for Developers and sign in. Make an app with the use case Manage everything on your Page, or open the app you have.
2. Choose Dashboard, then customize the Page use case. Add pages_show_list, pages_read_engagement, pages_manage_posts, publish_video and business_management.
3. Choose Facebook Login for Business, then Settings. Paste the return address from the setup page of this box as the Redirect URI. Choose Save changes.
4. Choose App settings, then Basic. Copy the App ID and the App secret.
5. On the setup page of this box, paste the App ID and the App secret. The secret goes to the vault.
6. Choose Sign in. At Facebook, choose your Page and allow every permission.
7. Choose the Page that the box uses. If you must type the Page ID, open your Page on Facebook, choose its name below the cover photo, then choose Transparency and privacy policy. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Write a post on the page Posts and approve it. It goes to your Page.

## When it does not work

- The list of Pages is empty: sign in again, choose the Page and allow every permission. A Page in a business portfolio needs the permission business_management.
- Meta says that the URL is blocked: copy the return address again, with no space at its end.
- A post fails with a wrong value: the Page ID is wrong. Do not use the App ID or the ID of the business portfolio.
- Other people do not see your post: the app is not published. In your app at Meta, choose Publish in the left menu. Meta asks for a privacy policy, a data deletion address and a picture first.

Go to the setup on this box: `/connections/services/facebook/setup`
